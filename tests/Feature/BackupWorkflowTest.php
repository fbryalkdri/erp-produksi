<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackupWorkflowTest extends TestCase
{
    public function test_backup_encrypts_and_verifies_isolated_snapshot_and_attachments(): void
    {
        $directory = sys_get_temp_dir().'/erp-backup-test-'.Str::uuid();
        mkdir($directory, 0700);
        $database = $directory.'/source.sqlite';
        touch($database);
        config([
            'database.connections.sqlite.database' => $database,
            'erp.backup.path' => $directory,
            'erp.backup.key' => base64_encode(random_bytes(32)),
        ]);
        DB::purge('sqlite');
        Storage::fake('local');
        try {
            $this->artisan('migrate')->assertSuccessful();
            $actor = User::factory()->create();
            Storage::disk('local')->put('expenses/bukti.pdf', 'Lampiran sintetis');
            app(Documents::class)->create('expenses', [
                'number' => 'EXP-UJI', 'category' => 'Operasional', 'description' => 'Uji restore',
                'actor_id' => $actor->id, 'expense_on' => '2026-12-09', 'status' => 'draft', 'amount' => 5000,
                'proof_path' => 'expenses/bukti.pdf',
            ]);
            $this->artisan('erp:backup')->assertSuccessful();
            $run = DB::table('backup_runs')->first();
            $this->assertSame('completed', $run->status);
            $this->assertSame(1, $run->attachment_count);
            $this->assertFileExists($directory.'/'.$run->backup_name);
            $this->assertStringNotContainsString('Lampiran sintetis', file_get_contents($directory.'/'.$run->backup_name));
            $this->artisan('erp:backup-verify')->assertSuccessful();
            $this->assertNotNull(DB::table('backup_runs')->where('id', $run->id)->value('verified_at'));
            file_put_contents($directory.'/'.$run->backup_name, 'corruption', FILE_APPEND);
            $this->artisan('erp:backup-verify')->assertFailed();
        } finally {
            DB::purge('sqlite');
            File::deleteDirectory($directory);
        }
    }
}
