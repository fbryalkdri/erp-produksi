<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odoo_customer_links', function (Blueprint $table): void {
            $table->string('name_hash', 64)->primary();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
        });

        Schema::create('odoo_history_records', function (Blueprint $table): void {
            $table->id();
            $table->string('dataset', 40);
            $table->string('source_key_hash', 64);
            $table->foreignId('import_row_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('reference')->index();
            $table->string('name')->nullable();
            $table->string('source_status')->nullable();
            $table->dateTime('recorded_at')->nullable();
            $table->date('due_on')->nullable();
            $table->unique(['dataset', 'source_key_hash']);
            $table->index(['dataset', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odoo_history_records');
        Schema::dropIfExists('odoo_customer_links');
    }
};
