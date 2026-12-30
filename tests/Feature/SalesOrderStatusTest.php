<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesOrderStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $customer;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(10, 0));
        $this->owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($this->owner)->withSession(['erp_session_version' => $this->owner->session_version]);
        $documents = app(Documents::class);
        $this->customer = $documents->create('customers', ['name' => 'Customer status', 'address' => 'Alamat uji']);
        $this->product = $documents->create('products', ['name' => 'Cup sablon 16oz', 'sku' => 'CUP-STATUS-16', 'type' => 'raw', 'sale_price' => 1000]);
    }

    public function test_urgent_flag_is_saved_shown_first_and_can_be_cleared(): void
    {
        $normal = $this->order();
        $urgent = $this->order(['urgent' => 1]);
        $this->assertDatabaseHas('sales_orders', ['id' => $urgent, 'urgent' => 1]);
        $this->assertDatabaseHas('sales_orders', ['id' => $normal, 'urgent' => 0]);

        $urgentNumber = DB::table('sales_orders')->where('id', $urgent)->value('number');
        $normalNumber = DB::table('sales_orders')->where('id', $normal)->value('number');
        $this->get(route('sales-orders.index'))->assertOk()->assertSeeInOrder([$urgentNumber, 'Urgent', $normalNumber]);

        $order = DB::table('sales_orders')->find($urgent);
        $this->put(route('sales-orders.update', $urgent), [
            'version' => $order->version, 'customer_id' => $this->customer, 'order_date' => $order->order_date,
            'items' => [['product_id' => $this->product, 'units' => 10]],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_orders', ['id' => $urgent, 'urgent' => 0]);
    }

    public function test_order_list_shows_only_stage_and_month_filters_and_five_columns(): void
    {
        $this->order();

        $this->get(route('sales-orders.index'))->assertOk()
            ->assertSee('name="stage"', false)->assertSee('name="bulan"', false)->assertDontSee('name="from"', false)
            ->assertDontSee('name="customer"', false)->assertDontSee('name="pic"', false)->assertDontSee('name="payment"', false)
            ->assertSeeInOrder(['Nomor', 'Pelanggan', 'Tanggal', 'Tahap', 'Nilai'])
            ->assertDontSee('<th scope="col">Invoice</th>', false)->assertSee('Order dibuat');
    }

    public function test_new_customer_from_order_form_returns_to_the_order_with_customer_selected(): void
    {
        $this->get(route('sales-orders.create'))->assertOk()
            ->assertSee('data-draft-key="order-baru"', false)
            ->assertSee(route('master.create', ['module' => 'customers', 'kembali' => 'order']), false);
        $this->get(route('master.create', ['module' => 'customers', 'kembali' => 'order']))->assertOk()
            ->assertSee('data-draft-key="customers-baru"', false)->assertSee('name="kembali" value="order"', false);

        $this->post(route('master.store', 'customers'), ['name' => 'Pelanggan dari order', 'address' => 'Jl. Uji', 'active' => 1, 'kembali' => 'order'])
            ->assertRedirect(route('sales-orders.create', ['customer_id' => $customer = DB::table('customers')->where('name', 'Pelanggan dari order')->value('id')]));
        $this->get(route('sales-orders.create', ['customer_id' => $customer]))->assertOk()
            ->assertSee('<option value="'.$customer.'" selected>', false)
            ->assertSee('data-draft-prefill', false);
    }

    public function test_edit_form_does_not_use_local_draft(): void
    {
        $id = $this->order();

        $this->get(route('sales-orders.edit', $id))->assertOk()->assertDontSee('data-draft-key', false);
    }

    public function test_order_documents_open_inside_the_order_and_return_to_it(): void
    {
        $id = $this->order();
        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        // A locked month keeps the new invoice a draft instead of posting it straight away.
        DB::table('fiscal_periods')->insert(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'locked' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('invoices.store', $id), ['description' => 'Cup', 'issue_date' => '2026-12-11',
            'due_date' => '2026-12-21', 'total' => 10000, 'return_to' => 'order'])->assertSessionHasNoErrors();
        $invoice = DB::table('invoices')->value('id');
        $number = DB::table('sales_orders')->where('id', $id)->value('number');

        $this->get(route('sales-orders.show', $id))->assertOk()
            ->assertSee('data-open-dialog="order-invoice"', false)->assertSee(route('sales-orders.linked', [$id, 'invoice', $invoice]), false);
        $this->get(route('sales-orders.linked', [$id, 'invoice', $invoice]))->assertOk()
            ->assertSee('Order '.$number)->assertSee('name="return_to" value="order"', false);
        $this->get(route('sales-orders.linked', [$id + 1, 'invoice', $invoice]))->assertNotFound();

        $this->delete(route('invoices.destroy', $invoice), ['return_to' => 'order', 'order_id' => $id])
            ->assertRedirect(route('sales-orders.show', $id).'#order-invoice');
        $this->assertDatabaseMissing('invoices', ['id' => $invoice]);
    }

    public function test_posting_an_invoice_and_taking_its_payment_never_leave_the_order(): void
    {
        DB::table('fiscal_periods')->insert(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'locked' => false, 'created_at' => now(), 'updated_at' => now()]);
        $id = $this->order();
        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        $invoice = $this->invoice($id, 'draft', 0);
        $order = route('sales-orders.show', $id);

        $this->get(route('sales-orders.linked', [$id, 'invoice', $invoice]))->assertOk()->assertSee('name="order_id" value="'.$id.'"', false);
        $this->post(route('invoices.post', $invoice), ['return_to' => 'order', 'order_id' => $id])
            ->assertRedirect($order.'#order-invoice')->assertSessionHas('status', 'Invoice diposting.');

        $pay = route('sales-orders.show', [$id, 'bayar' => $invoice]).'#order-payment';
        $this->get(route('sales-orders.linked', [$id, 'invoice', $invoice]))->assertOk()->assertSee($pay, false)->assertDontSee('#catat-pembayaran');
        $this->get(route('sales-orders.show', $id))->assertOk()->assertSee('data-open-dialog="order-payment"', false);
        $this->get(route('sales-orders.show', [$id, 'bayar' => $invoice]))->assertOk()
            ->assertSee('id="order-payment" aria-labelledby="order-payment-title"  data-autoopen', false)
            ->assertSee('<option value="'.$invoice.'" data-outstanding="10000" selected>', false);

        $cash = DB::table('accounts')->where('is_cash', true)->value('id') ?? DB::table('accounts')->insertGetId(['code' => 'kas', 'name' => 'Kas', 'type' => 'asset', 'is_cash' => true, 'active' => true]);
        $payment = DB::table('payments')->insertGetId(['number' => 'PAY-T', 'request_key' => (string) Str::uuid(), 'customer_id' => $this->customer,
            'account_id' => $cash, 'actor_id' => $this->owner->id, 'actual_paid_on' => '2026-12-17', 'method' => 'transfer', 'status' => 'draft',
            'amount' => 10000, 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('payments.action', [$payment, 'verify']), ['return_to' => 'order', 'order_id' => $id])
            ->assertRedirect($order.'#order-payment');
        $this->assertDatabaseHas('payments', ['id' => $payment, 'status' => 'verified']);
    }

    public function test_each_work_order_keeps_its_own_stage_and_a_tap_can_be_undone(): void
    {
        $id = $this->order();
        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        $worker = User::factory()->create(['role' => 'production']);
        $item = DB::table('sales_order_items')->where('sales_order_id', $id)->value('id');
        foreach ([4, 6] as $target) {
            $this->post(route('work-orders.store', $id), ['sales_order_item_id' => $item, 'target_quantity' => $target, 'assigned_to' => $worker->id])
                ->assertSessionHasNoErrors();
        }
        [$work, $second] = DB::table('work_orders')->orderBy('id')->pluck('id')->all();
        $linked = route('sales-orders.linked', [$id, 'work-order', $work]);

        $this->get($linked)->assertOk()->assertSeeInOrder(['Tahapan', 'Dikerjakan', 'Selesai'])
            ->assertSee(route('work-orders.stage', $work), false);
        $this->post(route('work-orders.stage', $work), ['stage' => 'produksi', 'return_to' => 'order', 'order_id' => $id])
            ->assertRedirect($linked)->assertSessionHas('status', 'Work order ditandai Dikerjakan.');
        $this->assertDatabaseHas('work_orders', ['id' => $work, 'stage' => 'produksi']);
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'manual_stage' => 'produksi']);

        $this->actingAs($worker)->withSession(['erp_session_version' => $worker->session_version]);
        $this->get(route('work-orders.show', $work))->assertOk()->assertSee('aria-pressed="true"', false);
        $this->post(route('work-orders.stage', $work), ['stage' => 'pengantaran'])->assertRedirect(route('work-orders.show', $work));
        $this->assertDatabaseHas('work_orders', ['id' => $work, 'stage' => 'pengantaran']);
        // One of two work orders delivered: the order is still in production.
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'manual_stage' => 'produksi']);
        $this->get(route('work-orders.show', $work))->assertOk()->assertSee('Selesai</span>', false)
            ->assertDontSee('Selesai</span></button>', false);

        $this->post(route('work-orders.stage', $second), ['stage' => 'pengantaran'])->assertRedirect();
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'manual_stage' => 'pengantaran']);

        // Tapping a checked step again undoes it, for that work order only.
        $this->post(route('work-orders.stage', $work), ['stage' => 'pengantaran'])->assertSessionHas('status', 'Tanda Selesai dibatalkan.');
        $this->assertDatabaseHas('work_orders', ['id' => $work, 'stage' => 'produksi']);
        $this->assertDatabaseHas('work_orders', ['id' => $second, 'stage' => 'pengantaran']);
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'manual_stage' => 'produksi']);
        $this->post(route('work-orders.stage', $work), ['stage' => 'produksi'])->assertSessionHas('status', 'Tanda Dikerjakan dibatalkan.');
        $this->assertDatabaseHas('work_orders', ['id' => $work, 'stage' => 'antrean']);

        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $this->get(route('sales-orders.show', $id))->assertOk()->assertSee('Selesai')->assertSee('Antrean');

        $other = User::factory()->create(['role' => 'production']);
        $this->actingAs($other)->withSession(['erp_session_version' => $other->session_version]);
        // Production accounts share one queue, so a colleague can tap the stage too.
        $this->post(route('work-orders.stage', $work), ['stage' => 'produksi'])->assertRedirect();
    }

    public function test_draft_order_works_as_a_quotation_until_it_is_confirmed(): void
    {
        $id = $this->order();
        $page = route('sales-orders.show', $id);
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'valid_until' => '2026-12-24', 'offer_status' => null]);
        $this->get($page)->assertOk()->assertSeeInOrder(['Penawaran', 'berlaku sampai 24/12/2026', 'Unduh PDF', 'Tandai terkirim'])
            ->assertSee(route('sales-orders.pdf', $id), false);

        $pdf = $this->post(route('sales-orders.pdf', $id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->post(route('sales-orders.offer', [$id, 'sent']))->assertRedirect($page);
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'offer_status' => 'sent']);
        $this->get(route('sales-orders.index'))->assertOk()->assertSee('Terkirim');

        $this->post(route('sales-orders.offer', [$id, 'rejected']))->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Buka lagi penawaran')->assertDontSee('Konfirmasi order</button>', false);
        $this->post(route('sales-orders.confirm', $id))->assertStatus(409);

        $this->post(route('sales-orders.offer', [$id, 'reopen']))->assertRedirect($page);
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'offer_status' => 'sent']);

        $version = DB::table('sales_orders')->where('id', $id)->value('version');
        $this->put(route('sales-orders.details.update', $id), ['version' => $version, 'valid_until' => '2026-12-15'])->assertSessionHasNoErrors();
        $this->get($page)->assertOk()->assertSee('Kedaluwarsa')->assertSee('Masa berlaku sudah lewat');

        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'status' => 'confirmed', 'offer_status' => 'accepted']);
        $this->get($page)->assertOk()->assertDontSee('Unduh PDF');
        $this->post(route('sales-orders.offer', [$id, 'sent']))->assertStatus(409);
    }

    public function test_order_margin_counts_goods_cost_and_direct_costs_for_cost_viewers_only(): void
    {
        $id = $this->order();
        $page = route('sales-orders.show', $id);
        $this->get($page)->assertOk()->assertSeeInOrder(['Margin', 'Nilai jual', 'Rp10.000'])
            ->assertSee('Modal belum ada untuk Cup sablon 16oz');

        $vendor = app(Documents::class)->create('vendors', ['name' => 'Vendor cup']);
        DB::table('fiscal_periods')->insert(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'locked' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('purchase-orders.store'), [
            'vendor_id' => $vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-16',
            'items' => [['product_id' => $this->product, 'unit' => 'pcs', 'units' => 100, 'unit_price' => 400]],
        ])->assertSessionHasNoErrors();
        $this->get($page)->assertOk()->assertSeeInOrder(['Modal barang', 'Rp4.000', 'Perkiraan dari harga stok', 'Margin', 'Rp6.000', '60,0%'])
            ->assertDontSee('Modal belum ada');

        $this->post(route('sales-orders.costs.store', $id), ['description' => 'Sablon', 'amount' => 1500])
            ->assertRedirect($page.'#order-margin');
        $this->get($page)->assertOk()->assertSeeInOrder(['Biaya langsung', 'Rp1.500', 'Margin', 'Rp4.500', '45,0%'])->assertSee('Sablon');
        $cost = DB::table('order_costs')->value('id');
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.cost_add', 'entity_id' => $id]);

        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        $this->get(route('finance.dashboard', ['bulan' => '2026-12']))->assertOk()
            ->assertSeeInOrder(['Margin order bulan ini', 'Rp4.500', '(45,0%)', 'dari 1 order dikonfirmasi']);

        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->withSession(['erp_session_version' => $sales->session_version]);
        $this->get($page)->assertOk()->assertDontSee('Modal barang');
        $this->post(route('sales-orders.costs.store', $id), ['description' => 'Ongkir', 'amount' => 100])->assertForbidden();
        $this->delete(route('sales-orders.costs.destroy', [$id, $cost]))->assertForbidden();

        $this->actingAs($this->owner)->withSession(['erp_session_version' => $this->owner->session_version]);
        $this->delete(route('sales-orders.costs.destroy', [$id, $cost]))->assertRedirect($page.'#order-margin');
        $this->assertDatabaseCount('order_costs', 0);
    }

    public function test_dashboard_groups_money_floor_and_performance_figures_by_access(): void
    {
        $late = $this->order(['requested_on' => '2026-12-15']);
        $sent = $this->order(['requested_on' => '2026-12-20']);
        $this->post(route('sales-orders.confirm', $late))->assertRedirect();
        $this->post(route('sales-orders.confirm', $sent))->assertRedirect();
        DB::table('sales_orders')->where('id', $sent)->update(['status' => 'pengantaran']);
        $this->delivery($sent, 'dispatched', '2026-12-16');
        DB::table('invoices')->where('id', $this->invoice($late, 'posted', 0))->update(['due_date' => '2026-12-10']);
        DB::table('products')->where('id', $this->product)->update(['minimum_stock' => 50]);

        $this->get(route('dashboard'))->assertOk()
            ->assertSeeInOrder(['Uang Desember 2026', 'Omzet', 'Rp20 rb', '2 order dikonfirmasi', 'Laba bersih', 'Saldo kas & bank',
                'Piutang jatuh tempo', 'Rp10 rb', '1 invoice lewat jatuh tempo', 'Utang vendor'])
            ->assertSeeInOrder(['Operasional saat ini', 'Order aktif', '2', 'Pengantaran', '1', 'Terlambat', '1', 'Lewat tanggal janji', 'Stok minimum', '1'])
            ->assertSeeInOrder(['Kinerja Desember 2026', 'Tepat waktu', '100,0%', '1 dari 1 pengiriman', 'Repeat order', '1', 'dari 2 order', 'Margin order'])
            ->assertSeeInOrder(['Customer teratas', 'Customer status', '2 order', 'Produk terlaris', 'Cup sablon 16oz'])
            ->assertSee(route('master.index', ['module' => 'products', 'stok' => 'minimum']), false);
        $this->get(route('master.index', ['module' => 'products', 'stok' => 'minimum']))->assertOk()
            ->assertSee('Cup sablon 16oz')->assertSee('Di bawah minimum');
        $this->get(route('dashboard', ['bulan' => '2026-11']))->assertOk()->assertSee('Uang November 2026')->assertSee('0 order dikonfirmasi');

        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->withSession(['erp_session_version' => $sales->session_version]);
        $this->get(route('dashboard'))->assertOk()->assertSee('Omzet')->assertSee('Terlambat')
            ->assertDontSee('Laba bersih')->assertDontSee('Saldo kas')->assertDontSee('Piutang jatuh tempo')->assertDontSee('Margin order');
    }

    public function test_product_fields_are_searchable_pickers(): void
    {
        $id = $this->order();
        $this->get(route('sales-orders.show', $id))->assertOk()->assertSee('data-item-product', false);
        $this->assertStringContainsString('select[data-item-product], select[data-line-product]:not(:disabled)', file_get_contents(public_path('erp.js')));
    }

    public function test_order_detail_is_compact(): void
    {
        $id = $this->order();
        $this->post(route('sales-orders.confirm', $id))->assertRedirect();

        $this->get(route('sales-orders.show', $id))->assertOk()
            ->assertDontSee('Lainnya')->assertDontSee('Buat repeat order')->assertSee('Tolak order')->assertSee('Alasan')
            ->assertSee('id="order-production"', false)->assertSee('id="order-delivery"', false)->assertSee('id="order-invoice"', false)
            ->assertDontSee('Persediaan dan pengiriman')->assertDontSee('Kekurangan bahan')->assertDontSee('Arsipkan')
            ->assertSee('Terkirim')->assertSee('name="items[0][quantity]" min="0"  value="10"', false);
    }

    public function test_order_page_shows_four_stages_and_product_names_without_sku(): void
    {
        $id = $this->order();

        $this->get(route('sales-orders.show', $id))->assertOk()
            ->assertSeeInOrder(['Order dibuat', 'Diproduksi', 'Pengantaran', 'termin 7 hari', 'Selesai'])
            ->assertSee('Cup sablon 16oz')->assertDontSee('CUP-STATUS-16')
            ->assertSee('Belum ada invoice')->assertSee('Belum dibayar');
        $this->get(route('sales-orders.create'))->assertOk()->assertSee('Cup sablon 16oz')->assertDontSee('CUP-STATUS-16')->assertSee('name="urgent"', false);
    }

    public function test_stage_invoice_and_payment_status_follow_the_order_documents(): void
    {
        $id = $this->order();
        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        $this->assertSummary($id, 'dibuat', 'belum_invoice', 'belum_bayar');

        DB::table('sales_orders')->where('id', $id)->update(['status' => 'pengerjaan']);
        $this->assertSummary($id, 'produksi', 'belum_invoice', 'belum_bayar');

        DB::table('sales_orders')->where('id', $id)->update(['status' => 'pengantaran']);
        $this->delivery($id, 'dispatched', '2026-12-12');
        $this->assertSummary($id, 'pengantaran', 'belum_invoice', 'belum_bayar');
        $this->get(route('sales-orders.show', $id))->assertOk()->assertSee('19/12/2026');

        $invoice = $this->invoice($id, 'draft', 0);
        $this->assertSummary($id, 'pengantaran', 'invoice_draft', 'belum_bayar');

        DB::table('invoices')->where('id', $invoice)->update(['status' => 'posted', 'paid_amount' => 4000]);
        DB::table('sales_orders')->where('id', $id)->update(['status' => 'selesai']);
        $this->assertSummary($id, 'pengantaran', 'sudah_invoice', 'bayar_sebagian');

        DB::table('invoices')->where('id', $invoice)->update(['paid_amount' => 10000]);
        $this->assertSummary($id, 'selesai', 'sudah_invoice', 'lunas');
    }

    public function test_overdue_payment_is_flagged_seven_days_after_shipping(): void
    {
        $id = $this->order();
        DB::table('sales_orders')->where('id', $id)->update(['status' => 'selesai']);
        $this->delivery($id, 'delivered', '2026-12-01');

        $this->get(route('sales-orders.show', $id))->assertOk()->assertSee('Tempo 08/12/2026 · lewat tempo');
    }

    public function test_stage_can_move_forward_by_hand_but_not_behind_the_documents(): void
    {
        $id = $this->order();

        $this->post(route('sales-orders.stage', $id), ['stage' => 'produksi'])->assertRedirect(route('sales-orders.show', $id));
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'status' => 'confirmed', 'manual_stage' => 'produksi']);
        $this->assertSummary($id, 'produksi', 'belum_invoice', 'belum_bayar');

        $this->post(route('sales-orders.stage', $id), ['stage' => 'selesai'])->assertRedirect();
        $this->assertSummary($id, 'selesai', 'belum_invoice', 'belum_bayar');
        $this->get(route('sales-orders.show', $id))->assertOk()->assertSee('Order ditandai selesai, tetapi pembayaran belum lunas.');

        $this->post(route('sales-orders.stage', $id), ['stage' => 'dibuat'])->assertRedirect();
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'manual_stage' => null]);

        DB::table('sales_orders')->where('id', $id)->update(['status' => 'pengantaran']);
        $this->from(route('sales-orders.show', $id))->post(route('sales-orders.stage', $id), ['stage' => 'produksi'])->assertSessionHasErrors('stage');
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.stage', 'entity_id' => $id]);
    }

    public function test_sales_role_works_its_orders_like_an_odoo_salesperson(): void
    {
        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->withSession(['erp_session_version' => $sales->session_version]);
        $id = $this->order();
        $status = DB::table('sales_orders')->where('id', $id)->value('status');

        $page = $this->get(route('sales-orders.show', $id))->assertOk()
            ->assertSee(route('sales-orders.stage', $id), false)->assertSee('Tolak order');
        $status === 'draft' ? $page->assertSee('Hapus order') : $page->assertDontSee('Hapus order');
        $this->post(route('sales-orders.stage', $id), ['stage' => 'produksi'])->assertRedirect(route('sales-orders.show', $id));
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'manual_stage' => 'produksi']);

        // A confirmed order is cancelled first, then it can be deleted, as in Odoo.
        $confirmed = $this->order();
        DB::table('sales_orders')->where('id', $confirmed)->update(['status' => 'confirmed']);
        $this->get(route('sales-orders.show', $confirmed))->assertOk()->assertDontSee('Hapus order');
        $this->from(route('sales-orders.show', $confirmed))->delete(route('sales-orders.destroy', $confirmed))->assertSessionHasErrors('order');
        $this->post(route('sales-orders.bulk'), ['action' => 'delete', 'ids' => [$confirmed]])->assertSessionHasErrors('order');
        $this->assertDatabaseHas('sales_orders', ['id' => $confirmed]);
        $this->post(route('sales-orders.cancel', $confirmed), ['reason' => 'Pelanggan batal'])->assertRedirect();
        $this->assertDatabaseHas('sales_orders', ['id' => $confirmed, 'status' => 'cancelled']);
        $this->from(route('sales-orders.show', $confirmed))->delete(route('sales-orders.destroy', $confirmed))->assertSessionHasErrors('order');
        $this->assertDatabaseHas('sales_orders', ['id' => $confirmed, 'status' => 'cancelled']);

        $this->get(route('sales-orders.index'))->assertOk()->assertSee('value="delete"', false);
        $this->get(route('dashboard'))->assertOk()
            ->assertDontSee(route('work-orders.index'), false)->assertDontSee(route('deliveries.index'), false)->assertDontSee(route('invoices.index'), false);
    }

    public function test_ticked_orders_can_be_repeated_or_deleted_from_the_list(): void
    {
        $first = $this->order();
        $second = $this->order();
        $this->get(route('sales-orders.index'))->assertOk()
            ->assertSee('name="q"', false)->assertSee('data-bulk-select', false)->assertSee('Repeat order');

        $this->post(route('sales-orders.bulk'), ['action' => 'repeat', 'ids' => [$first]])
            ->assertRedirect(route('sales-orders.show', DB::table('sales_orders')->max('id')));
        $this->post(route('sales-orders.bulk'), ['action' => 'repeat', 'ids' => [$first, $second]])->assertRedirect();
        $this->assertDatabaseCount('sales_orders', 5);

        DB::table('invoices')->insert([
            'number' => 'INV-BLOK', 'sales_order_id' => $second, 'customer_id' => $this->customer, 'actor_id' => $this->owner->id,
            'issue_date' => '2026-12-12', 'due_date' => '2026-12-19', 'description' => 'Tagihan', 'status' => 'draft', 'total' => 1, 'paid_amount' => 0,
        ]);
        $this->post(route('sales-orders.bulk'), ['action' => 'delete', 'ids' => [$first, $second]])->assertSessionHasErrors('order');
        $this->assertDatabaseMissing('sales_orders', ['id' => $first]);
        $this->assertDatabaseHas('sales_orders', ['id' => $second]);
    }

    public function test_items_of_an_order_without_documents_are_edited_line_by_line(): void
    {
        $id = $this->order();
        $extra = app(Documents::class)->create('products', ['name' => 'Sedotan', 'sku' => 'SEDOTAN', 'type' => 'raw', 'sale_price' => 100]);
        $this->post(route('sales-orders.items.store', $id), ['version' => 1, 'items' => [['product_id' => $extra, 'units' => 5]]])->assertSessionHasNoErrors();
        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        [$cup, $straw] = DB::table('sales_order_items')->where('sales_order_id', $id)->orderBy('id')->pluck('id')->all();

        $this->get(route('sales-orders.show', $id))->assertOk()
            ->assertSee(route('sales-orders.items.update', [$id, $cup]), false)->assertSee('data-line-toggle', false)
            ->assertSee('data-toggle-panel="order-add-items"', false)->assertDontSee('Ubah order')->assertDontSee('Riwayat order');

        $version = DB::table('sales_orders')->where('id', $id)->value('version');
        $this->put(route('sales-orders.items.update', [$id, $cup]), ['version' => $version, 'product_id' => $this->product, 'unit' => 'pcs', 'units' => 20, 'unit_price' => 1500])
            ->assertRedirect(route('sales-orders.show', $id).'#order-items')->assertSessionHasNoErrors();
        $version = DB::table('sales_orders')->where('id', $id)->value('version');
        $this->delete(route('sales-orders.items.destroy', [$id, DB::table('sales_order_items')->where(['sales_order_id' => $id, 'product_id' => $extra])->value('id')]), ['version' => $version])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $id, 'product_id' => $this->product, 'units' => 20, 'unit_price' => 1500, 'total' => 30000]);
        $this->assertDatabaseMissing('sales_order_items', ['sales_order_id' => $id, 'product_id' => $extra]);
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'total' => 30000, 'status' => 'confirmed']);
        $this->assertSame(20, (int) DB::table('stock_reservations')->sum('needed'));
    }

    public function test_running_order_line_keeps_product_but_changes_quantity_and_price(): void
    {
        $id = $this->order();
        $other = app(Documents::class)->create('products', ['name' => 'Cup polos', 'sku' => 'CUP-POLOS', 'type' => 'raw', 'sale_price' => 800]);
        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        $item = DB::table('sales_order_items')->where('sales_order_id', $id)->value('id');
        $this->post(route('work-orders.store', $id), ['sales_order_item_id' => $item, 'target_quantity' => 10, 'assigned_to' => $this->owner->id])->assertSessionHasNoErrors();
        // Production has begun, so the line's product is locked.
        $this->post(route('work-orders.stage', DB::table('work_orders')->value('id')), ['stage' => 'produksi'])->assertSessionHasNoErrors();
        $version = DB::table('sales_orders')->where('id', $id)->value('version');

        $this->get(route('sales-orders.show', $id))->assertOk()->assertSee('produk terkunci')->assertDontSee('Hapus Cup sablon 16oz');
        $this->from(route('sales-orders.show', $id))->put(route('sales-orders.items.update', [$id, $item]), ['version' => $version, 'product_id' => $other, 'unit' => 'pcs', 'units' => 10, 'unit_price' => 800])
            ->assertSessionHasErrors('items');
        $this->delete(route('sales-orders.items.destroy', [$id, $item]), ['version' => $version])->assertSessionHasErrors('items');
        $this->put(route('sales-orders.items.update', [$id, $item]), ['version' => $version, 'product_id' => $this->product, 'unit' => 'pcs', 'units' => 25, 'unit_price' => 1100])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sales_order_items', ['id' => $item, 'product_id' => $this->product, 'units' => 25, 'quantity' => 25, 'unit_price' => 1100, 'total' => 27500]);
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'total' => 27500, 'version' => $version + 1]);
        $this->assertDatabaseHas('stock_reservations', ['sales_order_item_id' => $item, 'needed' => 25]);
    }

    public function test_order_details_are_edited_on_the_order_page(): void
    {
        $id = $this->order();
        $order = DB::table('sales_orders')->find($id);
        $this->get(route('sales-orders.show', $id))->assertOk()->assertSee(route('sales-orders.details.update', $id), false)->assertSee('name="customer_id"', false);

        $this->put(route('sales-orders.details.update', $id), ['version' => $order->version, 'customer_id' => $this->customer, 'order_date' => '2026-12-11',
            'requested_on' => '2026-12-20', 'address' => 'Jl. Baru 1', 'notes' => 'Kirim pagi', 'urgent' => 1])->assertRedirect(route('sales-orders.show', $id));
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'order_date' => '2026-12-11', 'requested_on' => '2026-12-20', 'address' => 'Jl. Baru 1', 'notes' => 'Kirim pagi', 'urgent' => 1, 'version' => $order->version + 1]);

        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        $this->invoice($id, 'draft', 0);
        $order = DB::table('sales_orders')->find($id);
        $this->get(route('sales-orders.show', $id))->assertOk()->assertDontSee('name="customer_id"', false)->assertSee('name="address"', false);
        $this->put(route('sales-orders.details.update', $id), ['version' => $order->version, 'order_date' => '2026-01-01', 'address' => 'Jl. Gudang 2'])->assertRedirect();
        $this->assertDatabaseHas('sales_orders', ['id' => $id, 'order_date' => '2026-12-11', 'address' => 'Jl. Gudang 2', 'urgent' => 0]);
    }

    public function test_documents_created_from_the_order_page_return_to_the_order(): void
    {
        $id = $this->order();
        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        $item = DB::table('sales_order_items')->where('sales_order_id', $id)->value('id');
        $page = route('sales-orders.show', $id);
        $this->get($page)->assertOk()->assertSee('name="return_to" value="order"', false);

        $this->post(route('work-orders.store', $id), ['return_to' => 'order', 'sales_order_item_id' => $item, 'target_quantity' => 10, 'assigned_to' => $this->owner->id])
            ->assertRedirect($page.'#order-production')->assertSessionHasNoErrors();
        $this->post(route('invoices.store', $id), ['return_to' => 'order', 'issue_date' => Documents::today(), 'due_date' => Documents::today(), 'copy_order_items' => 1])
            ->assertRedirect($page.'#order-invoice')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('work_orders', 1);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_delivery_note_opens_and_is_removed_inside_the_order_page(): void
    {
        $id = $this->order();
        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        $item = DB::table('sales_order_items')->where('sales_order_id', $id)->value('id');
        $page = route('sales-orders.show', $id);
        $this->post(route('deliveries.store', $id), [
            'return_to' => 'order', 'request_key' => (string) Str::uuid(), 'dispatch_on' => Documents::today(),
            'courier' => 'Kurir uji', 'delivery_cost' => 0, 'items' => [['sales_order_item_id' => $item, 'quantity' => 5]],
        ])->assertRedirect($page.'#order-delivery')->assertSessionHasNoErrors();
        $delivery = DB::table('deliveries')->first();
        $nested = route('sales-orders.delivery', [$id, $delivery->id]);

        $this->get($page)->assertOk()->assertSee($nested, false);
        $this->get($nested)->assertOk()->assertSee($delivery->number)->assertSee('Order '.DB::table('sales_orders')->where('id', $id)->value('number'))
            ->assertSee('name="order_id" value="'.$id.'"', false);
        $this->get(route('sales-orders.delivery', [$id + 99, $delivery->id]))->assertNotFound();

        $this->delete(route('deliveries.destroy', $delivery->id), ['return_to' => 'order', 'order_id' => $id])->assertRedirect($page.'#order-delivery');
        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_customer_payment_proof_is_received_on_the_order_page_during_delivery(): void
    {
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $bank = $documents->create('accounts', ['code' => 'bank-order-test', 'name' => 'Bank order uji', 'type' => 'asset', 'is_cash' => true]);
        $id = $this->order();
        $page = route('sales-orders.show', $id);
        $this->post(route('sales-orders.confirm', $id))->assertRedirect();
        $this->get($page)->assertOk()->assertDontSee('id="order-payment"', false);

        $this->post(route('sales-orders.stage', $id), ['stage' => 'pengantaran'])->assertRedirect();
        $this->get($page)->assertOk()->assertSee('id="order-payment"', false)->assertSee('posting invoice dulu', false);
        $this->post(route('invoices.store', $id), ['issue_date' => '2026-12-17', 'due_date' => '2026-12-24', 'copy_order_items' => 1])->assertSessionHasNoErrors();
        $invoice = DB::table('invoices')->value('id');
        $this->post(route('invoices.post', $invoice))->assertRedirect();
        $this->get($page)->assertOk()->assertSee('Terima pembayaran')->assertSee(route('sales-orders.payments.store', $id), false);

        $proof = UploadedFile::fake()->create('bukti.pdf', 20, 'application/pdf');
        $this->post(route('sales-orders.payments.store', $id), ['request_key' => (string) Str::uuid()] + [
            'invoice_id' => $invoice, 'account_id' => $bank, 'actual_paid_on' => '2026-12-17', 'method' => 'transfer', 'amount' => 10000,
        ])->assertSessionHasErrors('proof');
        $this->post(route('sales-orders.payments.store', $id), [
            'request_key' => (string) Str::uuid(), 'invoice_id' => $invoice, 'account_id' => $bank, 'actual_paid_on' => '2026-12-17',
            'method' => 'transfer', 'amount' => 10000, 'proof' => $proof,
        ])->assertRedirect($page.'#order-payment')->assertSessionHasNoErrors();
        $payment = DB::table('payments')->first();
        $this->assertNotNull($payment->proof_path);
        $this->assertDatabaseHas('payment_allocations', ['payment_id' => $payment->id, 'invoice_id' => $invoice, 'amount' => 10000]);

        // One step, like registering a payment: it is booked against the invoice at once.
        $this->assertSame('posted', $payment->status);
        $this->get($page)->assertOk()->assertSee($payment->number)->assertSee('Lihat bukti')->assertDontSee('>Verifikasi<', false);
        $this->assertSummary($id, 'pengantaran', 'sudah_invoice', 'lunas');
    }

    private function assertSummary(int $id, string $stage, string $billing, string $payment): void
    {
        $number = DB::table('sales_orders')->where('id', $id)->value('number');
        foreach (['stage' => $stage, 'billing' => $billing, 'payment' => $payment] as $filter => $value) {
            $this->get(route('sales-orders.index', [$filter => $value]))->assertOk()->assertSee($number);
        }
    }

    /** @param array<string, mixed> $extra */
    private function order(array $extra = []): int
    {
        $before = DB::table('sales_orders')->max('id') ?? 0;
        $this->post(route('sales-orders.store'), [
            'customer_id' => $this->customer, 'order_date' => '2026-12-10',
            'items' => [['product_id' => $this->product, 'units' => 10]],
        ] + $extra)->assertSessionHasNoErrors();

        return DB::table('sales_orders')->where('id', '>', $before)->value('id');
    }

    private function delivery(int $orderId, string $status, string $on): void
    {
        DB::table('deliveries')->insert([
            'number' => 'SJ-'.Str::random(6), 'sales_order_id' => $orderId, 'customer_id' => $this->customer,
            'actor_id' => $this->owner->id, 'address' => 'Alamat uji', 'courier' => 'Kurir', 'status' => $status,
            'dispatch_on' => $on, 'delivered_on' => $status === 'delivered' ? $on : null, 'request_key' => (string) Str::uuid(),
        ]);
    }

    private function invoice(int $orderId, string $status, int $paid): int
    {
        return DB::table('invoices')->insertGetId([
            'number' => 'INV-'.Str::random(6), 'sales_order_id' => $orderId, 'customer_id' => $this->customer,
            'actor_id' => $this->owner->id, 'issue_date' => '2026-12-12', 'due_date' => '2026-12-19',
            'description' => 'Tagihan uji', 'status' => $status, 'total' => 10000, 'paid_amount' => $paid,
        ]);
    }
}
