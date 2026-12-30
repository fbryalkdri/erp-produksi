<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DirectStockDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_stock_and_sales_work_before_the_lid_migration(): void
    {
        $migration = require database_path('migrations/2026_12_15_035152_add_lid_packages_to_products_and_sales.php');
        $migration->down();

        [$order, $item, $product, $raw] = $this->confirmedOrderWithStock(10, 6);
        $productPage = route('master.edit', ['products', $product]);
        $this->get($productPage)->assertOk()->assertSee('Stok keseluruhan')->assertDontSee('name="lid_product_id"', false);
        $this->put(route('master.update', ['products', $product]), [
            'name' => 'Cup langsung', 'cup_type' => 'Datar', 'size' => '12 oz',
            'sale_price' => 1000, 'lid_product_id' => null,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('sales-orders.edit', $order))->assertOk();
        // The confirmed order went to production on its own.
        $this->get(route('sales-orders.show', $order))->assertOk()->assertSee('Target 6 pcs');

        $delivery = $this->draftDelivery($order, $item, 6);
        $this->post(route('deliveries.dispatch', $delivery), ['lid_from_warehouse' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'location_id' => $raw, 'on_hand' => 4]);
    }

    public function test_active_inventory_can_be_dispatched_without_a_work_order_and_restored_after_failed_delivery(): void
    {
        [$order, $item, $product, $raw] = $this->confirmedOrderWithStock(10, 6);
        $delivery = $this->draftDelivery($order, $item, 4);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'location_id' => $raw, 'on_hand' => 10, 'reserved' => 6]);

        $this->post(route('deliveries.dispatch', $delivery), ['lid_from_warehouse' => 1])->assertRedirect();

        $this->assertDatabaseHas('deliveries', ['id' => $delivery, 'status' => 'dispatched']);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'location_id' => $raw, 'on_hand' => 6, 'reserved' => 2, 'value' => 3000]);
        $this->assertDatabaseHas('stock_reservations', ['sales_order_item_id' => $item, 'held' => 2, 'issued' => 4]);
        $this->assertDatabaseHas('stock_movements', ['source_type' => 'deliveries', 'source_id' => $delivery, 'event' => 'dispatch_out', 'quantity' => -4, 'value' => -2000]);
        $entry = DB::table('journal_entries')->where(['source_type' => 'deliveries', 'source_id' => $delivery, 'event' => 'dispatch'])->value('id');
        $this->assertDatabaseHas('journal_lines', [
            'journal_entry_id' => $entry, 'account_id' => DB::table('accounts')->where('code', 'inventory')->value('id'), 'credit' => 2000,
        ]);

        $this->post(route('deliveries.fail', $delivery), ['date' => Documents::today(), 'reason' => 'Kurir kembali'])->assertRedirect();

        $this->assertDatabaseHas('deliveries', ['id' => $delivery, 'status' => 'failed']);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'location_id' => $raw, 'on_hand' => 10, 'reserved' => 6, 'value' => 5000]);
        $this->assertDatabaseHas('stock_reservations', ['sales_order_item_id' => $item, 'held' => 6, 'issued' => 0]);
        $this->assertDatabaseHas('stock_movements', ['source_type' => 'deliveries', 'source_id' => $delivery, 'event' => 'failed_raw', 'quantity' => 4, 'value' => 2000]);
        $this->assertDatabaseHas('journal_entries', ['source_type' => 'deliveries', 'source_id' => $delivery, 'event' => 'failed']);
    }

    public function test_customer_return_restores_direct_sale_inventory_and_reserves_replacement(): void
    {
        [$order, $item, $product, $raw] = $this->confirmedOrderWithStock(10, 6);
        $delivery = $this->draftDelivery($order, $item, 6);
        $this->post(route('deliveries.dispatch', $delivery), ['lid_from_warehouse' => 1])->assertRedirect();
        $this->post(route('deliveries.receive', $delivery), [
            'delivered_on' => Documents::today(), 'receiver' => 'Customer uji',
        ])->assertRedirect()->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'otomatis diterbitkan'));
        // The whole order arrived, so its invoice is issued at once with the order lines.
        $invoice = DB::table('invoices')->where('sales_order_id', $order)->sole();
        $this->assertSame(['posted', (int) DB::table('sales_orders')->where('id', $order)->value('total')], [$invoice->status, (int) $invoice->total]);
        $this->assertSame(DB::table('sales_order_items')->where('sales_order_id', $order)->count(), DB::table('invoice_items')->where('invoice_id', $invoice->id)->count());
        $line = DB::table('delivery_items')->where('delivery_id', $delivery)->value('id');

        $this->post(route('deliveries.return', $delivery), [
            'request_key' => (string) Str::uuid(), 'delivery_item_id' => $line, 'quantity' => 2,
            'returned_on' => Documents::today(), 'usable' => 1, 'reason' => 'Dua cup cacat kemasan',
        ])->assertRedirect();

        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'location_id' => $raw, 'on_hand' => 6, 'reserved' => 2, 'value' => 3000]);
        $this->assertDatabaseHas('stock_reservations', ['sales_order_item_id' => $item, 'held' => 2, 'issued' => 4]);
        $this->assertDatabaseHas('stock_movements', ['source_type' => 'delivery_returns', 'event' => 'returned', 'quantity' => 2, 'value' => 1000]);
        $entry = DB::table('journal_entries')->where('source_type', 'delivery_returns')->where('event', 'return')->value('id');
        $this->assertDatabaseHas('journal_lines', [
            'journal_entry_id' => $entry, 'account_id' => DB::table('accounts')->where('code', 'inventory')->value('id'), 'debit' => 1000,
        ]);
    }

    public function test_dispatch_reports_insufficient_active_inventory_on_the_delivery_form(): void
    {
        [$order, $item] = $this->confirmedOrderWithStock(3, 6);
        $delivery = $this->draftDelivery($order, $item, 6);

        $this->from(route('deliveries.show', $delivery))->post(route('deliveries.dispatch', $delivery), ['lid_from_warehouse' => 1])
            ->assertRedirect(route('deliveries.show', $delivery))
            ->assertSessionHasErrors(['stock' => 'Stok tersedia untuk CUP-LANGSUNG tidak cukup. Periksa Persediaan dan reservasi order.']);

        $this->assertDatabaseHas('deliveries', ['id' => $delivery, 'status' => 'draft']);
        $this->assertDatabaseMissing('stock_movements', ['source_type' => 'deliveries', 'source_id' => $delivery]);
    }

    public function test_existing_work_order_limits_production_and_requires_qc_stock_for_dispatch(): void
    {
        [$order, $item, $product, $raw] = $this->confirmedOrderWithStock(5004, 1000);
        $orderPage = route('sales-orders.show', $order);
        $work = [
            'sales_order_item_id' => $item, 'target_quantity' => 1000, 'assigned_to' => auth()->id(), 'requires_design' => 0,
        ];
        // Confirmation already opened the work order; an admin's own work order takes the place of the untouched one.
        $this->assertDatabaseCount('work_orders', 1);
        $this->get($orderPage)->assertOk()->assertSee('Target 1.000 pcs')->assertDontSee('Buat work order');
        $this->post(route('work-orders.store', $order), $work)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('work_orders', 1);
        $started = DB::table('work_orders')->value('id');
        $this->post(route('work-orders.start', $started))->assertRedirect();

        $this->from($orderPage)->post(route('work-orders.store', $order), $work)
            ->assertRedirect($orderPage)
            ->assertSessionHasErrors(['target_quantity' => 'CUP-LANGSUNG memiliki sisa target produksi 0 pcs. Periksa work order yang sudah ada.']);
        $this->assertDatabaseCount('work_orders', 1);

        $delivery = $this->draftDelivery($order, $item, 1000);
        $this->from(route('deliveries.show', $delivery))->post(route('deliveries.dispatch', $delivery))
            ->assertSessionHasErrors(['stock' => 'CUP-LANGSUNG membutuhkan 1.000 pcs untuk dikirim. Stok hasil QC untuk item order ini tersedia 0 pcs. Periksa work order pada order penjualan.']);
        $this->assertDatabaseHas('deliveries', ['id' => $delivery, 'status' => 'draft']);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'location_id' => $raw, 'on_hand' => 5004]);
        $this->assertDatabaseMissing('stock_movements', ['source_type' => 'deliveries', 'source_id' => $delivery]);
    }

    public function test_configured_cup_includes_only_missing_lids_and_dispatches_both_skus(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $customer = $documents->create('customers', ['name' => 'Customer paket', 'address' => 'Alamat uji']);
        $lid = $documents->create('products', ['name' => 'LID Injection Frosted', 'sku' => 'LID-INJECTION-FROSTED', 'type' => 'raw', 'sale_price' => 200]);
        $this->post(route('master.store', 'products'), [
            'name' => 'Cup', 'cup_type' => 'Injection Frosted', 'size' => '16 oz',
            'sale_price' => 1000, 'lid_product_id' => $lid,
        ])->assertSessionHasNoErrors();
        $cup = DB::table('products')->where('sku', 'CUP-INJECTION-FROSTED-16-OZ')->value('id');
        $raw = DB::table('locations')->where('code', 'raw')->value('id');
        DB::table('stock_balances')->insert([
            ['product_id' => $cup, 'location_id' => $raw, 'on_hand' => 20, 'value' => 10000],
            ['product_id' => $lid, 'location_id' => $raw, 'on_hand' => 20, 'value' => 2000],
        ]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [
                ['product_id' => $cup, 'units' => 10],
                ['product_id' => $lid, 'units' => 3, 'unit_price' => 0],
            ],
        ])->assertSessionHasNoErrors();

        $order = DB::table('sales_orders')->value('id');
        $cupItem = DB::table('sales_order_items')->where('product_id', $cup)->value('id');
        $this->assertDatabaseHas('sales_order_items', ['id' => $cupItem, 'lid_product_id' => $lid, 'quantity' => 10]);
        $this->assertDatabaseHas('sales_order_items', ['product_id' => $lid, 'quantity' => 7, 'included_lid' => true, 'total' => 0]);
        $this->assertDatabaseHas('sales_orders', ['id' => $order, 'total' => 10000]);
        $this->post(route('sales-orders.confirm', $order))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('sales-orders.credit', $order), ['reason' => 'Termin customer'])->assertRedirect();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $lid, 'location_id' => $raw, 'reserved' => 10]);

        $first = $this->draftDelivery($order, $cupItem, 6);
        $this->post(route('deliveries.dispatch', $first), ['lid_from_warehouse' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $cup, 'location_id' => $raw, 'on_hand' => 14, 'reserved' => 4]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $lid, 'location_id' => $raw, 'on_hand' => 14, 'reserved' => 4]);
        $second = $this->draftDelivery($order, $cupItem, 4);
        $this->post(route('deliveries.dispatch', $second), ['lid_from_warehouse' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $cup, 'location_id' => $raw, 'on_hand' => 10, 'reserved' => 0]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $lid, 'location_id' => $raw, 'on_hand' => 10, 'reserved' => 0]);
    }

    public function test_lid_work_defaults_to_no_design_and_can_complete_qc_without_an_attachment(): void
    {
        [$order, $item] = $this->confirmedOrderWithStock(10, 6, 'LID-INJECTION-FROSTED');
        $this->post(route('work-orders.store', $order), [
            'sales_order_item_id' => $item, 'assigned_to' => auth()->id(), 'target_quantity' => 6,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $work = DB::table('work_orders')->value('id');
        $this->assertDatabaseHas('work_orders', ['id' => $work, 'requires_design' => false, 'status' => 'queued']);
        $this->get(route('work-orders.show', $work))->assertOk()->assertSee('Tanpa desain')
            ->assertSee('Mulai produksi')->assertDontSee('Unggah versi baru');

        $this->post(route('work-orders.start', $work))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('work-orders.issue', $work), [
            'request_key' => (string) Str::uuid(), 'quantity' => 6, 'issue_date' => Documents::today(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('work-orders.complete', $work), [
            'good' => 6, 'rejected' => 0, 'abnormal_rejected' => 0, 'completed_on' => Documents::today(), 'qc_approved' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('design_versions', 0);
        $this->assertDatabaseHas('work_orders', ['id' => $work, 'status' => 'ready', 'good' => 6]);
    }

    /** @return array{int, int, int, int} */
    private function confirmedOrderWithStock(int $onHand, int $orderQuantity, string $sku = 'CUP-LANGSUNG'): array
    {
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $customer = $documents->create('customers', ['name' => 'Customer stok langsung', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Produk stok langsung', 'sku' => $sku, 'type' => 'raw', 'sale_price' => 1000]);
        $raw = DB::table('locations')->where('code', 'raw')->value('id');
        DB::table('stock_balances')->insert(['product_id' => $product, 'location_id' => $raw, 'on_hand' => $onHand, 'value' => $onHand * 500]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [['product_id' => $product, 'units' => $orderQuantity]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $this->post(route('sales-orders.credit', $order->id), ['reason' => 'Termin customer'])->assertRedirect();

        return [$order->id, DB::table('sales_order_items')->where('sales_order_id', $order->id)->value('id'), $product, $raw];
    }

    private function draftDelivery(int $order, int $item, int $quantity): int
    {
        $this->post(route('deliveries.store', $order), [
            'request_key' => (string) Str::uuid(), 'dispatch_on' => Documents::today(),
            'courier' => 'Kurir uji', 'delivery_cost' => 0,
            'items' => [['sales_order_item_id' => $item, 'quantity' => $quantity]],
        ])->assertSessionHasNoErrors();

        return DB::table('deliveries')->latest('id')->value('id');
    }
}
