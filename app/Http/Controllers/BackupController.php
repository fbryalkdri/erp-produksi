<?php

namespace App\Http\Controllers;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Backup;
use App\Domain\Erp\GoogleDrive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class BackupController extends Controller
{
    /** A backup older than this many hours shows as late on the backup page and the owner's dashboard. */
    public const LATE_HOURS = 48;

    public function __construct(private Backup $backup, private GoogleDrive $drive, private Audit $audit) {}

    public function show(): View
    {
        Gate::authorize('backup.manage');
        $runs = DB::table('backup_runs')->latest('id')->limit(10)->get();
        $last = DB::table('backup_runs')->where('status', 'completed')->latest('finished_at')->first();
        $verified = DB::table('backup_runs')->whereNotNull('verified_at')->latest('verified_at')->first();
        $details = $this->backup->hasDetails();
        $scheduled = $details ? DB::table('backup_runs')->where('trigger', 'jadwal')->where('status', 'completed')->latest('finished_at')->value('finished_at') : null;

        return view('erp.backup', [
            'runs' => $runs, 'last' => $last, 'verified' => $verified, 'details' => $details,
            'late' => self::isLate(), 'scheduleRunning' => $scheduled && now()->diffInHours($scheduled, true) < self::LATE_HOURS,
            'connected' => $this->drive->connected(), 'hasClient' => $this->drive->hasClient(), 'account' => $this->drive->account(),
            'redirect' => route('settings.backup.google.callback'),
        ]);
    }

    public function run(Request $request): RedirectResponse
    {
        Gate::authorize('backup.manage');
        set_time_limit(600);
        try {
            $this->backup->run('manual', $request->user()->id);
        } catch (Throwable $error) {
            report($error);

            return back()->withErrors(['backup' => 'Backup gagal: '.$error->getMessage()]);
        }
        $offsite = DB::table('backup_runs')->latest('id')->value($this->backup->hasDetails() ? 'offsite_error' : 'id');

        return back()->with('status', $this->drive->connected() && is_string($offsite)
            ? 'Backup selesai, tetapi belum tersalin ke Google Drive. Lihat keterangan di bawah.'
            : ($this->drive->connected() ? 'Backup selesai dan sudah tersalin ke Google Drive.' : 'Backup selesai.'));
    }

    public function download(Request $request): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('backup.manage');
        $file = $this->backup->latestFile();
        if (! $file) {
            return back()->withErrors(['backup' => 'Belum ada berkas backup di server. Tekan “Backup sekarang” dulu.']);
        }
        $this->audit->record($request->user()->id, 'backup.download', 'backup_runs', after: ['name' => $file['name']]);

        return response()->download($file['path'], $file['name'], ['Content-Type' => 'application/octet-stream']);
    }

    public function key(Request $request): Response
    {
        Gate::authorize('backup.manage');
        $request->validate(['password' => ['required', 'string']]);
        if (! Hash::check($request->input('password'), $request->user()->password)) {
            throw ValidationException::withMessages(['password' => 'Password salah.']);
        }
        $this->audit->record($request->user()->id, 'backup.key_download', 'backup_runs');
        $text = "Kunci backup Contoh\n\n".$this->backup->key()."\n\nSimpan di tempat aman, terpisah dari Google Drive backup.\n"
            ."Tanpa kunci ini, berkas backup tidak bisa dibuka.\n";

        return response($text, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="kunci-backup-contoh.txt"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function connect(Request $request): RedirectResponse
    {
        Gate::authorize('backup.manage');
        $data = $request->validate([
            'client_id' => [$this->drive->hasClient() ? 'nullable' : 'required', 'string', 'max:255', 'regex:/\.apps\.googleusercontent\.com$/'],
            'client_secret' => [$this->drive->hasClient() ? 'nullable' : 'required', 'string', 'max:255'],
        ], ['client_id.regex' => 'Client ID biasanya diakhiri “.apps.googleusercontent.com”.']);
        if (filled($data['client_id'] ?? null) && filled($data['client_secret'] ?? null)) {
            $this->drive->saveClient($data['client_id'], $data['client_secret']);
        }
        $state = Str::random(40);
        $request->session()->put('google_backup_state', $state);

        return redirect()->away($this->drive->authorizationUrl(route('settings.backup.google.callback'), $state));
    }

    public function callback(Request $request): RedirectResponse
    {
        Gate::authorize('backup.manage');
        $state = $request->session()->pull('google_backup_state');
        if (! is_string($state) || ! hash_equals($state, (string) $request->query('state'))) {
            return redirect()->route('settings.backup')->withErrors(['google' => 'Sambungan dibatalkan karena tautannya sudah tidak berlaku. Coba sambungkan lagi.']);
        }
        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->route('settings.backup')->withErrors(['google' => 'Izin Google Drive tidak diberikan.']);
        }
        try {
            $this->drive->connect((string) $request->query('code'), route('settings.backup.google.callback'));
        } catch (Throwable $error) {
            report($error);

            return redirect()->route('settings.backup')->withErrors(['google' => $error->getMessage()]);
        }
        $this->audit->record($request->user()->id, 'backup.drive_connect', 'backup_runs', after: ['account' => $this->drive->account()]);

        return redirect()->route('settings.backup')->with('status', 'Google Drive tersambung. Backup berikutnya otomatis tersalin ke sana.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        Gate::authorize('backup.manage');
        $this->drive->disconnect();
        $this->audit->record($request->user()->id, 'backup.drive_disconnect', 'backup_runs');

        return back()->with('status', 'Google Drive diputus. Backup tetap dibuat di server.');
    }

    /** No successful backup within the last two days. */
    public static function isLate(): bool
    {
        $last = DB::table('backup_runs')->where('status', 'completed')->max('finished_at');

        return ! $last || now()->diffInHours($last, true) >= self::LATE_HOURS;
    }
}
