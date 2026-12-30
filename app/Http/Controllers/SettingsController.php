<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class SettingsController extends Controller
{
    /** Individual permissions the owner may grant to an admin from the users page, keyed by form field. */
    private const ADMIN_GRANTS = [
        'view_cost' => 'finance.view_cost', 'view_ledger' => 'finance.view_ledger',
        'post_finance' => 'finance.post', 'manage_accounts' => 'finance.manage_accounts',
    ];

    public function users(Request $request): View
    {
        Gate::authorize('users.manage_basic');
        $search = $request->validate(['q' => ['nullable', 'string', 'max:120']])['q'] ?? null;

        $users = User::query()->when(filled($search), fn ($query) => $query->where(fn ($match) => $match
            ->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%')))
            ->orderBy('name')->paginate(25)->withQueryString();
        $grants = DB::table('user_permissions')->whereIn('permission', array_values(self::ADMIN_GRANTS))
            ->whereIn('user_id', $users->pluck('id'))->get(['user_id', 'permission'])
            ->groupBy('permission')->map(fn ($rows) => $rows->pluck('user_id')->flip());
        $costAdmins = $grants->get('finance.view_cost', collect());
        $ledgerAdmins = $grants->get('finance.view_ledger', collect());
        $postingAdmins = $grants->get('finance.post', collect());
        $accountAdmins = $grants->get('finance.manage_accounts', collect());

        return view('erp.users', ['users' => $users, 'costAdmins' => $costAdmins, 'ledgerAdmins' => $ledgerAdmins,
            'postingAdmins' => $postingAdmins, 'accountAdmins' => $accountAdmins, 'isOwner' => Gate::allows('users.manage')]);
    }

    public function store(Request $request, Audit $audit): RedirectResponse
    {
        Gate::authorize('users.manage_basic');
        $isOwner = Gate::allows('users.manage');
        $request->merge(['email' => strtolower((string) $request->input('email'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255', 'unique:users'],
            'password' => ['required', ...$this->passwordRules()], 'role' => ['required', Rule::in($isOwner ? ['admin', 'sales', 'production'] : ['sales', 'production'])],
        ]);
        DB::transaction(function () use ($data, $request, $audit): void {
            $user = new User($data);
            $user->role = $data['role'];
            $user->save();
            $audit->record($request->user()->id, 'user.create', 'users', $user->id, after: ['role' => $user->role]);
        });

        return back()->with('status', 'Pengguna dibuat.');
    }

    public function update(Request $request, User $user, Audit $audit): RedirectResponse
    {
        Gate::authorize('users.manage_basic');
        $isOwner = Gate::allows('users.manage');
        abort_if($user->role === 'owner' || $user->id === $request->user()->id, 403);
        abort_if(! $isOwner && $user->role === 'admin', 403);
        if ($request->has('email')) {
            $request->merge(['email' => strtolower((string) $request->input('email'))]);
        }
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['required', Rule::in($isOwner ? ['admin', 'sales', 'production'] : ['sales', 'production'])],
            'active' => ['required', 'boolean'], 'password' => ['nullable', ...$this->passwordRules()],
            'view_cost' => ['sometimes', 'boolean'],
            'view_ledger' => ['sometimes', 'boolean'],
            'post_finance' => ['sometimes', 'boolean'],
            'manage_accounts' => ['sometimes', 'boolean'],
        ]);
        DB::transaction(function () use ($data, $user, $request, $audit, $isOwner): void {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($user->role === 'owner', 403);
            abort_if(! $isOwner && $user->role === 'admin', 403);
            $granted = fn (): array => collect(self::ADMIN_GRANTS)->map(fn (string $permission): bool => DB::table('user_permissions')
                ->where(['user_id' => $user->id, 'permission' => $permission])->exists())->all();
            $before = ['role' => $user->role, 'active' => $user->active, ...$granted()];
            $identityChanged = (isset($data['name']) && $data['name'] !== $user->name)
                || (isset($data['email']) && $data['email'] !== $user->email);
            if ($user->role !== $data['role'] || ! $data['active']) {
                DB::table('user_permissions')->where('user_id', $user->id)->delete();
            }
            $user->role = $data['role'];
            $user->active = (bool) $data['active'];
            $user->name = $data['name'] ?? $user->name;
            $user->email = $data['email'] ?? $user->email;
            $user->session_version++;
            if (! empty($data['password'])) {
                $user->password = $data['password'];
            }
            $user->save();
            if ($isOwner && $user->role === 'admin' && $user->active) {
                foreach (self::ADMIN_GRANTS as $field => $permission) {
                    if (! array_key_exists($field, $data)) {
                        continue;
                    }
                    $key = ['user_id' => $user->id, 'permission' => $permission];
                    $data[$field] ? DB::table('user_permissions')->insertOrIgnore($key) : DB::table('user_permissions')->where($key)->delete();
                }
            }
            $audit->record($request->user()->id, 'user.update_and_revoke_sessions', 'users', $user->id, $before, [
                'role' => $user->role, 'active' => $user->active, ...$granted(), 'password_reset' => ! empty($data['password']),
                'identity_changed' => $identityChanged,
            ]);
        });

        return back()->with('status', 'Akun diperbarui dan sesi lama dicabut.');
    }

    /** Only the owner deletes accounts; an admin can still deactivate sales and production accounts. */
    public function destroy(Request $request, User $user, Audit $audit): RedirectResponse
    {
        Gate::authorize('users.manage');
        abort_if($user->role === 'owner' || $user->id === $request->user()->id, 403);

        try {
            DB::transaction(function () use ($request, $user, $audit): void {
                $account = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                abort_if($account->role === 'owner' || $account->id === $request->user()->id, 403);
                $account->delete();
                $audit->record($request->user()->id, 'user.delete', 'users', $account->id, before: ['role' => $account->role]);
            }, 5);
        } catch (QueryException) {
            return back()->withErrors(['delete' => 'Pengguna sudah memiliki riwayat aktivitas atau dokumen. Nonaktifkan akun agar riwayat tetap utuh.']);
        }

        return back()->with('status', 'Pengguna dihapus.');
    }

    public function profile(): View
    {
        return view('erp.profile');
    }

    public function updatePassword(Request $request, Audit $audit): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'different:current_password', ...$this->passwordRules()],
        ]);
        $version = DB::transaction(function () use ($request, $data, $audit): int {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless(Hash::check($data['current_password'], $user->password), 409, 'Kata sandi telah berubah.');
            $user->password = $data['password'];
            $user->session_version++;
            $user->save();
            $audit->record($user->id, 'user.password_changed', 'users', $user->id);

            return $user->session_version;
        }, 5);
        $request->session()->regenerate();
        $request->session()->put('erp_session_version', $version);

        return redirect()->route('dashboard')->with('status', 'Kata sandi diperbarui dan sesi lain dicabut.');
    }

    /** @return array<int, mixed> */
    private function passwordRules(): array
    {
        return [Password::min(12)->max(72), function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > 72) {
                $fail('Kata sandi tidak boleh melebihi 72 byte.');
            }
        }];
    }

    public function audit(Request $request, Audit $audit): View
    {
        Gate::authorize('audit.view');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'], 'jenis' => ['nullable', Rule::in(array_keys(Audit::CATEGORIES))],
            'pengguna' => ['nullable', 'integer'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $search = $filters['q'] ?? null;
        $grouped = collect(Audit::CATEGORIES)->flatMap(fn (array $category): array => $category[1])->all();

        $records = DB::table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.actor_id')
            ->when(filled($search), function ($query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(fn ($match) => $match->where('users.name', 'like', $term)->orWhere('audit_logs.action', 'like', $term)
                    ->orWhere('audit_logs.entity_type', 'like', $term)->orWhere('audit_logs.reason', 'like', $term)
                    ->orWhere('audit_logs.before', 'like', $term)->orWhere('audit_logs.after', 'like', $term));
            })
            ->when($filters['jenis'] ?? null, fn ($query, string $kind) => $kind === 'sistem'
                ? $query->where(fn ($match) => $match->whereNotIn('audit_logs.entity_type', $grouped)->orWhereNull('audit_logs.entity_type'))
                : $query->whereIn('audit_logs.entity_type', Audit::CATEGORIES[$kind][1]))
            ->when($filters['pengguna'] ?? null, fn ($query, int $user) => $query->where('audit_logs.actor_id', $user))
            ->when($filters['from'] ?? null, fn ($query, string $from) => $query->where('audit_logs.created_at', '>=', CarbonImmutable::parse($from, 'Asia/Pontianak')->utc()))
            ->when($filters['to'] ?? null, fn ($query, string $to) => $query->where('audit_logs.created_at', '<', CarbonImmutable::parse($to, 'Asia/Pontianak')->addDay()->utc()))
            ->select('audit_logs.*', 'users.name as actor')->latest('audit_logs.id')->paginate(30)->withQueryString();
        $records->setCollection($audit->describe($records->getCollection()));

        return view('erp.audit', [
            'records' => $records, 'filters' => $filters,
            'users' => DB::table('users')->orderBy('name')->pluck('name', 'id'),
        ]);
    }
}
