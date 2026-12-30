<?php

namespace App\Domain\Erp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Copies backups to the owner's Google Drive. Uses the drive.file scope, so the app only sees the files it made.
 */
class GoogleDrive
{
    public const SCOPE = 'https://www.googleapis.com/auth/drive.file';

    private const FOLDER = 'Backup Contoh';

    private const CHUNK_BYTES = 8388608;

    private const KEEP = 30;

    private ?string $accessToken = null;

    public function __construct(private Settings $settings) {}

    public function hasClient(): bool
    {
        return filled($this->settings->get('google.client_id')) && filled($this->settings->get('google.client_secret', true));
    }

    public function connected(): bool
    {
        return $this->hasClient() && filled($this->settings->get('google.refresh_token', true));
    }

    public function account(): ?string
    {
        return $this->settings->get('google.account');
    }

    public function saveClient(string $clientId, string $clientSecret): void
    {
        $this->settings->put('google.client_id', trim($clientId));
        $this->settings->put('google.client_secret', trim($clientSecret), true);
    }

    public function authorizationUrl(string $redirect, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $this->settings->get('google.client_id'), 'redirect_uri' => $redirect, 'response_type' => 'code',
            'scope' => self::SCOPE, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state,
        ]);
    }

    public function connect(string $code, string $redirect): void
    {
        $tokens = $this->check(Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'code' => $code, 'client_id' => $this->settings->get('google.client_id'),
            'client_secret' => $this->settings->get('google.client_secret', true), 'redirect_uri' => $redirect, 'grant_type' => 'authorization_code',
        ]), 'Google menolak sambungan');
        if (blank($tokens['refresh_token'] ?? null)) {
            throw new RuntimeException('Google tidak memberi izin jangka panjang. Putuskan akses aplikasi di akun Google, lalu sambungkan lagi.');
        }
        $this->accessToken = $tokens['access_token'];
        $this->settings->put('google.refresh_token', $tokens['refresh_token'], true);
        $this->settings->put('google.folder_id', null);
        $about = $this->check($this->api()->get('https://www.googleapis.com/drive/v3/about', ['fields' => 'user(emailAddress)']), 'Akun Google tidak terbaca');
        $this->settings->put('google.account', $about['user']['emailAddress'] ?? null);
    }

    public function disconnect(): void
    {
        $token = $this->settings->get('google.refresh_token', true);
        if ($token) {
            rescue(fn () => Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/revoke', ['token' => $token]), report: false);
        }
        foreach (['google.refresh_token', 'google.account', 'google.folder_id'] as $key) {
            $this->settings->put($key, null);
        }
    }

    /** Upload one file into the backup folder and return its Drive id; older copies beyond the newest 30 are removed. */
    public function upload(string $path, string $name): string
    {
        $size = filesize($path);
        $start = $this->api()->withHeaders(['X-Upload-Content-Type' => 'application/octet-stream', 'X-Upload-Content-Length' => (string) $size])
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id', ['name' => $name, 'parents' => [$this->folder()]]);
        $this->check($start, 'Upload ke Google Drive tidak bisa dimulai');
        $session = $start->header('Location');
        $input = fopen($path, 'rb');
        try {
            for ($offset = 0; ; $offset += strlen($chunk)) {
                $chunk = (string) fread($input, self::CHUNK_BYTES);
                $end = $offset + strlen($chunk) - 1;
                $response = Http::withToken($this->token())->withOptions(['allow_redirects' => false])->timeout(300)
                    ->withHeaders(['Content-Range' => $size === 0 ? 'bytes */0' : "bytes {$offset}-{$end}/{$size}"])
                    ->withBody($chunk, 'application/octet-stream')->put($session);
                if ($response->status() !== 308) {
                    $id = $this->check($response, 'Upload ke Google Drive gagal')['id'] ?? null;
                    break;
                }
                if ($end + 1 >= $size) {
                    throw new RuntimeException('Upload ke Google Drive tidak selesai.');
                }
            }
        } finally {
            fclose($input);
        }
        rescue(fn () => $this->prune(), report: false);

        return $id ?? throw new RuntimeException('Google Drive tidak mengembalikan berkas.');
    }

    private function prune(): void
    {
        $files = $this->check($this->api()->get('https://www.googleapis.com/drive/v3/files', [
            'q' => "'".$this->folder()."' in parents and trashed = false and name contains 'erp-'",
            'orderBy' => 'createdTime desc', 'fields' => 'files(id)', 'pageSize' => 200,
        ]), 'Daftar backup Google Drive tidak terbaca')['files'] ?? [];
        foreach (array_slice($files, self::KEEP) as $file) {
            $this->api()->delete('https://www.googleapis.com/drive/v3/files/'.$file['id']);
        }
    }

    private function folder(): string
    {
        $id = $this->settings->get('google.folder_id');
        if ($id) {
            $folder = $this->api()->get('https://www.googleapis.com/drive/v3/files/'.$id, ['fields' => 'id,trashed']);
            if ($folder->successful() && ! $folder->json('trashed')) {
                return $id;
            }
        }
        $id = $this->check($this->api()->post('https://www.googleapis.com/drive/v3/files?fields=id', [
            'name' => self::FOLDER, 'mimeType' => 'application/vnd.google-apps.folder',
        ]), 'Folder backup di Google Drive tidak bisa dibuat')['id'];
        $this->settings->put('google.folder_id', $id);

        return $id;
    }

    private function token(): string
    {
        if ($this->accessToken) {
            return $this->accessToken;
        }
        if (! $this->connected()) {
            throw new RuntimeException('Google Drive belum disambungkan.');
        }
        $response = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'client_id' => $this->settings->get('google.client_id'), 'client_secret' => $this->settings->get('google.client_secret', true),
            'refresh_token' => $this->settings->get('google.refresh_token', true), 'grant_type' => 'refresh_token',
        ]);
        if ($response->json('error') === 'invalid_grant') {
            throw new RuntimeException('Izin Google Drive sudah dicabut atau kedaluwarsa. Sambungkan ulang.');
        }

        return $this->accessToken = $this->check($response, 'Izin Google Drive tidak bisa diperbarui')['access_token'];
    }

    private function api(): PendingRequest
    {
        return Http::withToken($this->token())->acceptJson()->timeout(60);
    }

    /** @return array<string, mixed> */
    private function check(Response $response, string $message): array
    {
        if ($response->failed()) {
            $detail = $response->json('error.message') ?? $response->json('error_description') ?? $response->json('error');
            throw new RuntimeException($message.(is_string($detail) ? ': '.mb_strimwidth($detail, 0, 140, '…') : '.'));
        }

        return $response->json() ?? [];
    }
}
