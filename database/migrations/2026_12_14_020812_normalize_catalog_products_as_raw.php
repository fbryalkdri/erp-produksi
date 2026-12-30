<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('products')->where('sku', '!=', 'SO-TOTAL')->where('type', '!=', 'raw')
            ->update(['type' => 'raw', 'updated_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Previous product types cannot be reconstructed after normalization.
    }
};
