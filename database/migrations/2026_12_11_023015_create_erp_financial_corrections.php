<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->unsignedBigInteger('credited_amount')->default(0));
        Schema::create('credit_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->date('credit_on');
            $table->text('reason');
            $table->uuid('request_key')->unique();
            $table->timestamps();
        });
        Schema::create('customer_refunds', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->date('refund_on');
            $table->text('reason');
            $table->uuid('request_key')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_refunds');
        Schema::dropIfExists('credit_notes');
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('credited_amount'));
    }
};
