<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Old customer invoices from the previous system become ordinary invoices without an order, and what was already paid
 * in the previous system is kept apart, so a later payment adds to it instead of replacing it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invoices', 'opening_paid')) {
            Schema::table('invoices', function (Blueprint $table): void {
                $table->unsignedBigInteger('sales_order_id')->nullable()->change();
            });
            Schema::table('invoices', function (Blueprint $table): void {
                $table->unsignedBigInteger('odoo_import_row_id')->nullable();
                $table->unsignedBigInteger('opening_paid')->default(0);
            });
        }
        if (! Schema::hasColumn('supplier_bills', 'opening_paid')) {
            Schema::table('supplier_bills', function (Blueprint $table): void {
                $table->unsignedBigInteger('opening_paid')->default(0);
            });
            // Old bills carry the part paid in the previous system in paid_amount; keep it once no payment here touched them.
            DB::table('supplier_bills')->whereNotNull('odoo_import_row_id')->where('paid_amount', '>', 0)
                ->whereNotExists(fn ($query) => $query->from('payment_allocations')->whereColumn('payment_allocations.supplier_bill_id', 'supplier_bills.id'))
                ->update(['opening_paid' => DB::raw('paid_amount')]);
        }
    }

    public function down(): void
    {
        Schema::table('supplier_bills', fn (Blueprint $table) => $table->dropColumn('opening_paid'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['odoo_import_row_id', 'opening_paid']));
    }
};
