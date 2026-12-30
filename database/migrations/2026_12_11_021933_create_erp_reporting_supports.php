<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->string('category', 100);
            $table->string('description');
            $table->foreignId('vendor_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('expense_on');
            $table->date('paid_on')->nullable();
            $table->string('status', 24);
            $table->string('proof_path')->nullable();
            $table->unsignedBigInteger('amount');
            $table->timestamps();
        });
        Schema::create('cash_transfers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_key')->unique();
            $table->foreignId('from_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('to_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->date('transfer_on');
            $table->unsignedBigInteger('amount');
            $table->string('status', 24);
            $table->timestamps();
        });
        Schema::create('bank_statement_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->date('statement_on');
            $table->string('external_reference', 128);
            $table->string('description');
            $table->bigInteger('amount');
            $table->timestamps();
            $table->unique(['account_id', 'external_reference']);
        });
        Schema::create('bank_matches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bank_statement_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('journal_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->timestamps();
            $table->unique(['bank_statement_line_id', 'journal_line_id'], 'bank_match_unique');
        });
        Schema::create('repeat_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_order_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('interval_days');
            $table->date('due_on')->index();
            $table->timestamps();
            $table->unique(['customer_id', 'sales_order_id', 'interval_days'], 'repeat_reminder_unique');
        });
    }

    public function down(): void
    {
        foreach (['repeat_reminders', 'bank_matches', 'bank_statement_lines', 'cash_transfers', 'expenses'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
