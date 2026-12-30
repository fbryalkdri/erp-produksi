<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackupPageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/erp-backup-page-'.Str::uuid();
        mkdir($this->directory.'/storage/app/private', 0700, true);
        touch($this->directory.'/source.sqlite');
        config(['database.connections.sqlite.database' => $this->directory.'/source.sqlite', 'erp.backup.path' => null, 'erp.backup.key' => null]);
        $this->app->useStoragePath($this->directory.'/storage');
        DB::purge('sqlite');
        Storage::fake('local');
        $this->artisan('migrate')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_owner_backs_up_to_google_drive_and_keeps_the_key(): void
    {
        $uploads = [];
        Http::fake(function (Request $request) use (&$uploads) {
            $url = $request->url();

            return match (true) {
                str_starts_with($url, 'https://oauth2.googleapis.com/token') => Http::response(['access_token' => 'akses', 'refresh_token' => 'segar']),
                str_contains($url, '/drive/v3/about') => Http::response(['user' => ['emailAddress' => 'pemilik@contoh.test']]),
                str_contains($url, '/upload/drive/v3/files') => Http::response([], 200, ['Location' => 'https://www.googleapis.com/upload/sesi-1']),
                $url === 'https://www.googleapis.com/upload/sesi-1' => (function () use (&$uploads, $request) {
                    $uploads[] = strlen($request->body());

                    return Http::response(['id' => 'berkas-1']);
                })(),
                $request->method() === 'POST' && str_contains($url, '/drive/v3/files') => Http::response(['id' => 'folder-1']),
                str_contains($url, '/drive/v3/files') => Http::response(['files' => []]),
                default => Http::response([], 404),
            };
        });
        $owner = User::factory()->create(['role' => 'owner', 'password' => 'rahasia-123']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);

        $this->get(route('dashboard'))->assertSee('Belum ada backup dalam 2 hari terakhir');
        $this->get(route('settings.backup'))->assertOk()->assertSee('Belum pernah')->assertSee('Belum disambung')
            ->assertSee(route('settings.backup.google.callback'));

        $this->post(route('settings.backup.google'), ['client_id' => 'salah', 'client_secret' => 'x'])->assertSessionHasErrors('client_id');
        $redirect = $this->post(route('settings.backup.google'), ['client_id' => '123.apps.googleusercontent.com', 'client_secret' => 'rahasia'])
            ->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('drive.file', urldecode($redirect));
        $this->get(route('settings.backup.google.callback', ['state' => 'palsu', 'code' => 'kode']))->assertSessionHasErrors('google');
        $this->post(route('settings.backup.google'))->assertRedirect();
        $state = session('google_backup_state');
        $this->get(route('settings.backup.google.callback', ['state' => $state, 'code' => 'kode']))->assertRedirect(route('settings.backup'));
        $this->assertNotSame('segar', DB::table('erp_settings')->where('key', 'google.refresh_token')->value('value'));
        $this->get(route('settings.backup'))->assertSee('pemilik@contoh.test');

        $this->post(route('settings.backup.run'))->assertSessionHas('status', 'Backup selesai dan sudah tersalin ke Google Drive.');
        $run = DB::table('backup_runs')->first();
        $this->assertSame(['completed', 'manual', 'berkas-1'], [$run->status, $run->trigger, $run->offsite_id]);
        $this->assertSame([$run->size_bytes], $uploads);
        $this->assertFileExists($this->directory.'/storage/app/private/backup.key');
        $this->get(route('dashboard'))->assertDontSee('Belum ada backup dalam 2 hari terakhir');

        $this->post(route('settings.backup.download'))->assertDownload($run->backup_name);
        $this->post(route('settings.backup.key'), ['password' => 'salah'])->assertSessionHasErrors('password');
        $key = $this->post(route('settings.backup.key'), ['password' => 'rahasia-123'])->assertOk()->getContent();
        $this->assertStringContainsString(trim(file_get_contents($this->directory.'/storage/app/private/backup.key')), $key);

        $this->artisan('erp:backup-verify')->assertSuccessful();
        $this->get(route('settings.backup'))->assertSee('Tersalin')->assertDontSee('Belum pernah');

        $this->delete(route('settings.backup.google.disconnect'))->assertSessionHas('status');
        $this->get(route('settings.backup'))->assertSee('Belum disambung');
    }

    public function test_failed_drive_copy_keeps_the_backup_and_says_why(): void
    {
        Http::fake(['*' => Http::response(['error' => 'invalid_grant'], 400)]);
        DB::table('erp_settings')->insert([
            ['key' => 'google.client_id', 'value' => '1.apps.googleusercontent.com'],
            ['key' => 'google.client_secret', 'value' => encrypt('s', false)],
            ['key' => 'google.refresh_token', 'value' => encrypt('r', false)],
        ]);
        $this->artisan('erp:backup')->assertSuccessful();
        $run = DB::table('backup_runs')->first();
        $this->assertSame(['completed', 'jadwal', null], [$run->status, $run->trigger, $run->offsite_id]);
        $this->assertStringContainsString('Sambungkan ulang', $run->offsite_error);
    }

    public function test_only_backup_managers_open_the_page(): void
    {
        foreach (['admin', 'sales', 'production'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->withSession(['erp_session_version' => $user->session_version]);
            $this->get(route('settings.backup'))->assertForbidden();
            $this->post(route('settings.backup.run'))->assertForbidden();
            $this->get(route('dashboard'))->assertDontSee('Belum ada backup');
        }
    }
}
