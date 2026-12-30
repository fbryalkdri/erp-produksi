<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->string('description', 255);
            $table->unsignedBigInteger('quantity');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('discount');
            $table->unsignedBigInteger('total');
        });
        DB::table('invoices')->select('id', 'description', 'total')->chunkById(250, function ($invoices): void {
            DB::table('invoice_items')->insert($invoices->map(fn ($invoice): array => [
                'invoice_id' => $invoice->id, 'description' => $invoice->description, 'quantity' => 1,
                'unit_price' => $invoice->total, 'discount' => 0, 'total' => $invoice->total,
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_items');
    }
};
