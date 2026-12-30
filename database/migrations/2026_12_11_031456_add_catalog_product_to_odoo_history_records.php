<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odoo_history_records', function (Blueprint $table): void {
            $table->foreignId('product_id')->nullable()->unique()->constrained('products')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('odoo_history_records', function (Blueprint $table): void {
            $table->dropUnique(['product_id']);
            $table->dropConstrainedForeignId('product_id');
        });
    }
};
