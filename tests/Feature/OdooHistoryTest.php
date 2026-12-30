<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Domain\Erp\OdooHistory;
use App\Domain\Erp\OdooStockOpening;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use XMLWriter;
use ZipArchive;

class OdooHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_four_exports_publish_idempotently_and_are_browsable_by_the_allowed_roles(): void
    {
        $existing = DB::table('customers')->insertGetId(['name' => 'PELANGGAN A', 'phone' => '0812345']);
        $paths = [
            $this->workbook(
                ['Referensi Order', 'Tanggal Pembuatan', 'Pelanggan', 'Penjual', 'Total', 'Status'],
                [
                    ['SO-UJI-1', 46082.5, 'Pelanggan A', 'Sales Test', 1000000, 'Order Penjualan'],
                    ['SO-UJI-2', 46083, 'Pelanggan Baru', 'Sales Test', 250000, 'Penawaran'],
                ],
            ),
            $this->workbook(
                ['Nama Tampilan', 'Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar'],
                [['Produk Uji', 10, 8, 98765, 987650, 2, 2]],
            ),
            $this->workbook(
                ['ID', 'Nama Jurnal', 'Jenis'],
                [['odoo.journal_uji', 'Jurnal Uji', 'Pembelian']],
            ),
            $this->workbook(
                ['Nomor', 'Rekanan', 'Tanggal Faktur/Tagihan', 'Batas Waktu', 'Total dalam Mata Uang yang Ditanda-Tangani', 'Jumlah Belum Bayar Ditandatangani', 'Status In Payment'],
                [['MOVE-UJI', 'Rekanan Uji', 39267, 39268, '-1234.56', '-456.78', 'In Payment']],
                true,
            ),
        ];

        try {
            $arguments = ['files' => $paths, '--publish' => true];
            $this->artisan('erp:odoo', $arguments)->expectsOutputToContain('5 baru, 0 diperbarui, 0 sama, 0 tidak ditimpa, 1 customer baru.')->assertSuccessful();
            $this->artisan('erp:odoo', $arguments)->expectsOutputToContain('0 baru, 0 diperbarui, 0 sama, 0 tidak ditimpa, 0 customer baru.')->assertSuccessful();

            $this->assertDatabaseCount('odoo_history_records', 5);
            $this->assertDatabaseCount('customers', 2);
            $this->assertDatabaseCount('odoo_customer_links', 2);
            $this->assertDatabaseHas('customers', ['id' => $existing, 'name' => 'PELANGGAN A', 'phone' => '0812345']);
            $this->assertDatabaseHas('odoo_history_records', ['reference' => 'SO-UJI-1', 'customer_id' => $existing, 'recorded_at' => '2026-03-01 12:00:00']);
            $this->assertDatabaseHas('odoo_history_records', ['reference' => 'MOVE-UJI', 'recorded_at' => '2011-07-05 00:00:00', 'due_on' => '2011-07-06']);
            $this->assertSame(4, DB::table('import_batches')->where('status', 'published')->count());
            foreach (['sales_orders', 'quotations', 'stock_movements', 'journal_entries', 'invoices', 'supplier_bills', 'payments'] as $table) {
                $this->assertDatabaseCount($table, 0);
            }
            $this->assertDatabaseCount('products', 1);
            $this->assertDatabaseHas('products', ['name' => 'Produk Uji', 'sku' => 'PRODUK-UJI', 'type' => 'raw', 'sale_price' => 0]);

            $sales = User::factory()->create(['role' => 'sales']);
            $this->actingAs($sales)->withSession(['erp_session_version' => 0]);
            $order = DB::table('odoo_history_records')->where('reference', 'SO-UJI-1')->value('id');
            $quote = DB::table('odoo_history_records')->where('reference', 'SO-UJI-2')->value('id');
            $variant = DB::table('odoo_history_records')->where('reference', 'Produk Uji')->value('id');
            $product = DB::table('odoo_history_records')->where('id', $variant)->value('product_id');
            $this->get(route('sales-orders.index', ['q' => 'SO-UJI', 'to' => '2026-03-01', 'status' => 'confirmed', 'customer' => $existing]))
                ->assertOk()->assertSee('SO-UJI-1')->assertSee('01/03/2026')->assertSee('1.000.000')->assertDontSee('SO-UJI-2')->assertDontSee('Riwayat Odoo')
                ->assertSee(route('sales-orders.document', $order));
            $this->get(route('sales-orders.document', $order))->assertOk()->assertSee('Rincian item belum tersedia');
            $this->get(route('quotations.document', $order))->assertNotFound();
            $this->get(route('quotations.index'))->assertOk()->assertSee(route('quotations.document', $quote))->assertDontSee('SO-UJI-1');
            $this->get(route('dashboard'))->assertOk()->assertSee('SO-UJI-1')->assertDontSee('Riwayat Odoo');
            $this->get(route('reports.show', ['report' => 'orders', 'from' => '2026-03-01', 'to' => '2026-03-02']))->assertOk()->assertSee('SO-UJI-1');
            $this->get(route('master.index', ['module' => 'products', 'q' => 'Produk Uji']))
                ->assertOk()->assertSee('data-live-search-results="1"', false)
                ->assertSee('Produk Uji')->assertSee(route('master.edit', ['products', $product]));
            $this->get(route('products.variant', $variant))->assertRedirect(route('master.edit', ['products', $product]));
            $this->patch(route('products.variant.archive', $variant), ['archived' => 1])->assertForbidden();
            $this->get(route('accounting.journals'))->assertForbidden();
            $this->get('/riwayat-odoo')->assertNotFound();

            $owner = User::factory()->create(['role' => 'owner']);
            $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
            $this->get(route('accounting.journals'))->assertOk()->assertSee('Jurnal Uji')->assertSee('MOVE-UJI')->assertSee('-1.234,56');
            $this->get(route('accounting.journals', ['q' => 'MOVE-UJI']))->assertOk()->assertSee('Dalam pembayaran')->assertSee('-1.234,56')->assertSee('-456,78');
            $this->get(route('master.edit', ['products', $product, 'stock_import' => 1]))->assertOk()
                ->assertSee('name="stock[average_cost]" type="number" step="any" value="98765"', false)
                ->assertSee('name="stock[total_value]" type="number" step="any" value="987650"', false);
            $this->patch(route('products.variant.archive', $variant), ['archived' => 1])->assertStatus(409);
            $this->artisan('erp:odoo', ['files' => [$paths[1]], '--publish' => true])->assertSuccessful();
            $this->assertDatabaseCount('products', 1);
            $this->get(route('master.index', ['module' => 'products', 'q' => 'PRODUK-UJ', 'product_status' => 'active']))
                ->assertOk()->assertSee('data-live-search-results="1"', false)->assertSee('Produk Uji');
            $this->get(route('master.index', ['module' => 'products', 'q' => 'SKU-TIDAK-ADA']))
                ->assertOk()->assertSee('data-live-search-results="0"', false)->assertSee('Tidak ada hasil yang cocok');
            $this->get(route('master.edit', ['products', $product, 'stock_import' => 1]))->assertOk()
                ->assertSee('name="stock[average_cost]" type="number" step="any" value="98765"', false);
            $this->delete(route('master.destroy', ['products', $product]))->assertRedirect(route('master.edit', ['products', $product]))
                ->assertSessionHasErrors('delete');
            $this->assertDatabaseHas('odoo_history_records', ['id' => $variant, 'product_id' => $product]);
            $this->assertDatabaseCount('stock_movements', 0);
        } finally {
            foreach ($paths as $path) {
                unlink($path);
            }
        }
    }

    public function test_a_failed_publish_leaves_all_validated_batches_in_staging(): void
    {
        $columns = ['Referensi Order', 'Tanggal Pembuatan', 'Pelanggan', 'Penjual', 'Total', 'Status'];
        $good = $this->workbook($columns, [['SO-VALID', 46082, 'Pelanggan baik', 'Sales', 1000, 'Order Penjualan']]);
        $bad = $this->workbook($columns, [['SO-INVALID', '2026-02-30', 'Pelanggan gagal', 'Sales', 2000, 'Order Penjualan']]);
        try {
            $this->artisan('erp:odoo', ['files' => [$good, $bad], '--publish' => true])
                ->expectsOutputToContain('Tanggal ekspor tidak valid.')
                ->assertFailed();

            $this->assertDatabaseCount('import_batches', 2);
            $this->assertSame(2, DB::table('import_batches')->where('status', 'staged')->count());
            $this->assertDatabaseCount('customers', 0);
            $this->assertDatabaseCount('odoo_history_records', 0);
        } finally {
            unlink($good);
            unlink($bad);
        }
    }

    public function test_imported_products_are_tidied_and_their_stock_is_usable_without_confirming_each_product(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 12)->setTime(10, 0));
        $path = $this->workbook(
            ['Nama Tampilan', 'Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar'],
            [
                ['CUP INJECT PP 14 OZ DATAR FROSTED', 6004, 5004, 620, 3722480, 0, 1000],
                ['[CUP-12] CUP INJECT PP 12 OZ DATAR FROSTED', 300, 300, 600, 180000, 0, 0],
                ['TUTUP CUP CADANGAN', 12, 10, 100, 1200, 0, 2],
            ],
        );
        try {
            $this->artisan('erp:odoo', ['files' => [$path], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }
        $product = DB::table('products')->where('sku', 'CUP-INJECT-PP-14-OZ-DATAR-FROSTED')->first();
        $other = DB::table('products')->where('sku', 'like', 'CUP-12%')->first();
        $spare = DB::table('products')->where('sku', 'TUTUP-CUP-CADANGAN')->first();
        $owner = User::factory()->create(['role' => 'owner']);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
        $customer = $documents->create('customers', ['name' => 'Kopi lama', 'address' => 'Alamat uji']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [['product_id' => $product->id, 'units' => 400, 'unit_price' => 1250]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->value('id');
        $item = DB::table('sales_order_items')->where('sales_order_id', $order)->value('id');
        $this->post(route('sales-orders.confirm', $order))->assertRedirect();

        $this->artisan('erp:sync-products')->expectsOutputToContain('Stok impor diaktifkan: 3')->assertSuccessful();

        // Names follow "nama jenis ukuran", the price comes from the latest order and the stock is usable right away.
        $this->assertDatabaseHas('products', ['id' => $product->id, 'name' => 'Cup Inject PP Datar Frosted 14 oz',
            'cup_type' => 'Inject PP Datar Frosted', 'size' => '14 oz', 'sale_price' => 1250, 'sku' => 'CUP-INJECT-PP-14-OZ-DATAR-FROSTED']);
        $this->assertDatabaseHas('products', ['id' => $other->id, 'name' => 'Cup Inject PP Datar Frosted 12 oz', 'sale_price' => 0]);
        $this->assertDatabaseHas('products', ['id' => $spare->id, 'name' => 'TUTUP CUP CADANGAN']);
        $raw = DB::table('locations')->where('code', 'raw')->value('id');
        // Odoo held 1.000 pcs for orders: 400 go to the open order, the rest stays usable.
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product->id, 'location_id' => $raw, 'on_hand' => 6004, 'reserved' => 400]);
        $this->assertDatabaseHas('stock_reservations', ['sales_order_item_id' => $item, 'held' => 400]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $other->id, 'location_id' => $raw, 'on_hand' => 300]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $spare->id, 'location_id' => $raw, 'on_hand' => 12, 'reserved' => 0]);

        $this->get(route('inventory.index'))->assertRedirect(route('master.index', 'products'));
        $this->get(route('master.index', 'products'))->assertOk()->assertSee('Produk &amp; stok', false)
            ->assertSee('Cup Inject PP Datar Frosted 14 oz')->assertSee('6.004 pcs')->assertSee('5.604 pcs')->assertSee('Isi harga');
        $this->get(route('master.edit', ['products', $product->id]))->assertOk()
            ->assertSee('value="Cup"', false)->assertSee('value="Inject PP Datar Frosted"', false)->assertSee('value="14 oz"', false)
            ->assertSee('value="1250"', false)->assertSee('Stok keseluruhan')->assertSee('value="6004"', false)->assertSee('value="5604"', false)
            ->assertDontSee('name="sku"', false)->assertDontSee('stock[on_hand]');

        $this->put(route('master.update', ['products', $product->id]), [
            'name' => 'Cup', 'cup_type' => 'Inject PP Datar Frosted', 'size' => '14 OZ', 'sale_price' => 1300,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'name' => 'Cup Inject PP Datar Frosted 14 oz', 'sale_price' => 1300]);

        $this->artisan('erp:sync-products')->expectsOutputToContain('Stok impor diaktifkan: 0')->assertSuccessful();
        $this->assertSame(3, DB::table('stock_movements')->where('event', 'opening_import')->count());

        $this->actingAs(User::factory()->create(['role' => 'sales']))->withSession(['erp_session_version' => 0]);
        $this->get(route('master.edit', ['products', $product->id]))->assertOk()->assertSee('Inject PP Datar Frosted')
            ->assertSee('Stok keseluruhan')->assertDontSee('name="on_hand"', false);
    }

    public function test_imported_stock_can_be_activated_for_a_single_product_after_a_draft_delivery_exists(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 12)->setTime(10, 0));
        $path = $this->workbook(
            ['Nama Tampilan', 'Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar'],
            [
                ['CUP INJECT PP 14 OZ DATAR FROSTED', 5004, 5004, 620, 3102480, 0, 0],
                ['CUP INJECT PP 12 OZ DATAR FROSTED', 14500, 14500, 580, 8410000, 0, 0],
            ],
        );
        try {
            $this->artisan('erp:odoo', ['files' => [$path], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }
        $cup = DB::table('products')->where('sku', 'CUP-INJECT-PP-14-OZ-DATAR-FROSTED')->value('id');
        $otherCup = DB::table('products')->where('sku', 'CUP-INJECT-PP-12-OZ-DATAR-FROSTED')->value('id');
        $today = Documents::today();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
        $customer = $documents->create('customers', ['name' => 'Kopi Koneksa', 'address' => 'Alamat uji']);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => $today,
            'items' => [['product_id' => $cup, 'units' => 1000, 'unit_price' => 1350]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->value('id');
        $item = DB::table('sales_order_items')->where('sales_order_id', $order)->value('id');
        $this->post(route('sales-orders.confirm', $order))->assertRedirect();
        $this->post(route('sales-orders.credit', $order), ['reason' => 'Termin customer'])->assertRedirect();
        $this->assertDatabaseHas('stock_reservations', ['sales_order_item_id' => $item, 'held' => 0, 'issued' => 0]);
        $this->post(route('deliveries.store', $order), [
            'request_key' => (string) Str::uuid(), 'dispatch_on' => $today, 'courier' => 'Kurir uji', 'delivery_cost' => 0,
            'items' => [['sales_order_item_id' => $item, 'quantity' => 1000]],
        ])->assertSessionHasNoErrors();
        $delivery = DB::table('deliveries')->value('id');
        $productPage = route('master.edit', ['products', $cup]);
        $this->get($productPage)->assertOk()->assertDontSee('stock[on_hand]')->assertSee('Stok keseluruhan')
            ->assertViewHas('stock', fn ($stock): bool => (int) ($stock->on_hand ?? 0) === 0);
        $this->from(route('deliveries.show', $delivery))->post(route('deliveries.dispatch', $delivery), ['lid_from_warehouse' => 1])
            ->assertSessionHasErrors(['stock' => 'Stok tersedia untuk CUP-INJECT-PP-14-OZ-DATAR-FROSTED tidak cukup. Minta owner mengaktifkan stok awal di Persediaan atau detail produk.']);
        $this->assertDatabaseHas('deliveries', ['id' => $delivery, 'status' => 'draft']);

        $this->from($productPage)->post(route('inventory.opening-import'), ['opening_on' => $today, 'product_id' => $cup])
            ->assertRedirect($productPage)->assertSessionHas('status', '1 produk diaktifkan sebagai stok awal.');
        $this->assertDatabaseMissing('stock_balances', ['product_id' => $otherCup]);

        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => $today,
            'items' => [['product_id' => $cup, 'units' => 250, 'unit_price' => 1350]],
        ])->assertSessionHasNoErrors();
        $reservedOrder = DB::table('sales_orders')->max('id');
        $this->post(route('sales-orders.confirm', $reservedOrder))->assertRedirect()->assertSessionHasNoErrors();

        $this->get($productPage)->assertOk()->assertSee('value="5004"', false)->assertSee('value="4754"', false);
        $this->get(route('master.index', 'products'))->assertOk()
            ->assertViewHas('rows', fn ($rows): bool => (int) $rows->firstWhere('id', $cup)->available === 4754);
        $this->assertSame([$otherCup], app(OdooStockOpening::class)->candidates()->where('status', '!=', 'active')->pluck('product_id')->all());
        $this->post(route('deliveries.dispatch', $delivery), ['lid_from_warehouse' => 1])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('deliveries', ['id' => $delivery, 'status' => 'dispatched']);
        $raw = DB::table('locations')->where('code', 'raw')->value('id');
        $transit = DB::table('locations')->where('code', 'transit')->value('id');
        $this->assertDatabaseHas('stock_balances', ['product_id' => $cup, 'location_id' => $raw, 'on_hand' => 4004, 'value' => 2482480]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $cup, 'location_id' => $transit, 'on_hand' => 1000, 'value' => 620000]);
        $this->get($productPage)->assertOk()->assertSee('value="4004"', false)->assertSee('value="3754"', false)->assertDontSee('5.004');
        $this->get(route('master.index', 'products'))->assertOk()
            ->assertViewHas('rows', fn ($rows): bool => (int) $rows->firstWhere('id', $cup)->available === 3754);
        $this->get(route('master.edit', ['products', $cup, 'stock_import' => 1]))->assertNotFound();
    }

    public function test_lid_opening_preserves_old_reservations_and_unused_work_can_ship_from_warehouse(): void
    {
        $path = $this->workbook(
            ['Nama Tampilan', 'Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar'],
            [['LID INJECTION FROSTED', 23080, 22080, 300, 6924000, 0, 1000]],
        );
        try {
            $this->artisan('erp:odoo', ['files' => [$path], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(10, 0));
        $today = Documents::today();
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
        $product = DB::table('products')->where('sku', 'LID-INJECTION-FROSTED')->value('id');
        $orders = [];
        foreach (['Customer reservasi lama', 'Customer pengiriman'] as $name) {
            $customer = $documents->create('customers', ['name' => $name, 'address' => 'Alamat uji']);
            $this->post(route('sales-orders.store'), [
                'customer_id' => $customer, 'order_date' => $today, 'items' => [['product_id' => $product, 'units' => 1000]],
            ])->assertSessionHasNoErrors();
            $order = DB::table('sales_orders')->where('customer_id', $customer)->first();
            $this->post(route('sales-orders.confirm', $order->id))->assertRedirect()->assertSessionHasNoErrors();
            $orders[] = $order->id;
        }
        [$reservedOrder, $shippingOrder] = $orders;
        $reservedItem = DB::table('sales_order_items')->where('sales_order_id', $reservedOrder)->value('id');
        $shippingItem = DB::table('sales_order_items')->where('sales_order_id', $shippingOrder)->value('id');
        $this->assertSame('reserved', app(OdooStockOpening::class)->candidates($product)->first()['status']);

        $this->post(route('inventory.opening-import'), [
            'opening_on' => $today, 'product_id' => $product, 'reservations' => [$reservedItem => 999],
        ])->assertSessionHasErrors('reservations');
        $this->assertDatabaseCount('stock_movements', 0);
        $this->post(route('inventory.opening-import'), [
            'opening_on' => $today, 'product_id' => $product, 'reservations' => [$reservedItem => 1000],
        ])->assertSessionHasNoErrors()->assertSessionHas('status', '1 produk diaktifkan sebagai stok awal.');
        $raw = DB::table('locations')->where('code', 'raw')->value('id');
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'location_id' => $raw, 'on_hand' => 23080, 'reserved' => 1000, 'value' => 6924000]);
        $this->assertDatabaseHas('stock_reservations', ['sales_order_item_id' => $reservedItem, 'held' => 1000]);
        $this->get(route('master.index', 'products'))->assertOk()
            ->assertViewHas('rows', fn ($rows): bool => (int) $rows->firstWhere('id', $product)->available === 22080);

        $this->post(route('work-orders.store', $shippingOrder), [
            'sales_order_item_id' => $shippingItem, 'assigned_to' => $owner->id, 'target_quantity' => 1000, 'requires_design' => 0,
        ])->assertSessionHasNoErrors();
        $work = DB::table('work_orders')->value('id');
        $this->post(route('deliveries.store', $shippingOrder), [
            'request_key' => (string) Str::uuid(), 'dispatch_on' => $today, 'courier' => 'Kurir uji', 'delivery_cost' => 0,
            'items' => [['sales_order_item_id' => $shippingItem, 'quantity' => 1000]],
        ])->assertSessionHasNoErrors();
        $delivery = DB::table('deliveries')->value('id');
        $this->get(route('deliveries.show', $delivery))->assertOk()->assertSee('Kirim dari stok gudang untuk barang yang work order-nya belum dimulai');
        $this->post(route('deliveries.dispatch', $delivery))->assertSessionHasErrors('stock');
        $this->post(route('deliveries.dispatch', $delivery), ['lid_from_warehouse' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('deliveries', ['id' => $delivery, 'status' => 'dispatched']);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'location_id' => $raw, 'on_hand' => 22080, 'reserved' => 1000, 'value' => 6624000]);
        // Everything left the warehouse, so the untouched work order leaves the production queue.
        $this->assertDatabaseMissing('work_orders', ['id' => $work]);
    }

    public function test_validated_odoo_stock_becomes_operational_once_with_balanced_opening_journal(): void
    {
        $path = $this->workbook(
            ['Nama Tampilan', 'Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar'],
            [
                ['CUP INJECT PP 12 OZ DATAR HITAM', 1600, 1600, 530, 848000, 0, 0],
                ['TUTUP CUP CADANGAN', 12, 10, 100, 1200, 0, 2],
            ],
        );
        try {
            $this->artisan('erp:odoo', ['files' => [$path], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }

        $product = DB::table('products')->where('sku', 'CUP-INJECT-PP-12-OZ-DATAR-HITAM')->first();
        $blocked = DB::table('products')->where('sku', 'TUTUP-CUP-CADANGAN')->first();
        $this->assertNotNull($product);
        $this->assertNotNull($blocked);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->assertSame(['ready', 'reserved'], app(OdooStockOpening::class)->candidates()->sortBy('product_id')->pluck('status')->values()->all());
        $this->post(route('inventory.opening-import'), ['opening_on' => Documents::today()])->assertForbidden();

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $today = Documents::today();
        $locked = DB::table('fiscal_periods')->insertGetId([
            'starts_on' => substr($today, 0, 7).'-01',
            'ends_on' => CarbonImmutable::parse($today)->endOfMonth()->toDateString(),
            'locked' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->post(route('inventory.opening-import'), ['opening_on' => $today])->assertStatus(409);
        $this->assertDatabaseCount('stock_movements', 0);
        DB::table('fiscal_periods')->where('id', $locked)->update(['locked' => false]);
        $this->post(route('inventory.opening-import'), ['opening_on' => $today])->assertRedirect()
            ->assertSessionHas('status', '1 produk diaktifkan sebagai stok awal.');

        $balance = DB::table('stock_balances')->where('product_id', $product->id)->first();
        $this->assertSame(1600, (int) $balance->on_hand);
        $this->assertSame(848000, (int) $balance->value);
        $this->assertDatabaseMissing('stock_balances', ['product_id' => $blocked->id, 'on_hand' => 12]);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('stock_movements', ['stock_balance_id' => $balance->id, 'quantity' => 1600, 'value' => 848000, 'event' => 'opening_import']);
        $entry = DB::table('journal_entries')->where('event', 'opening_import')->first();
        $this->assertNotNull($entry);
        $lines = DB::table('journal_lines as line')->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('line.journal_entry_id', $entry->id)->pluck('line.debit', 'account.code');
        $this->assertSame(848000, (int) $lines['inventory']);
        $this->assertSame(0, (int) $lines['opening_balance']);
        $this->assertSame(848000, (int) DB::table('journal_lines as line')->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('line.journal_entry_id', $entry->id)->where('account.code', 'opening_balance')->value('line.credit'));

        $this->assertSame([$blocked->id], app(OdooStockOpening::class)->candidates()->where('status', '!=', 'active')->pluck('product_id')->values()->all());
        $this->post(route('inventory.opening-import'), ['opening_on' => $today])->assertRedirect()
            ->assertSessionHas('status', '0 produk diaktifkan sebagai stok awal.');
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('journal_entries', 1);

        $grown = $this->workbook(
            ['Nama Tampilan', 'Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar'],
            [
                ['CUP INJECT PP 12 OZ DATAR HITAM', 900, 900, 530, 477000, 0, 700],
                ['TUTUP CUP CADANGAN', 12, 10, 100, 1200, 0, 2],
            ],
        );
        try {
            $this->artisan('erp:odoo', ['files' => [$grown], '--publish' => true])
                ->expectsOutputToContain('0 baru, 0 diperbarui, 1 sama, 1 tidak ditimpa')->assertSuccessful();
        } finally {
            unlink($grown);
        }
        $this->get(route('master.index', 'products'))->assertOk()->assertSee('1.600 pcs');

        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->put(route('master.update', ['products', $product->id]), [
            'name' => 'Cup', 'cup_type' => 'Inject PP Datar Hitam', 'size' => '12 oz', 'sale_price' => 950,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'sale_price' => 950]);
    }

    public function test_odoo_sales_rows_can_be_corrected_by_admins_and_move_between_lists(): void
    {
        $path = $this->workbook(
            ['Referensi Order', 'Tanggal Pembuatan', 'Pelanggan', 'Penjual', 'Aktivitas', 'Total', 'Status'],
            [['S00100', 46082.5, 'Pelanggan A', 'Arga', 'Telepon ulang', 1000000, 'Order Penjualan']],
        );
        try {
            $this->artisan('erp:odoo', ['files' => [$path], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }
        $record = DB::table('odoo_history_records')->where('reference', 'S00100')->first();
        $other = DB::table('customers')->insertGetId(['name' => 'Pelanggan B', 'created_at' => now(), 'updated_at' => now()]);
        $form = ['reference' => 'S00100-R', 'recorded_at' => '2026-03-02T08:30:00', 'customer_id' => $other, 'seller' => 'Budi',
            'activity' => 'Sudah dihubungi', 'total' => '1250000', 'status' => 'Penawaran'];

        $this->actingAs(User::factory()->create(['role' => 'sales']))->withSession(['erp_session_version' => 0]);
        $this->get(route('sales-orders.document', $record->id))->assertOk()->assertDontSee('Simpan perubahan')->assertSee('Telepon ulang');
        $this->put(route('sales-orders.document.update', $record->id), $form)->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'admin']))->withSession(['erp_session_version' => 0]);
        $this->get(route('sales-orders.document', $record->id))->assertOk()->assertSee('Simpan perubahan')
            ->assertSee('value="S00100"', false)->assertSee('value="2026-03-01T12:00:00"', false)
            ->assertSee('value="1000000"', false)->assertSee('Telepon ulang');
        $this->put(route('sales-orders.document.update', $record->id), ['total' => 'abc'] + $form)->assertSessionHasErrors('total');
        $this->put(route('sales-orders.document.update', $record->id), $form)->assertRedirect(route('quotations.index'));

        $this->assertDatabaseHas('odoo_history_records', ['id' => $record->id, 'reference' => 'S00100-R', 'name' => 'Pelanggan B',
            'customer_id' => $other, 'source_status' => 'Penawaran', 'recorded_at' => '2026-03-02 08:30:00']);
        $after = json_decode(DB::table('audit_logs')->where('action', 'import.sale_updated')->value('after'), true);
        $this->assertSame('1250000', $after['Total']);
        $this->assertSame('Budi', $after['Penjual']);
        $this->get(route('quotations.document', $record->id))->assertOk()->assertSee('value="1250000"', false)->assertSee('Sudah dihubungi');
        $this->get(route('sales-orders.document', $record->id))->assertNotFound();
        $this->get(route('quotations.index'))->assertOk()->assertSee('S00100-R')->assertSee('1.250.000');
        $this->get(route('sales-orders.index'))->assertOk()->assertDontSee('S00100-R');

        $this->put(route('quotations.document.update', $record->id), $form)->assertRedirect();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'import.sale_updated')->count());
    }

    public function test_reuploading_a_grown_export_adds_new_rows_and_keeps_erp_corrections(): void
    {
        $columns = ['Referensi Order', 'Tanggal Pembuatan', 'Pelanggan', 'Penjual', 'Aktivitas', 'Total', 'Status'];
        $corrected = ['S00100', 46082.5, 'Pelanggan A', 'Arga', 'Telepon', 1000000, 'Order Penjualan'];
        $unchanged = ['S00101', 46082.5, 'Pelanggan A', 'Arga', 'Telepon', 2000000, 'Order Penjualan'];
        $changed = ['S00102', 46082.5, 'Pelanggan A', 'Arga', 'Telepon', 3000000, 'Penawaran'];
        $admin = User::factory()->create(['role' => 'owner']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);

        $first = $this->workbook($columns, [$corrected, $unchanged, $changed]);
        try {
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($first)]])->assertSessionHasNoErrors();
        } finally {
            unlink($first);
        }
        $record = DB::table('odoo_history_records')->where('reference', 'S00100')->first();
        $other = DB::table('customers')->insertGetId(['name' => 'Pelanggan B', 'created_at' => now(), 'updated_at' => now()]);
        $this->put(route('sales-orders.document.update', $record->id), ['reference' => 'S00100', 'recorded_at' => '2026-03-02T08:30:00',
            'customer_id' => $other, 'seller' => 'Budi', 'activity' => 'Sudah dihubungi', 'total' => '1250000', 'status' => 'Order Penjualan'])
            ->assertRedirect();

        $changed[5] = 3500000;
        $second = $this->workbook($columns, [$corrected, $unchanged, $changed,
            ['S00103', 46083.5, 'Pelanggan C', 'Arga', 'Telepon', 500000, 'Order Penjualan']]);
        try {
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($second)]])->assertSessionHasNoErrors()
                ->assertSessionHas('status', '1 file diproses: 1 baris baru, 1 diperbarui, 1 sama dengan data tersimpan, '
                    .'1 tidak ditimpa karena sudah dikoreksi atau dipakai di ERP, 1 customer baru.');
        } finally {
            unlink($second);
        }

        $this->assertDatabaseHas('odoo_history_records', ['id' => $record->id, 'name' => 'Pelanggan B', 'customer_id' => $other,
            'import_row_id' => $record->import_row_id]);
        $history = app(OdooHistory::class);
        $total = fn (string $reference): string => $history->decode(DB::table('import_rows')
            ->where('id', DB::table('odoo_history_records')->where('reference', $reference)->value('import_row_id'))->value('encrypted_payload'))['Total'];
        $this->assertSame('1250000', $total('S00100'));
        $this->assertSame('3500000', $total('S00102'));
        $this->assertDatabaseCount('odoo_history_records', 4);
    }

    public function test_odoo_journal_entries_can_be_corrected_by_the_owner_only(): void
    {
        $path = $this->workbook(
            ['Nomor', 'Rekanan', 'Tanggal Faktur/Tagihan', 'Batas Waktu', 'Pengingat Terakhir', 'Referensi', 'Untaxed Amount Signed Currency',
                'Total dalam Mata Uang yang Ditanda-Tangani', 'Jumlah Belum Bayar Ditandatangani', 'Status In Payment'],
            [['BILL/2026/12/0001', 'Akum', 46361, 46363, '', '', -600000, -600000, -600000, 'In Payment']],
        );
        try {
            $this->artisan('erp:odoo', ['files' => [$path], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }
        $entry = DB::table('odoo_history_records')->where('reference', 'BILL/2026/12/0001')->value('id');
        $form = ['number' => 'BILL/2026/12/0001', 'partner' => 'Rekanan Contoh', 'document_date' => '2026-12-05', 'due_on' => '2026-12-10',
            'reminder_on' => '2026-12-08', 'reference' => 'INV-CONTOH-9', 'untaxed' => '-600000', 'total' => '-650000', 'outstanding' => '0', 'status' => 'Paid'];

        $admin = User::factory()->create(['role' => 'admin']);
        DB::table('user_permissions')->insert([['user_id' => $admin->id, 'permission' => 'finance.view_ledger'], ['user_id' => $admin->id, 'permission' => 'finance.view_cost']]);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->get(route('accounting.journals'))->assertOk()->assertSee(route('accounting.journals.entry', $entry));
        $this->get(route('accounting.journals.entry', $entry))->assertOk()->assertDontSee('Simpan perubahan')->assertSee('-600.000')->assertSee('07/12/2026');
        $this->put(route('accounting.journals.entry.update', $entry), $form)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'sales']))->withSession(['erp_session_version' => 0]);
        $this->get(route('accounting.journals.entry', $entry))->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
        $this->get(route('accounting.journals.entry', $entry))->assertOk()->assertSee('Simpan perubahan')
            ->assertSee('value="2026-12-05"', false)->assertSee('value="2026-12-07"', false)->assertSee('value="-600000"', false);
        $this->put(route('accounting.journals.entry.update', $entry), ['status' => 'Lain'] + $form)->assertSessionHasErrors('status');
        $this->put(route('accounting.journals.entry.update', $entry), $form)->assertRedirect(route('accounting.journals'));

        $this->assertDatabaseHas('odoo_history_records', ['id' => $entry, 'name' => 'Rekanan Contoh', 'source_status' => 'Paid',
            'recorded_at' => '2026-12-05 00:00:00', 'due_on' => '2026-12-10']);
        $after = json_decode(DB::table('audit_logs')->where('action', 'import.journal_entry_updated')->value('after'), true);
        $this->assertSame(['Rekanan' => 'Rekanan Contoh', 'Batas Waktu' => '2026-12-10', 'Pengingat Terakhir' => '2026-12-08', 'Referensi' => 'INV-CONTOH-9',
            'Total dalam Mata Uang yang Ditanda-Tangani' => '-650000', 'Jumlah Belum Bayar Ditandatangani' => '0', 'Status In Payment' => 'Paid'], $after);
        $this->get(route('accounting.journals', ['q' => 'Rekanan Contoh']))->assertOk()->assertSee('Lunas')->assertSee('-650.000');
        $this->get(route('accounting.journals.entry', $entry))->assertOk()->assertSee('value="INV-CONTOH-9"', false)->assertSee('value="2026-12-08"', false);

        $this->put(route('accounting.journals.entry.update', $entry), $form)->assertRedirect();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'import.journal_entry_updated')->count());
    }

    public function test_sheet_price_and_name_columns_shape_the_product_even_after_its_stock_is_active(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 12)->setTime(10, 0));
        $columns = ['Nama Tampilan', 'Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar', 'Harga Jual'];
        $path = $this->workbook($columns, [
            ['CUP PET 12/14 OZ DATAR', 2900, 900, 500, 1450000, 0, 2000, 890],
            ['SIPPY LID 92.5', 300, 300, 180, 54000, 0, 0, 0],
        ]);
        try {
            $this->artisan('erp:odoo', ['files' => [$path], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }
        User::factory()->create(['role' => 'owner']);
        app(Documents::class)->create('fiscal_periods', ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
        $this->artisan('erp:sync-products')->expectsOutputToContain('Stok impor diaktifkan: 2')->assertSuccessful();
        $this->assertDatabaseHas('products', ['name' => 'Cup PET Datar 12/14 oz', 'size' => '12/14 oz', 'sale_price' => 890]);
        $lid = DB::table('products')->where('name', 'SIPPY LID 92.5')->value('id');
        $this->assertNotNull($lid);

        // The adjusted sheet names the lid itself and raises a price; active stock is not touched by the re-upload.
        $adjusted = $this->workbook(array_merge($columns, ['Nama Produk', 'Jenis Cup', 'Ukuran']), [
            ['CUP PET 12/14 OZ DATAR', 2900, 900, 500, 1450000, 0, 2000, 950, '', '', ''],
            ['SIPPY LID 92.5', 999, 999, 180, 54000, 0, 0, 0, 'Lid', 'Sippy', '92.5 mm'],
        ]);
        try {
            $this->artisan('erp:odoo', ['files' => [$adjusted], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($adjusted);
        }
        $this->artisan('erp:sync-products')->assertSuccessful();
        $this->assertDatabaseHas('products', ['id' => $lid, 'name' => 'Lid Sippy 92.5 mm', 'cup_type' => 'Sippy', 'size' => '92.5 mm', 'sale_price' => 0]);
        $this->assertDatabaseHas('products', ['name' => 'Cup PET Datar 12/14 oz', 'sale_price' => 950]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $lid, 'on_hand' => 300]);

        // A price typed on the product page wins over later sheets.
        $cup = DB::table('products')->where('name', 'Cup PET Datar 12/14 oz')->value('id');
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0])
            ->put(route('master.update', ['products', $cup]), ['name' => 'Cup', 'cup_type' => 'PET Datar', 'size' => '12/14 oz', 'sale_price' => 1000])
            ->assertSessionHasNoErrors();
        $this->artisan('erp:sync-products')->assertSuccessful();
        $this->assertDatabaseHas('products', ['id' => $cup, 'sale_price' => 1000]);

        // A name typed on the product page is not changed back by the sheet either.
        $this->actingAs($owner)->withSession(['erp_session_version' => 0])
            ->put(route('master.update', ['products', $lid]), ['name' => 'Tutup', 'cup_type' => 'Sippy Bulat', 'size' => '92.5 mm', 'sale_price' => 0])
            ->assertSessionHasNoErrors();
        $this->artisan('erp:sync-products')->assertSuccessful();
        $this->assertDatabaseHas('products', ['id' => $lid, 'name' => 'Tutup Sippy Bulat 92.5 mm', 'cup_type' => 'Sippy Bulat']);
    }

    public function test_imported_stock_that_cannot_be_used_is_corrected_from_the_product_page(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 12)->setTime(10, 0));
        $columns = ['Nama Tampilan', 'Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar', 'Harga Jual'];
        $path = $this->workbook($columns, [['CUP PP 14 OZ DATAR', 100, 150, 500, 50000, 0, 0, 590]]);
        try {
            $this->artisan('erp:odoo', ['files' => [$path], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }
        $owner = User::factory()->create(['role' => 'owner']);
        app(Documents::class)->create('fiscal_periods', ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
        $this->artisan('erp:sync-products')->expectsOutputToContain('Stok impor diaktifkan: 0')->assertSuccessful();
        $id = DB::table('products')->where('name', 'Cup PP Datar 14 oz')->value('id');

        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $this->get(route('master.edit', ['products', $id]))->assertOk()
            ->assertSee('Stok dari data impor belum bisa dipakai')->assertSee('stock_import=1', false);
        $this->get(route('master.edit', ['products', $id, 'stock_import' => 1]))->assertOk()->assertSee('name="stock[free]"', false);
        $this->put(route('master.update', ['products', $id]), ['stock_import' => 1, 'name' => 'nama lama', 'stock' => ['free' => 100]])
            ->assertRedirect(route('master.edit', ['products', $id]))->assertSessionHas('status', 'Data stok impor disimpan dan stoknya sekarang bisa dipakai.');
        $this->assertDatabaseHas('products', ['id' => $id, 'name' => 'Cup PP Datar 14 oz', 'sale_price' => 590]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $id, 'on_hand' => 100]);
        $this->get(route('master.edit', ['products', $id]))->assertOk()->assertDontSee('Stok dari data impor belum bisa dipakai');
    }

    public function test_a_legacy_variant_left_incomplete_is_completed_by_the_product_sync(): void
    {
        $path = $this->workbook(
            ['Nama Tampilan', 'Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar'],
            [['CUP FILTER TEST', 25, 25, 10, 250, 0, 0]],
        );
        try {
            $this->artisan('erp:odoo', ['files' => [$path], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }
        $variant = DB::table('odoo_history_records')->where('reference', 'CUP FILTER TEST')->first();
        DB::table('odoo_history_records')->where('id', $variant->id)->update(['product_id' => null]);
        DB::table('products')->where('id', $variant->product_id)->delete();
        User::factory()->create(['role' => 'owner']);

        $this->artisan('erp:sync-products')->expectsOutputToContain('Produk dari data impor dibuat: 1')->assertSuccessful();
        $this->assertNotNull(DB::table('odoo_history_records')->where('id', $variant->id)->value('product_id'));
        $this->assertDatabaseHas('products', ['name' => 'CUP FILTER TEST', 'type' => 'raw']);
    }

    private function upload(string $path): UploadedFile
    {
        return new UploadedFile($path, 'order-penjualan.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function workbook(array $columns, array $rows, bool $use1904 = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'erp-odoo-test-');
        $sheet = new XMLWriter;
        $sheet->openMemory();
        $sheet->startElementNS(null, 'worksheet', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $sheet->startElement('sheetData');
        foreach ([$columns, ...$rows] as $index => $row) {
            $sheet->startElement('row');
            $sheet->writeAttribute('r', (string) ($index + 1));
            foreach ($row as $column => $value) {
                $sheet->startElement('c');
                $sheet->writeAttribute('r', chr(65 + $column).($index + 1));
                if (is_int($value) || is_float($value)) {
                    $sheet->writeElement('v', (string) $value);
                } else {
                    $sheet->writeAttribute('t', 'inlineStr');
                    $sheet->startElement('is');
                    $sheet->writeElement('t', $value);
                    $sheet->endElement();
                }
                $sheet->endElement();
            }
            $sheet->endElement();
        }
        $sheet->endElement();
        $sheet->endElement();

        $workbook = new ZipArchive;
        $workbook->open($path, ZipArchive::OVERWRITE);
        $workbook->addFromString('xl/worksheets/sheet1.xml', $sheet->outputMemory());
        $workbook->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><workbookPr date1904="'.($use1904 ? '1' : '0').'"/></workbook>');
        $workbook->close();

        return $path;
    }
}
