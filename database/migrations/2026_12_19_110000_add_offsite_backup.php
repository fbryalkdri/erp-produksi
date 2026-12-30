<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('erp_settings')) {
            Schema::create('erp_settings', function (Blueprint $table): void {
                $table->string('key', 64)->primary();
                $table->text('value')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('backup_runs')) {
            Schema::create('backup_runs', function (Blueprint $table): void {
                $table->id();
                $table->string('backup_name')->nullable()->unique();
                $table->string('status', 24);
                $table->string('checksum', 64)->nullable();
                $table->unsignedInteger('attachment_count')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }
        Schema::table('backup_runs', function (Blueprint $table): void {
            if (! Schema::hasColumn('backup_runs', 'trigger')) {
                $table->string('trigger', 16)->nullable();
                $table->unsignedBigInteger('size_bytes')->nullable();
                $table->string('offsite_id')->nullable();
                $table->timestamp('offsite_at')->nullable();
                $table->string('offsite_error')->nullable();
                $table->string('verify_error')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->dropColumn(['trigger', 'size_bytes', 'offsite_id', 'offsite_at', 'offsite_error', 'verify_error']);
        });
        Schema::dropIfExists('erp_settings');
    }
};
