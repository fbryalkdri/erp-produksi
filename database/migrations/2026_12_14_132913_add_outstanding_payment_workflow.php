<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('accounting_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('payment_mode', 16)->default('direct');
            $table->timestamps();
        });
        DB::table('accounting_policies')->insert(['id' => 1, 'payment_mode' => 'direct', 'created_at' => now(), 'updated_at' => now()]);
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('settlement_mode', 16)->default('direct');
            $table->timestamp('bank_reconciled_at')->nullable();
        });
        Schema::create('bank_payment_matches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bank_statement_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
        });
        foreach ([['outstanding_receipts', 'Penerimaan menunggu bank', 'asset'],
            ['outstanding_payments', 'Pembayaran menunggu bank', 'liability']] as [$code, $name, $type]) {
            DB::table('accounts')->insertOrIgnore(['code' => $code, 'name' => $name, 'type' => $type,
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('payments')->where('settlement_mode', 'outstanding')->exists()) {
            throw new RuntimeException('Pembayaran akun perantara sudah ada; rollback akan merusak jurnal.');
        }
        Schema::dropIfExists('bank_payment_matches');
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn(['settlement_mode', 'bank_reconciled_at']);
        });
        Schema::dropIfExists('accounting_policies');
    }
};
