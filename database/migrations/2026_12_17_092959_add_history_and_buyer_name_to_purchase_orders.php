<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Old purchase orders from the previous system are kept as history (they never move stock), and a
     * buyer who is not a system user is kept by name. Earlier history rows are the ones without item lines.
     */
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('purchase_orders', 'is_history')) {
                $table->boolean('is_history')->default(false);
            }
            if (! Schema::hasColumn('purchase_orders', 'buyer_name')) {
                $table->string('buyer_name', 120)->nullable();
            }
        });
        DB::table('purchase_orders')->where('status', 'received')
            ->whereNotExists(fn ($items) => $items->from('purchase_order_items')->whereColumn('purchase_order_items.purchase_order_id', 'purchase_orders.id'))
            ->whereNotExists(fn ($receipts) => $receipts->from('goods_receipts')->whereColumn('goods_receipts.purchase_order_id', 'purchase_orders.id'))
            ->update(['is_history' => true]);
        DB::table('purchase_orders')->where('is_history', true)->where('notes', 'like', 'Data lama dari sistem sebelumnya%')->update(['notes' => null]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropColumn(array_values(array_filter(['is_history', 'buyer_name'], fn (string $column): bool => Schema::hasColumn('purchase_orders', $column))));
        });
    }
};
