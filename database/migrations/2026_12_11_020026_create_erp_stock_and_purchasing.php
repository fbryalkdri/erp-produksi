<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
        });
        Schema::create('locations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('code', 24);
            $table->unique(['warehouse_id', 'code']);
        });
        $warehouse = DB::table('warehouses')->insertGetId(['code' => 'MAIN', 'name' => 'Gudang utama']);
        DB::table('locations')->insert(array_map(fn (string $code): array => ['warehouse_id' => $warehouse, 'code' => $code], ['raw', 'wip', 'finished', 'transit', 'quarantine']));
        Schema::create('stock_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('lot_key')->default(0);
            $table->unsignedBigInteger('on_hand')->default(0);
            $table->unsignedBigInteger('reserved')->default(0);
            $table->unsignedBigInteger('value')->default(0);
            $table->unique(['location_id', 'product_id', 'lot_key']);
        });
        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_balance_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('source_line_id');
            $table->string('event', 32);
            $table->bigInteger('quantity');
            $table->bigInteger('value');
            $table->date('effective_on');
            $table->timestamp('created_at');
            $table->unique(['source_type', 'source_id', 'source_line_id', 'event'], 'stock_source_event_unique');
        });
        Schema::create('stock_reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_item_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('stock_balance_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('needed');
            $table->unsignedBigInteger('held');
            $table->unsignedBigInteger('issued')->default(0);
            $table->timestamps();
        });
        Schema::create('purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('vendor_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->date('order_date');
            $table->date('expected_on')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 24)->index();
            $table->unsignedBigInteger('total');
            $table->timestamps();
        });
        Schema::create('purchase_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('sku', 60);
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('unit', 24);
            $table->unsignedInteger('units');
            $table->unsignedInteger('pcs_per_unit');
            $table->unsignedBigInteger('quantity');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('discount');
            $table->unsignedBigInteger('total');
            $table->unsignedBigInteger('received')->default(0);
            $table->unsignedBigInteger('billed')->default(0);
        });
        Schema::create('goods_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key')->unique();
            $table->date('receipt_date');
            $table->string('status', 24);
            $table->timestamps();
        });
        Schema::create('goods_receipt_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('good');
            $table->unsignedBigInteger('damaged');
            $table->unique(['goods_receipt_id', 'purchase_order_item_id'], 'goods_receipt_line_unique');
        });
    }

    public function down(): void
    {
        foreach (['goods_receipt_items', 'goods_receipts', 'purchase_order_items', 'purchase_orders', 'stock_reservations', 'stock_movements', 'stock_balances', 'locations', 'warehouses'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
