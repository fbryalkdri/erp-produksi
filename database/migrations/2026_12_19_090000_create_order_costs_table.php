<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Direct costs noted against one order (sablon, ongkir, …) so its margin can be worked out.
     */
    public function up(): void
    {
        if (Schema::hasTable('order_costs')) {
            return;
        }
        Schema::create('order_costs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->constrained()->restrictOnDelete();
            $table->string('description', 120);
            $table->unsignedBigInteger('amount');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_costs');
    }
};
