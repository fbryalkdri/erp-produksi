<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 40);
            $table->string('dataset', 40);
            $table->string('checksum', 64)->unique();
            $table->unsignedInteger('row_count');
            $table->json('columns');
            $table->string('status', 24);
            $table->timestamps();
        });
        Schema::create('import_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('source_key_hash', 64);
            $table->longText('encrypted_payload');
            $table->unique(['import_batch_id', 'row_number']);
            $table->unique(['import_batch_id', 'source_key_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('import_batches');
    }
};
