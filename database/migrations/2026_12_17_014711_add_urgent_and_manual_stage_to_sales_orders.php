<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. The urgent column may already exist from the first sales release, so each column is
     * added only when missing.
     */
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('sales_orders', 'urgent')) {
                $table->boolean('urgent')->default(false);
            }
            if (! Schema::hasColumn('sales_orders', 'manual_stage')) {
                $table->string('manual_stage', 20)->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->dropColumn(array_values(array_filter(['urgent', 'manual_stage'], fn (string $column): bool => Schema::hasColumn('sales_orders', $column))));
        });
    }
};
