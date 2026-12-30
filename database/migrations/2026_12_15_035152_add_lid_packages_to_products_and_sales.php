<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->foreignId('lid_product_id')->nullable()->constrained('products')->restrictOnDelete();
        });

        foreach (['quotation_items', 'sales_order_items'] as $items) {
            Schema::table($items, function (Blueprint $table): void {
                $table->foreignId('lid_product_id')->nullable()->constrained('products')->restrictOnDelete();
                $table->boolean('included_lid')->default(false);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['sales_order_items', 'quotation_items'] as $items) {
            Schema::table($items, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('lid_product_id');
                $table->dropColumn('included_lid');
            });
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('lid_product_id');
        });
    }
};
