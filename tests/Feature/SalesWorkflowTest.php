<?php

namespace Tests\Feature;

use App\Domain\Erp\Access;
use App\Domain\Erp\Documents;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_order_can_be_confirmed_and_opened_in_production(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer produksi', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Cup produksi', 'sku' => 'CUP-PRODUKSI', 'type' => 'raw', 'sale_price' => 2000]);
        $raw = DB::table('locations')->where('code', 'raw')->value('id');
        DB::table('stock_balances')->insert(['location_id' => $raw, 'product_id' => $product, 'on_hand' => 20, 'value' => 4000]);
        $create = route('sales-orders.create');
        $payload = [
            'customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [['product_id' => $product, 'units' => 3]], 'continue_to_production' => '1',
        ];

        $this->get($create)->assertOk()->assertSee('Simpan dan konfirmasi');
        $this->from($create)->post(route('sales-orders.store'), array_replace($payload, ['items' => []]))
            ->assertRedirect($create)->assertSessionHasErrors('items');
        $this->assertDatabaseEmpty('sales_orders');
        $response = $this->post(route('sales-orders.store'), $payload)->assertSessionHasNoErrors();

        $order = DB::table('sales_orders')->first();
        $production = route('sales-orders.show', $order->id).'#order-production';
        $response->assertRedirect($production);
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'confirmed']);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'reserved' => 3]);
        // Confirming opens production on its own: one work order per line, for the whole quantity.
        $this->assertDatabaseCount('work_orders', 1);
        $item = DB::table('sales_order_items')->where('sales_order_id', $order->id)->value('id');
        $work = DB::table('work_orders')->where('sales_order_item_id', $item)->first();
        $this->assertSame(3, (int) $work->target_quantity);
        $this->assertSame($admin->id, (int) $work->assigned_to);
        $this->get($production)->assertOk()->assertSee($work->number)->assertDontSee(route('work-orders.store', $order->id));
        $this->get(route('work-orders.index', ['order' => $order->id, 'q' => 'Customer produksi']))
            ->assertOk()->assertSee($work->number)->assertSee('Customer produksi');

        $this->actingAs(User::factory()->create(['role' => 'sales']))->withSession(['erp_session_version' => 0]);
        $this->get($production)->assertOk()->assertSee($order->number)->assertDontSee(route('work-orders.store', $order->id));
        // Sales follows the work order and uploads the design; production reads the order without prices.
        $this->get(route('work-orders.show', $work->id))->assertOk()->assertSee('Unggah desain');
        $this->actingAs(User::factory()->create(['role' => 'production']))->withSession(['erp_session_version' => 0]);
        $this->get($production)->assertOk()->assertSee('Cup produksi')->assertDontSee('Rp6.000');
    }

    public function test_editing_a_draft_can_confirm_the_revised_order_and_open_production(): void
    {
        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer revisi draft', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Cup revisi', 'sku' => 'CUP-REVISI', 'type' => 'raw', 'sale_price' => 2000]);
        $payload = ['customer_id' => $customer, 'order_date' => Documents::today(), 'items' => [['product_id' => $product, 'units' => 1]]];
        $this->post(route('sales-orders.store'), $payload)->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'draft']);
        $payload['items'][0]['units'] = 4;

        $this->put(route('sales-orders.update', $order->id), $payload + [
            'version' => $order->version, 'continue_to_production' => '1',
        ])->assertRedirect(route('sales-orders.show', $order->id).'#order-production')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'confirmed', 'total' => 8000]);
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $order->id, 'quantity' => 4]);
    }

    public function test_owner_or_admin_can_append_catalog_items_without_replacing_linked_lines(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer tambah item', 'address' => 'Alamat uji']);
        $oldProduct = $documents->create('products', ['name' => 'Produk awal', 'sku' => 'PRODUK-AWAL', 'type' => 'raw', 'sale_price' => 2000]);
        $lid = $documents->create('products', ['name' => 'Tutup paket', 'sku' => 'LID-PAKET', 'type' => 'raw', 'sale_price' => 200]);
        $cup = $documents->create('products', ['name' => 'Cup paket', 'sku' => 'CUP-PAKET', 'type' => 'raw', 'sale_price' => 1000, 'lid_product_id' => $lid]);
        DB::table('product_unit_conversions')->insert(['product_id' => $cup, 'unit' => 'dus', 'pcs_per_unit' => 3]);
        $raw = DB::table('locations')->where('code', 'raw')->value('id');
        foreach ([$oldProduct, $lid, $cup] as $product) {
            DB::table('stock_balances')->insert(['location_id' => $raw, 'product_id' => $product, 'on_hand' => 20, 'value' => 4000]);
        }
        $today = Documents::today();
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => $today,
            'items' => [['product_id' => $oldProduct, 'units' => 2], ['product_id' => $lid, 'units' => 1]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $linkedItem = DB::table('sales_order_items')->where('product_id', $oldProduct)->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('sales-orders.credit', $order->id), ['reason' => 'Termin lama disetujui'])->assertRedirect();
        $this->post(route('deliveries.store', $order->id), [
            'request_key' => (string) Str::uuid(), 'dispatch_on' => $today, 'courier' => 'Kurir uji', 'delivery_cost' => 0,
            'items' => [['sales_order_item_id' => $linkedItem->id, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $delivery = DB::table('deliveries')->value('id');
        $this->post(route('invoices.store', $order->id), [
            'description' => 'Tagihan awal', 'total' => 4000, 'issue_date' => $today, 'due_date' => $today,
        ])->assertSessionHasNoErrors();
        $invoice = DB::table('invoices')->value('id');
        $page = route('sales-orders.show', $order->id);
        $edit = route('sales-orders.edit', $order->id);
        $endpoint = route('sales-orders.items.store', $order->id);
        $this->get($page)->assertOk()->assertSee('Tambah item')->assertSee($endpoint);
        $this->get($edit)->assertOk()
            ->assertSeeInOrder(['Item dalam order', 'Produk awal', 'Tambah item', 'Cup paket'])->assertDontSee('PRODUK-AWAL · Produk awal')
            ->assertSee($endpoint)->assertSee('name="return_to" value="edit"', false);
        $payload = [
            'version' => $order->version, 'reason' => 'Pelanggan menambah satu dus', 'return_to' => 'edit',
            'items' => [['product_id' => $cup, 'units' => 1, 'unit' => 'dus']],
        ];

        $this->post($endpoint, $payload)->assertRedirect($edit.'#order-items')->assertSessionHasNoErrors();
        $this->get($edit)->assertOk()->assertSeeInOrder(['Item dalam order', 'Produk awal', 'Cup paket', 'Tambah item']);
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $order->id, 'product_id' => $cup, 'quantity' => 3, 'total' => 3000]);
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $order->id, 'product_id' => $lid, 'quantity' => 2, 'included_lid' => true, 'total' => 0]);
        $this->assertDatabaseHas('sales_order_items', ['id' => $linkedItem->id, 'quantity' => 2, 'total' => 4000]);
        $this->assertDatabaseHas('delivery_items', ['delivery_id' => $delivery, 'sales_order_item_id' => $linkedItem->id, 'quantity' => 1]);
        $this->assertDatabaseHas('invoice_items', ['invoice_id' => $invoice, 'description' => 'Tagihan awal', 'total' => 4000]);
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'total' => 7200, 'credit_approved_by' => null, 'version' => $order->version + 1]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $oldProduct, 'reserved' => 2]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $cup, 'reserved' => 3]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $lid, 'reserved' => 3]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.items_added', 'entity_id' => $order->id, 'reason' => 'Pelanggan menambah satu dus']);
        $this->post($endpoint, $payload)->assertConflict();

        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->withSession(['erp_session_version' => 0]);
        $this->get($page)->assertOk()->assertDontSee($endpoint);
        $this->post($endpoint, array_replace($payload, ['version' => $order->version + 1]))->assertForbidden();
        $this->assertDatabaseCount('sales_order_items', 4);
    }

    public function test_order_operations_can_be_revised_with_delivery_documents_without_changing_the_order_items(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $today = Documents::today();
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => substr($today, 0, 4).'-01-01', 'ends_on' => substr($today, 0, 4).'-12-31']);
        $customer = $documents->create('customers', ['name' => 'Customer revisi operasional', 'address' => 'Alamat awal']);
        $product = $documents->create('products', ['name' => 'Cup revisi', 'sku' => 'CUP-REVISI', 'type' => 'raw', 'sale_price' => 1000]);
        $raw = DB::table('locations')->where('code', 'raw')->value('id');
        DB::table('stock_balances')->insert(['location_id' => $raw, 'product_id' => $product, 'on_hand' => 20, 'value' => 10000]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => $today, 'items' => [['product_id' => $product, 'units' => 10]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $item = DB::table('sales_order_items')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('sales-orders.credit', $order->id), ['reason' => 'Termin disetujui'])->assertRedirect();
        $draft = [
            'dispatch_on' => $today, 'courier' => 'Kurir uji', 'delivery_cost' => 0,
            'items' => [['sales_order_item_id' => $item->id, 'quantity' => 2]],
        ];
        $this->post(route('deliveries.store', $order->id), $draft + ['request_key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $delivery = DB::table('deliveries')->first();
        $edit = route('sales-orders.edit', $order->id);
        $update = route('sales-orders.update', $order->id);
        $this->get(route('sales-orders.show', $order->id))->assertOk()->assertSee(route('sales-orders.details.update', $order->id))->assertDontSee('name="customer_id"', false);
        $this->get($edit)->assertOk()->assertSee('name="edit_scope" value="operational"', false)
            ->assertDontSee('name="customer_id"', false)->assertSee(route('sales-orders.items.store', $order->id));
        $operations = [
            'edit_scope' => 'operational', 'version' => $order->version, 'reason' => 'Customer pindah lokasi',
            'address' => 'Alamat baru', 'requested_on' => $today, 'target_on' => $today, 'pic_id' => $sales->id, 'notes' => 'Hubungi sebelum kirim',
        ];

        $this->put($update, $operations)->assertRedirect(route('sales-orders.show', $order->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'address' => 'Alamat baru', 'requested_on' => $today,
            'target_on' => $today, 'pic_id' => $sales->id, 'notes' => 'Hubungi sebelum kirim', 'credit_approved_by' => $owner->id, 'total' => 10000]);
        $this->assertDatabaseHas('deliveries', ['id' => $delivery->id, 'address' => 'Alamat baru']);
        $this->assertDatabaseHas('sales_order_items', ['id' => $item->id, 'quantity' => 10, 'total' => 10000]);
        $this->assertDatabaseHas('stock_reservations', ['sales_order_item_id' => $item->id, 'held' => 10]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'document.revise', 'entity_id' => $order->id, 'reason' => 'Customer pindah lokasi']);
        $this->put($update, $operations)->assertConflict();

        $this->post(route('deliveries.dispatch', $delivery->id), ['lid_from_warehouse' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('sales-orders.show', $order->id))->assertOk()->assertSee(route('sales-orders.details.update', $order->id));
        $this->get($edit)->assertOk()->assertSee('name="edit_scope" value="operational"', false);
        $latest = array_replace($operations, ['version' => $order->version + 1, 'address' => 'Alamat berikutnya']);
        $this->put($update, $latest + ['items' => [['product_id' => $product, 'units' => 1]]])->assertSessionHasErrors('items');
        $this->put($update, $latest + ['continue_to_production' => '1'])
            ->assertRedirect(route('sales-orders.show', $order->id).'#order-production')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'pengantaran', 'address' => 'Alamat berikutnya']);
        $this->assertDatabaseHas('deliveries', ['id' => $delivery->id, 'status' => 'dispatched', 'address' => 'Alamat baru']);

        $this->actingAs($sales)->withSession(['erp_session_version' => 0]);
        $this->get($edit)->assertForbidden();
        $this->put($update, array_replace($latest, ['version' => $order->version + 2]))->assertForbidden();
    }

    public function test_confirmed_order_without_related_documents_can_revise_items_already_in_the_order(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer order lama', 'address' => 'Alamat lama']);
        $product = $documents->create('products', ['name' => 'Produk order lama', 'sku' => 'PRODUK-LAMA', 'type' => 'raw', 'sale_price' => 1500]);
        $addedProduct = $documents->create('products', ['name' => 'Produk tambahan', 'sku' => 'PRODUK-TAMBAHAN', 'type' => 'raw', 'sale_price' => 500]);
        $input = ['customer_id' => $customer, 'order_date' => Documents::today(), 'items' => [['product_id' => $product, 'units' => 3]]];
        $this->post(route('sales-orders.store'), $input)->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        DB::table('customers')->where('id', $customer)->update(['active' => false]);
        DB::table('products')->where('id', $product)->update(['active' => false]);

        $this->get(route('sales-orders.edit', $order->id))->assertOk()->assertSee('Produk order lama')->assertSee('Customer order lama')->assertSee('Tambah item');
        $input['items'][0]['units'] = 4;
        $input['items'][] = ['product_id' => $addedProduct, 'units' => 2];
        $this->put(route('sales-orders.update', $order->id), $input + ['version' => $order->version, 'reason' => 'Koreksi jumlah'])
            ->assertRedirect(route('sales-orders.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $order->id, 'product_id' => $product, 'quantity' => 4]);
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $order->id, 'product_id' => $addedProduct, 'quantity' => 2]);
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'confirmed', 'total' => 7000]);
    }

    public function test_dashboard_chart_uses_first_day_of_selected_month_even_with_later_list_filter(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00:00', 'Asia/Pontianak'));
        $sales = User::factory()->create(['role' => 'sales']);
        $customer = app(Documents::class)->create('customers', ['name' => 'Customer Grafik']);
        foreach ([
            ['2026-11-30', 900], ['2026-12-01', 1600], ['2026-12-12', 3200],
        ] as $index => [$date, $total]) {
            DB::table('sales_orders')->insert([
                'number' => 'SO/CHART/'.($index + 1), 'customer_id' => $customer,
                'actor_id' => $sales->id, 'pic_id' => $sales->id, 'status' => 'confirmed',
                'order_date' => $date, 'address' => 'Alamat grafik', 'total' => $total,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->actingAs($sales)->withSession(['erp_session_version' => 0]);
        $this->get(route('dashboard', ['from' => '2026-12-10', 'to' => '2026-12-14']))
            ->assertOk()->assertSee('Nilai order bulan Desember 2026')
            ->assertViewHas('salesTrend', fn (array $trend): bool => count($trend) === 14
                && $trend[0] === ['date' => '2026-12-01', 'value' => 1600, 'orders' => 1]
                && $trend[11] === ['date' => '2026-12-12', 'value' => 3200, 'orders' => 1]
                && $trend[13] === ['date' => '2026-12-14', 'value' => 0, 'orders' => 0]);
        $this->get(route('dashboard', ['to' => '2026-12-01']))->assertOk()
            ->assertSee('data-trend-chart', false)
            ->assertViewHas('salesTrend', fn (array $trend): bool => $trend === [
                ['date' => '2026-12-01', 'value' => 1600, 'orders' => 1],
            ]);
    }

    public function test_prospect_quotation_order_conversion_is_idempotent_and_preserves_unit_snapshot(): void
    {
        $sales = User::factory()->create();
        $sales->forceFill(['role' => 'sales'])->save();
        $this->actingAs($sales)->withSession(['erp_session_version' => 0]);

        $this->post(route('master.store', 'leads'), [
            'name' => 'Contoh Prospek', 'email' => 'lead@example.test', 'status' => 'won', 'estimated_value' => 2000000,
        ])->assertRedirect();

        $lead = DB::table('leads')->first();
        $documents = app(Documents::class);
        $lid = $documents->create('products', ['name' => 'Lid', 'sku' => 'LID', 'type' => 'raw', 'sale_price' => 100]);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP', 'type' => 'raw', 'sale_price' => 1000, 'lid_product_id' => $lid]);
        DB::table('product_unit_conversions')->insert(['product_id' => $product, 'unit' => 'dus', 'pcs_per_unit' => 1000]);

        $today = Documents::today();
        $this->post(route('quotations.store'), [
            'lead_id' => $lead->id, 'issue_date' => $today, 'valid_until' => $today,
            'items' => [['product_id' => $product, 'unit' => 'dus', 'units' => 2]],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $quote = DB::table('quotations')->first();
        $this->assertMatchesRegularExpression('~^QT/\d{4}/\d{2}/00001$~', $quote->number);
        $this->assertDatabaseHas('quotation_items', ['quotation_id' => $quote->id, 'product_id' => $lid, 'quantity' => 2000, 'total' => 0]);

        $pdf = $this->post(route('quotations.pdf', $quote->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $pdf->getContent());
        $this->assertStringContainsString($quote->number, $pdf->getContent());

        $this->post(route('quotations.action', [$quote->id, 'send']))->assertRedirect();
        $this->post(route('quotations.action', [$quote->id, 'accept']), ['evidence' => 'Terkonfirmasi melalui email'])->assertRedirect();
        DB::table('product_unit_conversions')->where('product_id', $product)->update(['pcs_per_unit' => 500]);

        $first = $this->post(route('quotations.convert', $quote->id), ['address' => 'Alamat uji'])->assertRedirect();
        $order = DB::table('sales_orders')->first();
        $first->assertRedirect(route('sales-orders.show', $order->id));
        $this->post(route('quotations.convert', $quote->id))->assertRedirect(route('sales-orders.show', $order->id));
        $this->assertDatabaseCount('sales_orders', 1);
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $order->id, 'quantity' => 2000, 'pcs_per_unit' => 1000]);
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $order->id, 'product_id' => $lid, 'quantity' => 2000, 'total' => 0]);
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'requested_on' => null, 'total' => 2000000]);
        $this->get(route('sales-orders.show', $order->id))->assertOk()->assertDontSee('Tanggal kirim');
        $this->get(route('sales-orders.edit', $order->id))->assertOk()->assertSee('Ubah '.$order->number);
        $this->put(route('sales-orders.update', $order->id), [
            'version' => 9, 'customer_id' => $order->customer_id, 'order_date' => $order->order_date,
            'items' => [['product_id' => $product, 'unit' => 'dus', 'units' => 2, 'unit_price' => 1000000]],
        ])->assertConflict();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'confirmed']);
        $this->get(route('sales-orders.index'))->assertOk()->assertSee($order->number);

        $this->post(route('sales-orders.duplicate', $order->id))->assertRedirect();
        $repeat = DB::table('sales_orders')->latest('id')->first();
        $this->assertSame('draft', $repeat->status);
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $repeat->id, 'quantity' => 1000, 'pcs_per_unit' => 500]);
        $this->assertSame(1, DB::table('sales_order_items')->where(['sales_order_id' => $repeat->id, 'product_id' => $lid])->count());
        $this->put(route('sales-orders.update', $repeat->id), [
            'version' => $repeat->version, 'customer_id' => $repeat->customer_id, 'order_date' => $repeat->order_date, 'address' => 'Alamat uji',
            'items' => [['product_id' => $product, 'unit' => 'dus', 'units' => 3]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('sales-orders.index'));
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $repeat->id, 'product_id' => $lid, 'quantity' => 1500, 'total' => 0]);
        $this->actingAs(User::factory()->create(['role' => 'owner']))->get(route('settings.audit'))->assertOk()
            ->assertSee('Membuat penawaran '.$quote->number)
            ->assertSee('Mengubah jumlah order '.$repeat->number)
            ->assertSee($sales->name);
    }

    public function test_sales_cannot_read_audit_or_change_product_and_deactivation_revokes_session(): void
    {
        $sales = User::factory()->create();
        $sales->forceFill(['role' => 'sales'])->save();
        $this->post(route('session.store'), ['email' => $sales->email, 'password' => 'password'])->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()
            ->assertDontSee('CRM / prospek')->assertDontSee('Tambah prospek')->assertDontSee('Tindak lanjut prospek');
        $this->get(route('quotations.create'))->assertOk()->assertDontSee('name="lead_id"', false);
        $this->get(route('settings.audit'))->assertForbidden();
        $this->post(route('master.store', 'products'), [])->assertForbidden();
        $this->get(route('quotations.create'))->assertOk();
        $this->get(route('master.create', 'leads'))->assertOk();
        $sales->forceFill(['active' => false, 'session_version' => 1])->save();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->post(route('session.store'), ['email' => $sales->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
    }

    public function test_conversion_does_not_store_overflowed_rupiah(): void
    {
        $actor = User::factory()->create();
        $actor->forceFill(['role' => 'sales'])->save();
        $this->actingAs($actor)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer tes', 'address' => 'Alamat tes']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-BESAR', 'type' => 'raw', 'sale_price' => 1_000_000_000]);
        DB::table('product_unit_conversions')->insert(['product_id' => $product, 'unit' => 'dus', 'pcs_per_unit' => 10000]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [['product_id' => $product, 'unit' => 'dus', 'units' => 1000000]],
        ])->assertSessionHasErrors('items');
        $this->assertDatabaseCount('sales_orders', 0);
    }

    public function test_owner_receives_all_individual_permissions(): void
    {
        foreach (['owner', 'admin', 'sales', 'production'] as $role) {
            $user = User::factory()->create();
            $user->forceFill(['role' => $role])->save();

            foreach (Access::INDIVIDUAL as $permission) {
                $this->assertSame($role === 'owner', $user->can($permission), $role.' '.$permission);
            }
        }
    }

    public function test_new_password_rejects_multibyte_value_above_bcrypt_limit(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);

        $this->post(route('settings.users.store'), [
            'name' => 'Pengguna baru',
            'email' => 'new-user@example.test',
            'role' => 'sales',
            'password' => str_repeat('é', 37),
        ])->assertSessionHasErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'new-user@example.test']);
    }
}
