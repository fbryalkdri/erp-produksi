<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Goods from a vendor wait here until someone confirms them into the main stock. */
    public function up(): void
    {
        foreach (DB::table('warehouses')->pluck('id') as $warehouse) {
            DB::table('locations')->insertOrIgnore(['warehouse_id' => $warehouse, 'code' => 'incoming']);
        }
    }

    public function down(): void
    {
        $locations = DB::table('locations')->where('code', 'incoming')->pluck('id');
        if (! DB::table('stock_balances')->whereIn('location_id', $locations)->exists()) {
            DB::table('locations')->whereIn('id', $locations)->delete();
        }
    }
};
