<?php

namespace App\Domain\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Throwable;
use ZipArchive;

class Backup
{
    private const CHUNK_BYTES = 1048576;

    /** Encrypted archives kept on this server; older ones live on in Google Drive. */
    private const KEEP_LOCAL = 7;

    private const ATTACHMENTS = [
        'payments' => 'proof_path', 'design_versions' => 'file_path', 'deliveries' => 'proof_path', 'expenses' => 'proof_path', 'invoices' => 'attachment_path',
    ];

    public function __construct(private Documents $documents, private Audit $audit, private GoogleDrive $drive) {}

    public function run(string $trigger = 'jadwal', ?int $actorId = null): string
    {
        [$destination, $key] = $this->configuration();
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Backup aplikasi ini membutuhkan file SQLite agar snapshot database dan lampiran konsisten.');
        }

        $id = $this->documents->create('backup_runs', ['status' => 'running', ...($this->hasDetails() ? ['trigger' => $trigger] : [])]);
        $directory = $this->temporaryDirectory();
        $name = 'erp-'.now('UTC')->format('Ymd\THis\Z').'-'.Str::lower(Str::random(10)).'.zip.enc';
        $output = $destination.'/'.$name;
        $partial = $output.'.part';
        try {
            $snapshot = $directory.'/database.sqlite';
            $connection->unprepared('VACUUM INTO '.$connection->getPdo()->quote($snapshot));
            $manifest = $this->archive($snapshot, $directory.'/backup.zip');
            $this->encrypt($directory.'/backup.zip', $partial, $key);
            if (! rename($partial, $output)) {
                throw new RuntimeException('Arsip terenkripsi tidak dapat ditulis ke tujuan backup.');
            }
            $this->documents->update('backup_runs', $id, [
                'backup_name' => $name, 'status' => 'completed', 'checksum' => hash_file('sha256', $output),
                'attachment_count' => count($manifest) - 1, 'finished_at' => now(),
                ...($this->hasDetails() ? ['size_bytes' => filesize($output)] : []),
            ]);
            $this->audit->record($actorId, 'backup.complete', 'backup_runs', $id, after: ['attachments' => count($manifest) - 1]);
            $this->copyOffsite($id, $output, $name);
            $this->pruneLocal($destination);

            return $name;
        } catch (Throwable $error) {
            if (is_file($partial)) {
                unlink($partial);
            }
            $this->documents->update('backup_runs', $id, ['status' => 'failed', 'finished_at' => now()]);
            Log::error('ERP backup failed', ['backup_run_id' => $id, 'exception_type' => $error::class]);

            throw $error;
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function verify(?string $name = null): array
    {
        [$destination, $key] = $this->configuration();
        $run = DB::table('backup_runs')->where('status', 'completed')->when($name, fn ($query) => $query->where('backup_name', $name))
            ->latest('finished_at')->latest('id')->first();
        if (! $run || ! preg_match('/^erp-[0-9]{8}T[0-9]{6}Z-[a-z0-9]{10}\.zip\.enc$/', $run->backup_name)) {
            throw new RuntimeException('Backup yang berhasil tidak ditemukan.');
        }

        $encrypted = $destination.'/'.$run->backup_name;
        if (! is_file($encrypted) || ! hash_equals($run->checksum, hash_file('sha256', $encrypted))) {
            throw new RuntimeException('Checksum file backup tidak cocok.');
        }
        $directory = $this->temporaryDirectory();

        try {
            $plain = $directory.'/backup.zip';
            $this->decrypt($encrypted, $plain, $key);
            $result = $this->verifyArchive($plain, $directory.'/database.sqlite');
            $this->documents->update('backup_runs', $run->id, ['verified_at' => now(), ...($this->hasDetails() ? ['verify_error' => null] : [])]);
            $this->audit->record(null, 'backup.verify', 'backup_runs', $run->id, after: $result);

            return $result;
        } catch (Throwable $error) {
            if ($this->hasDetails()) {
                $this->documents->update('backup_runs', $run->id, ['verify_error' => mb_strimwidth($error->getMessage(), 0, 250, '…')]);
            }

            throw $error;
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /** Send a finished backup to Google Drive when it is connected; a failed copy never fails the backup itself. */
    public function copyOffsite(int $id, string $path, string $name): void
    {
        if (! $this->hasDetails() || ! $this->drive->connected()) {
            return;
        }
        try {
            $this->documents->update('backup_runs', $id, ['offsite_id' => $this->drive->upload($path, $name), 'offsite_at' => now(), 'offsite_error' => null]);
        } catch (Throwable $error) {
            Log::warning('ERP backup offsite copy failed', ['backup_run_id' => $id, 'exception_type' => $error::class]);
            $this->documents->update('backup_runs', $id, ['offsite_error' => mb_strimwidth($error->getMessage(), 0, 250, '…')]);
        }
    }

    /** Decrypt a backup file (from this server or from Google Drive) into a plain zip, for a restore by hand. */
    public function open(string $encrypted, string $output, ?string $keyBase64 = null): void
    {
        $key = $keyBase64 === null ? $this->configuration()[1] : base64_decode(trim($keyBase64), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RuntimeException('Kunci backup tidak valid.');
        }
        if (! is_file($encrypted)) {
            throw new RuntimeException('Berkas backup tidak ditemukan.');
        }
        $this->decrypt($encrypted, $output, $key);
    }

    /** The newest backup still on this server, for download. */
    public function latestFile(): ?array
    {
        [$destination] = $this->configuration();
        foreach (DB::table('backup_runs')->where('status', 'completed')->latest('id')->limit(self::KEEP_LOCAL)->pluck('backup_name') as $name) {
            if (is_string($name) && preg_match('/^erp-[0-9]{8}T[0-9]{6}Z-[a-z0-9]{10}\.zip\.enc$/', $name) && is_file($destination.'/'.$name)) {
                return ['path' => $destination.'/'.$name, 'name' => $name];
            }
        }

        return null;
    }

    /** The key that opens every backup, Base64. Without it a copy in Google Drive cannot be restored. */
    public function key(): string
    {
        return base64_encode($this->configuration()[1]);
    }

    public function hasDetails(): bool
    {
        return Schema::hasColumn('backup_runs', 'offsite_id');
    }

    private function configuration(): array
    {
        $path = (string) (config('erp.backup.path') ?: storage_path('app/backups'));
        if (! is_dir($path)) {
            @mkdir($path, 0700, true);
        }
        $key = base64_decode((string) (config('erp.backup.key') ?: $this->keyFromFile()), true);
        if (! is_dir($path) || ! is_writable($path) || $key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RuntimeException('Folder atau kunci backup tidak tersedia. Periksa izin folder storage di hosting.');
        }

        return [realpath($path), $key];
    }

    /** Without a key in the server settings, one is made once and kept in storage/app/private/backup.key. */
    private function keyFromFile(): string
    {
        $file = storage_path('app/private/backup.key');
        if (! is_file($file)) {
            File::ensureDirectoryExists(dirname($file), 0700);
            $handle = @fopen($file, 'x');
            if ($handle) {
                chmod($file, 0600);
                fwrite($handle, base64_encode(random_bytes(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES)));
                fclose($handle);
            }
        }

        return trim((string) @file_get_contents($file));
    }

    private function pruneLocal(string $destination): void
    {
        $names = DB::table('backup_runs')->where('status', 'completed')->latest('id')->skip(self::KEEP_LOCAL)->take(500)->pluck('backup_name');
        foreach ($names as $name) {
            if (is_string($name) && preg_match('/^erp-[0-9]{8}T[0-9]{6}Z-[a-z0-9]{10}\.zip\.enc$/', $name) && is_file($destination.'/'.$name)) {
                @unlink($destination.'/'.$name);
            }
        }
    }

    private function temporaryDirectory(): string
    {
        $directory = storage_path('app/private/.backup-'.Str::uuid());
        if (! mkdir($directory, 0700, true)) {
            throw new RuntimeException('Direktori sementara backup tidak dapat dibuat.');
        }

        return $directory;
    }

    private function archive(string $snapshot, string $output): array
    {
        $zip = new ZipArchive;
        if ($zip->open($output, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Arsip sementara tidak dapat dibuat.');
        }
        $manifest = ['database.sqlite' => hash_file('sha256', $snapshot)];
        $database = new PDO('sqlite:'.$snapshot, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        try {
            $zip->addFile($snapshot, 'database.sqlite');
            foreach (self::ATTACHMENTS as $table => $column) {
                $files = $database->query("SELECT {$column} FROM {$table} WHERE {$column} IS NOT NULL");
                foreach ($files->fetchAll(PDO::FETCH_COLUMN) as $file) {
                    if (! is_string($file) || ! preg_match('~^(payments|designs|deliveries|expenses|invoices)/[a-zA-Z0-9._-]+$~', $file)) {
                        throw new RuntimeException('Referensi lampiran pada snapshot tidak valid.');
                    }
                    $name = 'attachments/'.$file;
                    if (isset($manifest[$name])) {
                        continue;
                    }
                    $path = Storage::disk('local')->path($file);
                    if (! is_file($path) || is_link($path)) {
                        throw new RuntimeException('Ada lampiran pada snapshot yang tidak tersedia.');
                    }
                    $manifest[$name] = hash_file('sha256', $path);
                    $zip->addFile($path, $name);
                }
            }
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        } finally {
            $saved = $zip->close();
        }
        if (! $saved) {
            throw new RuntimeException('Arsip backup tidak dapat diselesaikan.');
        }

        return $manifest;
    }

    private function encrypt(string $source, string $destination, string $key): void
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $input = fopen($source, 'rb');
        $output = fopen($destination, 'xb');
        if (! $input || ! $output) {
            throw new RuntimeException('Stream backup tidak tersedia.');
        }
        chmod($destination, 0600);
        try {
            $this->write($output, $header);
            while (! feof($input)) {
                $chunk = fread($input, self::CHUNK_BYTES);
                if ($chunk === false) {
                    throw new RuntimeException('Arsip sementara gagal dibaca.');
                }
                if ($chunk !== '') {
                    $encrypted = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk);
                    $this->write($output, pack('N', strlen($encrypted)).$encrypted);
                }
            }
            $final = sodium_crypto_secretstream_xchacha20poly1305_push($state, '', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $this->write($output, pack('N', strlen($final)).$final);
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    private function decrypt(string $source, string $destination, string $key): void
    {
        $input = fopen($source, 'rb');
        $output = fopen($destination, 'xb');
        if (! $input || ! $output) {
            throw new RuntimeException('Stream verifikasi tidak tersedia.');
        }
        try {
            $header = $this->read($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            while (true) {
                $length = unpack('Nlength', $this->read($input, 4))['length'];
                if ($length < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $length > self::CHUNK_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                    throw new RuntimeException('Blok backup rusak.');
                }
                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $this->read($input, $length));
                if ($result === false) {
                    throw new RuntimeException('Autentikasi blok backup gagal.');
                }
                [$plaintext, $tag] = $result;
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    if ($plaintext !== '' || fread($input, 1) !== '') {
                        throw new RuntimeException('Akhir backup tidak valid.');
                    }

                    return;
                }
                $this->write($output, $plaintext);
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    private function verifyArchive(string $path, string $databasePath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Arsip verifikasi tidak dapat dibuka.');
        }
        try {
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($manifest) || ! isset($manifest['database.sqlite']) || count($manifest) + 1 !== $zip->numFiles) {
                throw new RuntimeException('Manifest backup tidak sesuai.');
            }
            foreach ($manifest as $file => $expected) {
                $input = $zip->getStream($file);
                if (! $input) {
                    throw new RuntimeException('File manifest hilang dari arsip.');
                }
                try {
                    $hash = hash_init('sha256');
                    hash_update_stream($hash, $input);
                    if (! hash_equals($expected, hash_final($hash))) {
                        throw new RuntimeException('Checksum lampiran atau database tidak cocok.');
                    }
                } finally {
                    fclose($input);
                }
            }
            $input = $zip->getStream('database.sqlite');
            $output = fopen($databasePath, 'xb');
            stream_copy_to_stream($input, $output);
            fclose($input);
            fclose($output);
            $database = new PDO('sqlite:'.$databasePath, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $database->exec('PRAGMA query_only = ON');
            if ($database->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
                throw new RuntimeException('Integritas database hasil restore tidak valid.');
            }
            $totals = $database->query('SELECT COALESCE(SUM(debit), 0) AS debit, COALESCE(SUM(credit), 0) AS credit FROM journal_lines')->fetch(PDO::FETCH_ASSOC);
            if ($totals['debit'] !== $totals['credit']) {
                throw new RuntimeException('Saldo jurnal hasil restore tidak seimbang.');
            }

            return ['attachments' => count($manifest) - 1, 'debit' => $totals['debit'], 'credit' => $totals['credit']];
        } finally {
            $zip->close();
        }
    }

    private function read(mixed $stream, int $size): string
    {
        $bytes = '';
        while (strlen($bytes) < $size) {
            $part = fread($stream, $size - strlen($bytes));
            if ($part === false || $part === '') {
                throw new RuntimeException('Arsip backup terpotong.');
            }
            $bytes .= $part;
        }

        return $bytes;
    }

    private function write(mixed $stream, string $bytes): void
    {
        if (fwrite($stream, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Penulisan backup tidak lengkap.');
        }
    }
}
