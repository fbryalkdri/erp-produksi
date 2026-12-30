<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReportsPageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Documents $documents;

    private int $customer;

    private int $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 18)->setTime(10, 0));
        $this->owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($this->owner)->withSession(['erp_session_version' => 0]);
        $this->documents = app(Documents::class);
        $this->documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $this->customer = $this->documents->create('customers', ['name' => 'Kopi Senja']);
        $this->vendor = $this->documents->create('vendors', ['name' => 'Pabrik Cup Jaya']);
    }

    public function test_month_picker_tracks_the_running_month_to_today(): void
    {
        $page = $this->get(route('reports.show', ['report' => 'spending', 'bulan' => '2026-12']))->assertOk()
            ->assertSee('<option value="2026-12" selected', false)->assertSee('Periode 1–18 Desember 2026')
            ->assertDontSee('type="date"', false);
        $page->assertSee('name="from" value="2026-12-01"', false)->assertSee('name="to" value="2026-12-18"', false);

        $this->get(route('reports.show', ['report' => 'spending', 'bulan' => '2026-11']))->assertOk()
            ->assertSee('Periode 1–30 November 2026');
    }

    public function test_page_has_four_simple_tabs_and_refreshes_itself(): void
    {
        DB::table('user_permissions')->insert(['user_id' => $this->owner->id, 'permission' => 'finance.view_profit']);
        $page = $this->get(route('reports.show'))->assertOk()
            ->assertSee('data-live-refresh', false)->assertSee('Unduh Excel')
            ->assertSee('Order yang dikonfirmasi pada bulan ini');
        $page->assertSeeInOrder(['Penjualan', 'Piutang', 'Pengeluaran', 'Laba rugi']);
        foreach (['Arus kas eksternal', 'Neraca saldo', 'Buku besar', 'Aging utang vendor', 'Unduh CSV'] as $hidden) {
            $page->assertDontSee($hidden);
        }
    }

    public function test_sales_follow_order_stages_and_leave_cancelled_orders_out_of_totals(): void
    {
        $this->order('SO-A', 'draft', 100000);
        $this->order('SO-B', 'pengerjaan', 250000);
        $this->order('SO-C', 'cancelled', 999000);

        $this->get(route('reports.show', 'orders'))->assertOk()
            ->assertSee('SO-A')->assertSee('Order dibuat')->assertSee('SO-B')->assertSee('Diproduksi')->assertSee('SO-C')->assertSee('Batal')
            ->assertSeeInOrder(['Jumlah order', '2', 'Nilai order', 'Rp350.000', 'Order selesai', '0'])
            ->assertSee('18/12/2026');
    }

    public function test_receivables_are_current_and_drop_an_invoice_the_moment_it_is_paid(): void
    {
        $order = $this->order('SO-D', 'selesai', 300000);
        $invoice = $this->documents->create('invoices', [
            'number' => 'INV-1', 'sales_order_id' => $order, 'customer_id' => $this->customer, 'actor_id' => $this->owner->id,
            'issue_date' => '2026-12-01', 'due_date' => '2026-12-10', 'description' => 'Cup', 'status' => 'posted', 'total' => 300000,
        ]);
        $this->documents->create('invoices', [
            'number' => 'INV-DRAFT', 'sales_order_id' => $order, 'customer_id' => $this->customer, 'actor_id' => $this->owner->id,
            'issue_date' => '2026-12-01', 'due_date' => '2026-12-10', 'description' => 'Cup', 'status' => 'draft', 'total' => 50000,
        ]);

        $this->get(route('reports.show', 'ar'))->assertOk()->assertSee('INV-1')->assertDontSee('INV-DRAFT')
            ->assertSeeInOrder(['Invoice belum lunas', '1', 'Total piutang', 'Rp300.000', 'Lewat jatuh tempo', 'Rp300.000'])
            ->assertDontSee('Dari tanggal');

        DB::table('invoices')->where('id', $invoice)->update(['paid_amount' => 100000]);
        $this->get(route('reports.show', 'ar'))->assertSee('Rp200.000');

        DB::table('invoices')->where('id', $invoice)->update(['paid_amount' => 300000]);
        $this->get(route('reports.show', 'ar'))->assertDontSee('INV-1')->assertSee('Semua invoice sudah lunas.');
    }

    public function test_spending_counts_each_purchase_once_when_paid_and_old_records_as_paid(): void
    {
        $cup = $this->documents->create('products', ['name' => 'Cup PP 14 oz', 'sku' => 'CUP-14', 'type' => 'raw', 'sale_price' => 500]);
        $this->post(route('purchase-orders.store'), [
            'vendor_id' => $this->vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-17',
            'items' => [['product_id' => $cup, 'unit' => 'pcs', 'units' => 1000, 'unit_price' => 300]],
        ])->assertSessionHasNoErrors();
        $purchase = DB::table('purchase_orders')->value('id');
        $this->get(route('reports.show', 'spending'))->assertOk()->assertSeeInOrder(['Total pengeluaran', 'Rp0', 'Sudah dibayar', 'Rp0']);

        $this->post(route('purchase-orders.complete', $purchase), ['received_on' => '2026-12-17'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('supplier_bills', ['purchase_order_id' => $purchase, 'status' => 'posted']);
        $this->get(route('reports.show', 'spending'))->assertOk()->assertSeeInOrder(['Total pengeluaran', 'Rp0', 'Sudah dibayar', 'Rp0']);
        $cash = DB::table('accounts')->where('is_cash', true)->value('id')
            ?? $this->documents->create('accounts', ['code' => 'bank-test', 'name' => 'Bank uji', 'type' => 'asset', 'is_cash' => true]);
        $purchaseBill = DB::table('supplier_bills')->where('purchase_order_id', $purchase)->value('id');
        $this->post(route('general-bills.pay', $purchaseBill), ['account_id' => $cash, 'actual_paid_on' => '2026-12-18', 'method' => 'transfer', 'return_to' => 'purchase'])
            ->assertRedirect(route('purchase-orders.show', $purchase).'#tagihan')->assertSessionHasNoErrors();
        $electricity = DB::table('accounts')->where('code', 'operating_expense')->value('id');
        $this->post(route('general-bills.store'), [
            'vendor_id' => $this->vendor, 'issue_date' => '2026-12-17',
            'lines' => [['account_id' => $electricity, 'description' => 'Listrik Desember', 'amount' => 450000]],
        ])->assertSessionHasNoErrors();
        $old = ['vendor_id' => $this->vendor, 'actor_id' => $this->owner->id, 'warehouse_id' => DB::table('warehouses')->value('id'),
            'number' => 'P00063', 'order_date' => '2026-12-02', 'status' => 'received', 'total' => 125000];
        if (Schema::hasColumn('purchase_orders', 'is_history')) {
            $old['is_history'] = true;
        }
        $this->documents->create('purchase_orders', $old);

        $page = $this->get(route('reports.show', 'spending'))->assertOk()
            ->assertSee('P00001')->assertSee('P00063')->assertSee('BILL/26-12-02')->assertDontSee('Tidak ada data');
        $page->assertSeeInOrder(['Total pengeluaran', 'Rp875.000', 'Sudah dibayar', 'Rp425.000', 'Belum dibayar', 'Rp450.000']);
        $page->assertSeeInOrder(['P00001', '18/12/2026']);
        $this->get(route('reports.show', ['report' => 'spending', 'bulan' => '2026-11']))->assertOk()->assertDontSee('P00001');
        $this->assertSame(2, DB::table('supplier_bills')->count(), 'The purchase bill exists but is not counted a second time.');

    }

    public function test_books_live_under_their_own_menu_with_one_tab_per_book(): void
    {
        $tabs = ['Jurnal', 'Buku besar', 'Neraca', 'Arus kas', 'Utang vendor', 'Kas &amp; bank', 'Akun'];
        $this->get(route('dashboard'))->assertOk()->assertSee('Pembukuan')->assertSee(route('accounting.journals'), false);
        $this->get(route('accounting.journals'))->assertOk()->assertSeeInOrder(['Pembukuan', ...$tabs], false);
        $this->get(route('reports.show', 'ledger'))->assertOk()->assertSeeInOrder(['Pembukuan', ...$tabs], false)
            ->assertDontSee('aria-label="Pilih laporan"', false)->assertSee('Unduh Excel');
        $this->get(route('reports.show', 'balance'))->assertOk()->assertSeeInOrder(['Neraca', 'Neraca saldo']);
        $this->get(route('reports.show', 'trial'))->assertOk()->assertSee('Total debit selalu sama dengan total kredit');
        $this->get(route('accounting.operations'))->assertOk()->assertSee('cocokkan mutasi bank');
        $this->get(route('accounting.settings'))->assertOk()->assertSee('Daftar akun');
        $this->get(route('reports.show', 'orders'))->assertOk()->assertSee('aria-label="Pilih laporan"', false)
            ->assertDontSee('Buku besar');

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Pembukuan');
        DB::table('user_permissions')->insert(['user_id' => $admin->id, 'permission' => 'finance.post']);
        $this->get(route('accounting.operations'))->assertOk()->assertSee('Pembukuan')->assertSee('Kas &amp; bank', false)->assertDontSee('Buku besar');

        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->get(route('dashboard'))->assertOk()->assertDontSee('Pembukuan');
    }

    public function test_admin_sees_the_month_summary_too(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->get(route('finance.dashboard', ['bulan' => '2026-12']))->assertOk()
            ->assertSeeInOrder(['Pemasukan bersih', 'Pengeluaran', 'HPP / modal', 'Laba bersih operasional']);
        // Laporan shows each tab's own figures only; the month summary lives in Keuangan.
        $this->get(route('reports.show', ['report' => 'spending', 'bulan' => '2026-12']))->assertOk()
            ->assertDontSee('Pemasukan bersih')->assertSeeInOrder(['Total pengeluaran', 'Sudah dibayar', 'Belum dibayar']);

        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->get(route('reports.show', 'orders'))->assertOk()->assertDontSee('Pemasukan bersih');
    }

    public function test_month_summary_shows_income_modal_spending_and_profit(): void
    {
        DB::table('user_permissions')->insert(['user_id' => $this->owner->id, 'permission' => 'finance.view_profit']);
        $cash = DB::table('accounts')->where('is_cash', true)->value('id') ?? DB::table('accounts')->value('id');
        $payment = DB::table('payments')->insertGetId(['number' => 'PAY-1', 'request_key' => 'pay-1', 'customer_id' => $this->customer, 'account_id' => $cash, 'actor_id' => $this->owner->id,
            'actual_paid_on' => '2026-12-05', 'method' => 'transfer', 'status' => 'posted', 'amount' => 1000000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payments')->insert(['number' => 'PAY-NOV', 'request_key' => 'pay-nov', 'customer_id' => $this->customer, 'account_id' => $cash, 'actor_id' => $this->owner->id,
            'actual_paid_on' => '2026-11-30', 'method' => 'transfer', 'status' => 'posted', 'amount' => 777000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customer_refunds')->insert(['number' => 'RF-1', 'payment_id' => $payment, 'account_id' => $cash, 'actor_id' => $this->owner->id,
            'amount' => 100000, 'refund_on' => '2026-12-06', 'reason' => 'Sisa', 'request_key' => 'rf-1', 'created_at' => now(), 'updated_at' => now()]);
        $this->documents->create('purchase_orders', ['vendor_id' => $this->vendor, 'actor_id' => $this->owner->id, 'warehouse_id' => DB::table('warehouses')->value('id'),
            'number' => 'P00070', 'order_date' => '2026-12-03', 'status' => 'received', 'total' => 300000, 'is_history' => true]);
        $electricity = DB::table('accounts')->where('code', 'operating_expense')->value('id');
        $this->post(route('general-bills.store'), [
            'vendor_id' => $this->vendor, 'issue_date' => '2026-12-17',
            'lines' => [['account_id' => $electricity, 'description' => 'Listrik Desember', 'amount' => 450000]],
        ])->assertSessionHasNoErrors();

        $this->get(route('finance.dashboard', ['bulan' => '2026-12']))->assertOk()
            ->assertSeeInOrder(['Pemasukan bersih', 'Rp900.000', 'Desember 2026', 'setelah refund Rp100.000',
                'Pengeluaran', 'Rp450.000', 'HPP / modal', 'Rp300.000', 'Laba bersih operasional', 'Rp150.000', 'Pemasukan − HPP − pengeluaran'])
            ->assertSee('Laba kotor</strong> Rp600.000', false);
    }

    public function test_keuangan_page_lists_the_month_behind_each_figure(): void
    {
        $cash = DB::table('accounts')->where('is_cash', true)->value('id') ?? DB::table('accounts')->value('id');
        $payment = DB::table('payments')->insertGetId(['number' => 'PAY-1', 'request_key' => 'pay-1', 'customer_id' => $this->customer, 'account_id' => $cash,
            'actor_id' => $this->owner->id, 'actual_paid_on' => '2026-12-05', 'method' => 'transfer', 'status' => 'posted', 'amount' => 1000000,
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('customer_refunds')->insert(['number' => 'RF-1', 'payment_id' => $payment, 'account_id' => $cash, 'actor_id' => $this->owner->id,
            'amount' => 100000, 'refund_on' => '2026-12-06', 'reason' => 'Sisa', 'request_key' => 'rf-1', 'created_at' => now(), 'updated_at' => now()]);
        $this->documents->create('purchase_orders', ['vendor_id' => $this->vendor, 'actor_id' => $this->owner->id, 'warehouse_id' => DB::table('warehouses')->value('id'),
            'number' => 'P00070', 'order_date' => '2026-12-03', 'status' => 'received', 'total' => 300000, 'is_history' => true]);

        $this->get('/dashboard/keuangan')->assertRedirect('/keuangan');
        $this->get(route('dashboard'))->assertSee(route('finance.dashboard'), false);
        $this->get(route('finance.dashboard', ['bulan' => '2026-12']))->assertOk()
            ->assertSeeInOrder(['Pemasukan bersih', 'Rp900.000', 'Laba bersih operasional', 'Rp600.000'])
            ->assertSeeInOrder(['Pemasukan', '2', 'Pengeluaran', '0', 'HPP', '1'])
            ->assertSeeInOrder(['06/12/2026', 'RF-1', 'Refund', '−Rp100.000', '05/12/2026', 'PAY-1', 'Rp1.000.000', 'Rp900.000']);
        $this->get(route('finance.dashboard', ['bulan' => '2026-12', 'tab' => 'hpp']))->assertOk()
            ->assertSee('P00070')->assertSee('Pabrik Cup Jaya')->assertSee(route('purchase-orders.show', DB::table('purchase_orders')->value('id')), false);
        $this->get(route('finance.dashboard', ['bulan' => '2026-11', 'tab' => 'expenses']))->assertOk()->assertSee('Belum ada pengeluaran pada bulan ini');
    }

    public function test_admin_sees_business_tabs_without_ledger_rights_and_sales_only_sees_sales(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get(route('reports.show'))->assertOk()
            ->assertSee('Piutang')->assertSee('Pengeluaran')->assertDontSee('Laba rugi');
        $this->get(route('reports.show', 'spending'))->assertOk();
        $this->get(route('reports.show', 'income'))->assertForbidden();

        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->get(route('reports.show'))->assertOk()->assertDontSee('Piutang')->assertDontSee('Pengeluaran');
        $this->get(route('reports.show', 'ar'))->assertForbidden();
        $this->get(route('reports.show', 'spending'))->assertForbidden();
    }

    public function test_excel_download_uses_readable_labels(): void
    {
        $this->order('SO-E', 'pengerjaan', 80000);
        $download = $this->post(route('reports.export', 'orders'), ['format' => 'xlsx'])->assertDownload('orders.xlsx');
        $zip = new \ZipArchive;
        $zip->open($download->baseResponse->getFile()->getPathname());
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml').$zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        $this->assertStringContainsString('Diproduksi', $sheet);
        $this->assertStringNotContainsString('>produksi<', $sheet);
    }

    private function order(string $number, string $status, int $total): int
    {
        return $this->documents->create('sales_orders', [
            'number' => $number, 'customer_id' => $this->customer, 'actor_id' => $this->owner->id, 'pic_id' => $this->owner->id,
            'status' => $status, 'order_date' => '2026-12-18', 'address' => 'Kota Contoh', 'total' => $total,
        ]);
    }
}
