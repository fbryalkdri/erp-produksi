<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_bills', fn (Blueprint $table) => $table->unsignedBigInteger('credited_amount')->default(0));
        Schema::create('supplier_credit_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->date('allocated_on');
            $table->text('reason');
            $table->uuid('request_key')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_credit_allocations');
        Schema::table('supplier_bills', fn (Blueprint $table) => $table->dropColumn('credited_amount'));
    }
};
