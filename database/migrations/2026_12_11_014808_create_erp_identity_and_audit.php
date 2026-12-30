<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role', 24)->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('session_version')->default(0);
        });
        Schema::create('user_permissions', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('permission', 80);
            $table->primary(['user_id', 'permission']);
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 80);
            $table->string('entity_type', 64);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->text('reason')->nullable();
            $table->uuid('correlation_id');
            $table->timestamp('created_at')->index();
            $table->index(['entity_type', 'entity_id']);
        });
        Schema::create('document_sequences', function (Blueprint $table): void {
            $table->string('scope', 24)->primary();
            $table->unsignedBigInteger('value');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('user_permissions');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['role', 'active', 'session_version']));
    }
};
