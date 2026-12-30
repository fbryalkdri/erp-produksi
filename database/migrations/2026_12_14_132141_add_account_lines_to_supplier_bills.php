<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_bills', function (Blueprint $table): void {
            $table->foreignId('purchase_order_id')->nullable()->change();
            $table->foreignId('odoo_import_row_id')->nullable()->unique()->constrained('import_rows')->restrictOnDelete();
        });
        Schema::create('supplier_bill_account_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('description', 500);
            $table->unsignedBigInteger('amount');
            $table->timestamps();
        });
        foreach ([
            ['fixed_assets', 'Aset tetap', 'asset'],
            ['owner_draw', 'Prive pemilik', 'equity'],
            ['salary_expense', 'Gaji karyawan', 'expense'],
        ] as [$code, $name, $type]) {
            DB::table('accounts')->insertOrIgnore(['code' => $code, 'name' => $name, 'type' => $type,
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (DB::table('supplier_bills')->whereNull('purchase_order_id')->exists()) {
            throw new RuntimeException('Tagihan tanpa PO sudah ada; rollback akan merusak relasinya.');
        }
        Schema::dropIfExists('supplier_bill_account_lines');
        Schema::table('supplier_bills', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('odoo_import_row_id');
            $table->foreignId('purchase_order_id')->nullable(false)->change();
        });
    }
};
