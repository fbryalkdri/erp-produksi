<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;

class SessionController extends Controller
{
    /** Roles that must confirm a Google Authenticator code after the password. */
    public const TOTP_ROLES = ['owner'];

    private const TOTP_PENDING_SECONDS = 300;

    public function show(Request $request): View
    {
        $request->session()->forget('erp_totp');

        return view('erp.login', ['step' => 'password']);
    }

    public function login(Request $request, Audit $audit): RedirectResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'max:200']]);
        $credentials['email'] = strtolower($credentials['email']);

        if (! Auth::validate($credentials + ['active' => true])) {
            $audit->record(null, 'login.failed', 'users', after: ['email' => $credentials['email'], 'ip' => $request->ip()]);
            throw ValidationException::withMessages(['email' => 'Email atau kata sandi tidak sesuai.']);
        }
        $user = User::query()->where('email', $credentials['email'])->where('active', true)->firstOrFail();

        if (in_array($user->role, self::TOTP_ROLES, true)) {
            $request->session()->regenerate();
            $request->session()->put('erp_totp', array_filter([
                'user' => $user->id,
                'at' => now()->timestamp,
                'secret' => $user->totp_secret === null ? app(Google2FA::class)->generateSecretKey() : null,
            ]));

            return redirect()->route('login.totp');
        }

        return $this->complete($request, $user, $audit);
    }

    public function totp(Request $request, Google2FA $google2fa): View|RedirectResponse
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return $this->restart($request);
        }
        $secret = $request->session()->get('erp_totp.secret');

        return view('erp.login', [
            'step' => $secret ? 'totp-setup' : 'totp',
            'setupKey' => $secret ? trim(chunk_split($secret, 4, ' ')) : null,
            'setupUrl' => $secret ? $google2fa->getQRCodeUrl(config('app.name'), $user->email, $secret) : null,
            'pendingEmail' => $user->email,
        ]);
    }

    public function verifyTotp(Request $request, Google2FA $google2fa, Audit $audit): RedirectResponse
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return $this->restart($request);
        }
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^[0-9]{6}$/']], ['code.regex' => 'Kode autentikator terdiri dari 6 angka.']);
        $setupSecret = $request->session()->get('erp_totp.secret');
        $secret = $setupSecret ?? $user->totp_secret;
        $step = $secret ? $google2fa->verifyKeyNewer($secret, $data['code'], $setupSecret ? -1 : ($user->totp_last_step ?? -1), 1) : false;

        if (! is_int($step)) {
            $audit->record($user->id, 'login.totp_failed', 'users', $user->id, after: ['ip' => $request->ip()]);
            throw ValidationException::withMessages(['code' => 'Kode autentikator tidak sesuai atau sudah dipakai.']);
        }

        $accepted = DB::transaction(function () use ($user, $setupSecret, $step, $audit): bool {
            $account = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $account->active || ! in_array($account->role, self::TOTP_ROLES, true)) {
                return false;
            }
            if ($setupSecret !== null) {
                if ($account->totp_secret !== null) {
                    return false;
                }
                $account->totp_secret = $setupSecret;
                $audit->record($account->id, 'authenticator.provision', 'users', $account->id);
            } elseif ($account->totp_last_step !== null && $step <= $account->totp_last_step) {
                return false;
            }
            $account->totp_last_step = $step;
            $account->save();

            return true;
        }, 5);

        if (! $accepted) {
            return $this->restart($request);
        }
        $request->session()->forget('erp_totp');

        return $this->complete($request, $user->fresh(), $audit, ['ip' => $request->ip(), 'authenticator' => true]);
    }

    public function logout(Request $request, Audit $audit): RedirectResponse
    {
        $audit->record($request->user()->id, 'logout', 'users', $request->user()->id);
        $this->clear($request);

        return redirect()->route('login');
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user()->fresh();
        $lastActivity = (int) $request->session()->get('erp_last_activity_at', 0);
        if (! $user?->active || $request->session()->get('erp_session_version') !== $user->session_version
            || Auth::viaRemember() || ($lastActivity > 0 && now()->timestamp - $lastActivity >= 1800)) {
            $this->clear($request);

            return $request->expectsJson()
                ? response()->json(['message' => 'Sesi berakhir. Silakan masuk kembali.'], 401)
                : redirect()->route('login');
        }

        $pageAccount = $request->input('_erp_account');
        if (! $request->isMethodSafe() && ! $request->routeIs('logout') && $pageAccount !== null && (string) $pageAccount !== (string) $user->id) {
            $message = 'Form itu berasal dari tab yang dibuka dengan akun lain, jadi tidak ada yang disimpan. Saat ini Anda masuk sebagai '.$user->name.'.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : redirect()->route('dashboard')->withErrors(['account' => $message]);
        }

        Auth::setUser($user);
        $request->session()->put('erp_last_activity_at', now()->timestamp);

        return $next($request);
    }

    private function complete(Request $request, User $user, Audit $audit, ?array $context = null): RedirectResponse
    {
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $request->session()->put('erp_session_version', $user->session_version);
        $request->session()->put('erp_last_activity_at', now()->timestamp);
        $audit->record($user->id, 'login', 'users', $user->id, after: $context ?? ['ip' => $request->ip()]);

        $request->session()->forget('url.intended');

        return redirect()->route('dashboard');
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get('erp_totp');
        if (! is_array($pending) || now()->timestamp - (int) ($pending['at'] ?? 0) > self::TOTP_PENDING_SECONDS) {
            return null;
        }
        $user = User::query()->whereKey($pending['user'] ?? 0)->where('active', true)->first();

        return $user && in_array($user->role, self::TOTP_ROLES, true) ? $user : null;
    }

    private function restart(Request $request): RedirectResponse
    {
        $request->session()->forget('erp_totp');

        return redirect()->route('login')->withErrors(['email' => 'Waktu verifikasi habis. Silakan masuk kembali.']);
    }

    private function clear(Request $request): void
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
