<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odoo_history_records', function (Blueprint $table): void {
            $table->foreignId('sales_order_id')->nullable()->unique()->constrained('sales_orders')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('odoo_history_records', function (Blueprint $table): void {
            $table->dropUnique(['sales_order_id']);
            $table->dropConstrainedForeignId('sales_order_id');
        });
    }
};
