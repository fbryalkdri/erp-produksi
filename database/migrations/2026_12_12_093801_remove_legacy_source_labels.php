<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Strip the former system's name from texts written when legacy orders were activated.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            $name = 'Total order (rincian item belum tersedia)';
            DB::table('products')->where('sku', 'ODOO-SO')->update(['sku' => 'SO-TOTAL', 'name' => $name]);
            DB::table('sales_order_items')->where('sku', 'ODOO-SO')->update([
                'sku' => 'SO-TOTAL', 'name' => $name,
                'description' => DB::raw("REPLACE(description, 'Total order Odoo ', 'Total order ')"),
            ]);
            DB::table('sales_orders')->where('notes', 'like', 'Order pindahan Odoo %')->update([
                'notes' => DB::raw("REPLACE(REPLACE(notes, 'Order pindahan Odoo ', 'Order lama '), 'Rincian item belum diimpor.', 'Rincian item belum tersedia.')"),
            ]);
            DB::table('sales_orders')->where('address', 'like', 'Alamat belum diisi (order pindahan Odoo %')->update([
                'address' => DB::raw("REPLACE(address, '(order pindahan Odoo ', '(order lama ')"),
            ]);
            DB::table('audit_logs')->where('action', 'import.order_moved')->update([
                'after' => DB::raw("REPLACE(after, '\"odoo_reference\"', '\"reference\"')"),
            ]);
            DB::table('audit_logs')->where(['action' => 'create', 'entity_type' => 'products'])->where('after', 'like', '%ODOO-SO%')->update([
                'after' => DB::raw("REPLACE(after, 'ODOO-SO', 'SO-TOTAL')"),
            ]);
            DB::table('audit_logs')->where('entity_type', 'odoo_history_records')->update(['entity_type' => 'imported_records']);
        });
    }

    public function down(): void {}
};
