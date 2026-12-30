<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->string('type', 20);
            $table->boolean('is_cash')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        $accounts = [
            ['ar', 'Piutang usaha', 'asset'], ['unbilled', 'Piutang belum ditagih', 'asset'],
            ['inventory', 'Persediaan bahan', 'asset'], ['wip', 'Barang dalam proses', 'asset'],
            ['finished', 'Persediaan barang jadi', 'asset'], ['transit', 'Persediaan transit', 'asset'],
            ['ap', 'Utang usaha', 'liability'], ['grni', 'Barang diterima belum ditagih', 'liability'],
            ['purchase_clearing', 'Clearing pembelian', 'asset'], ['supplier_advance', 'Uang muka supplier', 'asset'],
            ['customer_advance', 'Uang muka customer', 'liability'], ['deferred', 'Pendapatan ditangguhkan', 'liability'],
            ['revenue', 'Pendapatan penjualan', 'revenue'], ['cogs', 'Harga pokok penjualan', 'expense'],
            ['reject', 'Beban reject', 'expense'], ['operating_expense', 'Beban operasional', 'expense'],
            ['production_clearing', 'Clearing biaya produksi', 'liability'],
        ];
        DB::table('accounts')->insert(array_map(fn (array $account): array => [
            'code' => $account[0], 'name' => $account[1], 'type' => $account[2], 'created_at' => now(), 'updated_at' => now(),
        ], $accounts));

        Schema::create('fiscal_periods', function (Blueprint $table): void {
            $table->id();
            $table->date('starts_on')->unique();
            $table->date('ends_on')->unique();
            $table->boolean('locked')->default(false);
            $table->timestamps();
        });
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id');
            $table->string('event', 32);
            $table->date('entry_date')->index();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at');
            $table->unique(['source_type', 'source_id', 'event']);
        });
        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('debit');
            $table->unsignedBigInteger('credit');
        });
        Schema::create('invoices', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('sales_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->date('issue_date');
            $table->date('due_date')->index();
            $table->string('terms')->nullable();
            $table->string('description');
            $table->string('status', 24)->index();
            $table->unsignedBigInteger('total');
            $table->unsignedBigInteger('paid_amount')->default(0);
            $table->date('paid_on')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('supplier_bills', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->string('vendor_reference', 128);
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('vendor_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->date('issue_date');
            $table->date('due_date')->index();
            $table->string('status', 24);
            $table->unsignedBigInteger('total')->default(0);
            $table->unsignedBigInteger('paid_amount')->default(0);
            $table->date('paid_on')->nullable();
            $table->timestamps();
            $table->unique(['vendor_id', 'vendor_reference']);
        });
        Schema::create('supplier_bill_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('quantity');
            $table->unique(['supplier_bill_id', 'purchase_order_item_id'], 'bill_purchase_line_unique');
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->uuid('request_key')->unique();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('actual_paid_on')->index();
            $table->string('method', 24);
            $table->string('status', 24);
            $table->unsignedBigInteger('amount');
            $table->string('proof_path')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_bill_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->uuid('request_key')->nullable()->unique();
            $table->date('effective_on')->nullable();
            $table->unique(['payment_id', 'invoice_id', 'request_key'], 'payment_invoice_allocation_unique');
        });
        Schema::create('payment_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->string('status', 16);
            $table->date('effective_on');
            $table->boolean('was_late');
            $table->timestamp('created_at');
        });
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('unbilled_value')->default(0);
            $table->unsignedBigInteger('deferred_value')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', fn (Blueprint $table) => $table->dropColumn(['unbilled_value', 'deferred_value']));
        foreach (['payment_status_history', 'payment_allocations', 'payments', 'supplier_bill_items', 'supplier_bills', 'invoices', 'journal_lines', 'journal_entries', 'fiscal_periods', 'accounts'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
