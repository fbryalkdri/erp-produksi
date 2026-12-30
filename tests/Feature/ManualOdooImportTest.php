<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Domain\Erp\Ledger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class ManualOdooImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_workbooks_import_customers_and_queue_other_records(): void
    {
        $paths = [
            $this->workbook([1 => ['A' => 'Kode Lama', 'B' => 'Nama', 'F' => 'Peran'],
                2 => ['A' => 'C0087', 'B' => 'Kopi Berempat', 'F' => 'pelanggan'],
                3 => ['A' => 'C0088', 'B' => 'Kopi Berempat', 'F' => 'pelanggan']]),
            $this->workbook([1 => ['A' => 'Kode Lama', 'B' => 'Nama', 'F' => 'Peran'],
                2 => ['A' => 'C0001', 'B' => '1/2 Kopitiam', 'F' => 'belum_ada_transaksi']]),
            $this->purchaseWorkbook(),
            $this->workbook([1 => ['A' => 'No Faktur', 'B' => 'Tanggal', 'C' => 'Jatuh Tempo', 'D' => 'Pelanggan', 'E' => 'Total', 'F' => 'Status', 'G' => 'Alasan'],
                2 => ['A' => 'INV/2026/00135', 'B' => '2026-05-20', 'C' => '2026-05-20', 'D' => 'Green Asana', 'E' => '700000', 'F' => 'batal', 'G' => 'Faktur batal']]),
            $this->openingWorkbook(),
        ];
        try {
            $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
            $uploads = array_map(fn (string $path): UploadedFile => $this->upload($path), $paths);
            $this->post(route('odoo-import.store'), ['files' => $uploads])->assertRedirect(route('odoo-import.index'))->assertSessionHasNoErrors();

            $this->assertSame(2, DB::table('customers')->where('name', 'Kopi Berempat')->count());
            $this->assertDatabaseHas('odoo_history_records', ['dataset' => 'contact.contacts', 'reference' => 'C0001', 'customer_id' => null]);
            foreach (['purchase.legacy', 'invoice.excluded', 'opening.proposal'] as $dataset) {
                $this->assertDatabaseHas('import_batches', ['dataset' => $dataset, 'row_count' => 1]);
            }
            $this->assertDatabaseHas('purchase_orders', ['number' => 'P00062', 'status' => 'received', 'total' => 1000]);
            $this->assertDatabaseCount('invoices', 0);
            $this->assertDatabaseCount('journal_entries', 0);
            $this->get(route('odoo-import.index'))->assertOk()->assertSee('1 sudah di Biaya Operasional')->assertSee('Faktur batal')->assertSee('Kas &amp; Bank', false);
            $contactId = DB::table('odoo_history_records')->where('reference', 'C0001')->value('id');
            $this->post(route('odoo-import.contact.classify', $contactId), ['role' => 'customer'])
                ->assertRedirect(route('odoo-import.index'))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('customers', ['name' => '1/2 Kopitiam']);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($paths[1])]])->assertSessionHasNoErrors();
            $this->assertSame(3, DB::table('customers')->count());
        } finally {
            foreach ($paths as $path) {
                unlink($path);
            }
        }
    }

    public function test_old_purchase_orders_land_on_biaya_operasional_as_finished_history(): void
    {
        $path = $this->workbook([1 => ['A' => 'No Order', 'B' => 'Tanggal', 'C' => 'Kode Vendor', 'D' => 'Vendor', 'E' => 'Pembeli', 'F' => 'Total', 'G' => 'Status'],
            2 => ['A' => 'P00062', 'B' => '2026-12-14', 'C' => 'C0144', 'D' => 'Vendor Satu', 'E' => 'Arga', 'F' => '1440000', 'G' => 'Order'],
            3 => ['A' => 'P00061', 'B' => '2026-12-09', 'C' => 'C0138', 'D' => 'Vendor Contoh', 'E' => 'Arga', 'F' => '11900000', 'G' => 'Order'],
            4 => ['A' => 'P00060', 'B' => '2026-12-02', 'C' => 'C0138', 'D' => 'Vendor Contoh', 'E' => 'Budi', 'F' => '15207000', 'G' => 'Order']]);
        try {
            $owner = User::factory()->create(['role' => 'owner', 'name' => 'Arga Pratama']);
            $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
            $ronny = DB::table('vendors')->insertGetId(['name' => 'Vendor Satu', 'created_at' => now(), 'updated_at' => now()]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertSessionHasNoErrors()
                ->assertSessionHas('status', fn (string $status): bool => str_contains($status, '3 PO lama masuk ke Biaya Operasional'));
            $old = DB::table('purchase_orders')->where('number', 'P00062')->first();
            $this->assertSame(['received', 1440000, $ronny, $owner->id, '2026-12-14', 1], [$old->status, $old->total, $old->vendor_id, $old->buyer_id, $old->order_date, (int) $old->is_history]);
            $this->assertDatabaseHas('purchase_orders', ['number' => 'P00060', 'buyer_id' => null, 'buyer_name' => 'Budi']);
            $this->assertDatabaseHas('vendors', ['name' => 'Vendor Contoh']);
            $this->assertDatabaseCount('purchase_order_items', 0);
            $this->assertDatabaseCount('stock_movements', 0);
            $this->assertDatabaseCount('supplier_bills', 0);
            $this->assertDatabaseCount('journal_entries', 0);

            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertSessionHasNoErrors();
            $this->assertDatabaseCount('purchase_orders', 3);
            $this->get(route('purchase-orders.index'))->assertOk()->assertSee('P00062')->assertSee('Rp1.440.000')->assertDontSee('data lama')
                ->assertSee('Arga Pratama')->assertSee('Budi');
            $this->get(route('purchase-orders.show', $old->id))->assertOk()->assertDontSee('Data lama')->assertSee('<option value="'.$owner->id.'" selected', false)
                ->assertDontSee('Repeat order')->assertSee('Simpan perubahan')->assertSee('Total biaya');

            $vendor = DB::table('vendors')->where('name', 'Vendor Contoh')->value('id');
            $product = DB::table('products')->insertGetId(['sku' => 'CUP-PO', 'name' => 'Cup PO', 'type' => 'raw',
                'sale_price' => 0, 'minimum_stock' => 0, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $budi = DB::table('purchase_orders')->where('number', 'P00060')->first();
            $this->get(route('purchase-orders.show', $budi->id))->assertOk()->assertDontSee('name="buyer_id"', false)->assertSee('Total biaya');
            $header = ['vendor_id' => $vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-03', 'buyer_id' => ''];
            $this->put(route('purchase-orders.update', $budi->id), $header + ['total' => 15000000])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDatabaseHas('purchase_orders', ['id' => $budi->id, 'order_date' => '2026-12-03', 'total' => 15000000, 'buyer_name' => 'Budi', 'status' => 'received']);
            $this->put(route('purchase-orders.update', $budi->id), array_merge($header, ['buyer_id' => $owner->id,
                'items' => [['product_id' => $product, 'unit' => 'pcs', 'units' => 1000, 'unit_price' => 300]]]))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('purchase_orders', ['id' => $budi->id, 'total' => 300000, 'buyer_id' => $owner->id, 'buyer_name' => null]);
            $this->assertDatabaseCount('stock_movements', 0);

            $this->post(route('purchase-orders.repeat', $old->id))->assertRedirect(route('purchase-orders.create', ['repeat' => $old->id]));
            $this->get(route('purchase-orders.create', ['repeat' => $old->id]))->assertOk()->assertSee('Repeat dari P00062')
                ->assertSee('<option value="'.$ronny.'" selected', false);
            $this->post(route('purchase-orders.repeat', $budi->id))->assertRedirect();
            $this->assertDatabaseHas('purchase_orders', ['number' => 'P00063', 'status' => 'ordered', 'total' => 300000]);
            $this->post(route('purchase-orders.bulk'), ['action' => 'repeat', 'ids' => [$old->id, $budi->id]])
                ->assertRedirect()->assertSessionHasErrors('repeat');
            $this->assertDatabaseHas('purchase_orders', ['number' => 'P00064']);

            $this->delete(route('purchase-orders.destroy', $old->id))->assertRedirect(route('purchase-orders.index'));
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertSessionHasNoErrors();
            $this->assertDatabaseMissing('purchase_orders', ['number' => 'P00062']);
            DB::table('purchase_orders')->where('number', 'P00061')->update(['buyer_id' => null, 'buyer_name' => null]);
            $this->get(route('purchase-orders.index'))->assertOk()->assertSee('Arga Pratama');
            $this->assertDatabaseHas('purchase_orders', ['number' => 'P00061', 'buyer_id' => $owner->id]);
            $this->post(route('purchase-orders.store'), ['vendor_id' => $vendor, 'warehouse_id' => DB::table('warehouses')->value('id'),
                'order_date' => Documents::today(), 'items' => [['product_id' => $product, 'unit' => 'pcs', 'units' => 2, 'unit_price' => 500]]])
                ->assertSessionHasNoErrors();
            $this->assertDatabaseHas('purchase_orders', ['number' => 'P00065', 'status' => 'ordered']);
        } finally {
            unlink($path);
        }
    }

    public function test_old_vendor_bills_become_editable_bills_on_the_tagihan_page(): void
    {
        $path = $this->workbook([1 => ['A' => 'Nomor', 'B' => 'Rekanan', 'C' => 'Tanggal Faktur/Tagihan', 'D' => 'Batas Waktu',
            'E' => 'Untaxed Amount Signed Currency', 'F' => 'Total dalam Mata Uang yang Ditanda-Tangani', 'G' => 'Jumlah Belum Bayar Ditandatangani', 'H' => 'Status In Payment'],
            2 => ['A' => 'BILL/2026/12/0007', 'B' => 'Shopee', 'C' => '46367', 'D' => '46368', 'E' => '-500000', 'F' => '-500000', 'G' => '0', 'H' => 'In Payment'],
            3 => ['A' => 'BILL/2026/03/0002', 'B' => 'Kak Novi', 'C' => '46082', 'D' => '46190', 'E' => '-300000.4', 'F' => '-300000.6', 'G' => '0', 'H' => 'In Payment']]);
        try {
            $owner = User::factory()->create(['role' => 'owner']);
            $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertSessionHasNoErrors()
                ->assertSessionHas('status', fn (string $status): bool => str_contains($status, '2 tagihan lama masuk ke halaman Tagihan'));
            $bill = DB::table('supplier_bills')->where('number', 'BILL/2026/12/0007')->first();
            $this->assertSame(['posted', 500000, 500000, '2026-12-11', '2026-12-12'], [$bill->status, $bill->total, $bill->paid_amount, $bill->issue_date, $bill->due_date]);
            $this->assertDatabaseHas('supplier_bills', ['number' => 'BILL/2026/03/0002', 'total' => 300001]);
            $this->assertDatabaseHas('vendors', ['name' => 'Shopee']);
            $this->assertDatabaseCount('journal_entries', 0);

            $this->get(route('general-bills.index'))->assertOk()->assertSee('BILL/2026/12/0007')->assertSee('Shopee')->assertDontSee('Data lama');
            $this->get(route('general-bills.index', ['stage' => 'selesai']))->assertSee('BILL/2026/03/0002');
            $this->get(route('general-bills.show', $bill->id))->assertOk()->assertSee('Simpan perubahan')->assertSee('name="total"', false)
                ->assertDontSee('Repeat order')->assertDontSee(route('general-bills.edit', $bill->id))->assertSee('Hapus');
            $this->get(route('general-bills.edit', $bill->id))->assertRedirect(route('general-bills.show', $bill->id));

            $this->post(route('general-bills.repeat', $bill->id))->assertSessionHasErrors('repeat');
            $account = DB::table('accounts')->where('code', 'operating_expense')->value('id');
            $this->put(route('general-bills.update', $bill->id), ['vendor_id' => $bill->vendor_id, 'issue_date' => '2026-12-10', 'total' => 450000])
                ->assertRedirect(route('general-bills.show', $bill->id))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('supplier_bills', ['id' => $bill->id, 'total' => 450000, 'paid_amount' => 450000, 'issue_date' => '2026-12-10']);
            $this->put(route('general-bills.update', $bill->id), ['vendor_id' => $bill->vendor_id, 'issue_date' => '2026-12-10',
                'lines' => [['account_id' => $account, 'description' => 'Plastik kemasan', 'amount' => 520000]]])->assertSessionHasNoErrors();
            $this->assertDatabaseHas('supplier_bills', ['id' => $bill->id, 'total' => 520000, 'paid_amount' => 520000]);
            $this->post(route('general-bills.repeat', $bill->id))->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDatabaseHas('supplier_bills', ['number' => 'BILL/26-12-01', 'total' => 520000]);

            $this->delete(route('general-bills.destroy', $bill->id))->assertRedirect(route('general-bills.index'));
            $this->assertDatabaseMissing('supplier_bills', ['id' => $bill->id]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertSessionHasNoErrors();
            $this->assertDatabaseMissing('supplier_bills', ['number' => 'BILL/2026/12/0007']);
            $this->assertSame(2, DB::table('supplier_bills')->count());
        } finally {
            unlink($path);
        }
    }

    public function test_unpaid_old_customer_invoices_land_on_the_invoice_page_and_take_payments(): void
    {
        $path = $this->workbook([1 => ['A' => 'Nomor', 'B' => 'Rekanan', 'C' => 'Tanggal Faktur/Tagihan', 'D' => 'Batas Waktu',
            'E' => 'Untaxed Amount Signed Currency', 'F' => 'Total dalam Mata Uang yang Ditanda-Tangani', 'G' => 'Jumlah Belum Bayar Ditandatangani', 'H' => 'Status In Payment'],
            2 => ['A' => 'INV/2026/09/0004', 'B' => 'Toko Lama', 'C' => '46271', 'D' => '46285', 'E' => '900000', 'F' => '900000', 'G' => '600000', 'H' => 'Partial'],
            3 => ['A' => 'INV/2026/09/0005', 'B' => 'Toko Lama', 'C' => '46272', 'D' => '46286', 'E' => '400000', 'F' => '400000', 'G' => '0', 'H' => 'Paid']]);
        try {
            $owner = User::factory()->create(['role' => 'owner']);
            $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertSessionHasNoErrors();

            $invoice = DB::table('invoices')->where('number', 'INV/2026/09/0004')->first();
            $this->assertSame(['posted', null, 900000, 300000, 300000, '2026-09-06', '2026-09-20'],
                [$invoice->status, $invoice->sales_order_id, $invoice->total, $invoice->paid_amount, $invoice->opening_paid, $invoice->issue_date, $invoice->due_date]);
            $this->assertDatabaseMissing('invoices', ['number' => 'INV/2026/09/0005']);
            $this->assertDatabaseHas('customers', ['id' => $invoice->customer_id, 'name' => 'Toko Lama']);
            $this->assertDatabaseCount('journal_entries', 0);
            $this->assertDatabaseCount('fiscal_periods', 0);

            $this->get(route('invoices.index', ['paid' => 'belum']))->assertOk()->assertSee('INV/2026/09/0004')->assertSee('Toko Lama');
            $this->get(route('invoices.show', $invoice->id))->assertOk()->assertSee('Invoice dari sistem lama')->assertSee('Catat pembayaran')
                ->assertDontSee('Koreksi tagihan');
            $this->post(route('invoices.pdf', $invoice->id))->assertOk();

            $cash = app(Documents::class)->create('accounts', ['code' => 'cash-test', 'name' => 'Kas uji', 'type' => 'asset', 'is_cash' => true]);
            $key = (string) Str::uuid();
            $this->post(route('payments.store'), [
                'customer_id' => $invoice->customer_id, 'account_id' => $cash, 'actual_paid_on' => '2026-09-25',
                'method' => 'cash', 'request_key' => $key, 'amount' => 600000,
                'allocations' => [['invoice_id' => $invoice->id, 'amount' => 600000]],
            ])->assertSessionHasNoErrors();
            $payment = DB::table('payments')->where('request_key', $key)->value('id');
            $this->post(route('payments.action', [$payment, 'verify']))->assertRedirect();
            $this->post(route('payments.action', [$payment, 'post']))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'paid_amount' => 900000, 'paid_on' => '2026-09-25']);
            $this->assertDatabaseHas('fiscal_periods', ['starts_on' => '2026-09-01', 'ends_on' => '2026-09-30', 'locked' => false]);

            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertSessionHasNoErrors();
            $this->get(route('invoices.index'))->assertOk();
            $this->assertSame(1, DB::table('invoices')->count());
        } finally {
            unlink($path);
        }
    }

    public function test_posting_opens_its_month_and_stops_only_at_a_locked_month(): void
    {
        DB::table('fiscal_periods')->insert(['starts_on' => '2026-10-01', 'ends_on' => '2026-10-15', 'locked' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['2026-10-16', '2026-10-31'], [Ledger::period('2026-10-20')->starts_on, Ledger::period('2026-10-20')->ends_on]);
        $this->assertTrue((bool) Ledger::period('2026-10-03')->locked);
        $this->assertSame(['2026-11-01', '2026-11-30'], [Ledger::period('2026-11-05')->starts_on, Ledger::period('2026-11-05')->ends_on]);
        $this->assertDatabaseCount('fiscal_periods', 3);
    }

    public function test_import_page_is_closed_once_migration_is_done(): void
    {
        config(['erp.legacy_import' => false]);
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $this->get(route('odoo-import.index'))->assertForbidden();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Impor data');
    }

    public function test_opening_proposal_waits_for_stock_value_and_posts_once(): void
    {
        $path = $this->openingWorkbook();
        try {
            $this->actingAs(User::factory()->create(['role' => 'admin']))->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertForbidden();
            $this->assertDatabaseCount('import_batches', 0);
            $actor = User::factory()->create(['role' => 'owner']);
            $this->actingAs($actor)->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertSessionHasNoErrors();
            $recordId = DB::table('odoo_history_records')->where('dataset', 'opening.proposal')->value('id');
            $this->actingAs(User::factory()->create(['role' => 'admin']))->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.opening.activate', $recordId))->assertForbidden();
            $this->actingAs($actor)->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.opening.activate', $recordId))->assertSessionHasErrors('opening');
            DB::table('fiscal_periods')->insert(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31',
                'locked' => false, 'created_at' => now(), 'updated_at' => now()]);
            $this->post(route('odoo-import.opening.activate', $recordId))->assertSessionHasErrors('opening');
            $this->assertDatabaseCount('journal_entries', 0);
            $inventory = DB::table('accounts')->where('code', 'inventory')->value('id');
            $equity = DB::table('accounts')->where('code', 'opening_balance')->value('id');
            DB::transaction(fn () => app(Ledger::class)->post('odoo_history_records', $recordId + 1000,
                'opening_import', '2026-12-14', $actor->id, [[$inventory, 500], [$equity, -500]]));

            $this->post(route('odoo-import.opening.activate', $recordId))->assertRedirect(route('odoo-import.index'))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('journal_entries', ['source_id' => $recordId, 'event' => 'opening_proposal']);
            $this->post(route('odoo-import.opening.activate', $recordId))->assertSessionHasNoErrors();
            $this->assertDatabaseCount('journal_entries', 2);
        } finally {
            unlink($path);
        }
    }

    public function test_positive_paid_invoice_cannot_be_imported_as_an_excluded_invoice(): void
    {
        $path = $this->workbook([1 => ['A' => 'No Faktur', 'B' => 'Tanggal', 'C' => 'Jatuh Tempo', 'D' => 'Pelanggan', 'E' => 'Total', 'F' => 'Status', 'G' => 'Alasan'],
            2 => ['A' => 'INV/2026/00999', 'B' => '2026-05-20', 'C' => '2026-05-20', 'D' => 'Green Asana', 'E' => '700000', 'F' => 'lunas', 'G' => 'Uji']]);
        try {
            $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertSessionHasErrors('files');
            $this->assertDatabaseCount('import_batches', 0);
            $this->assertDatabaseCount('invoices', 0);
        } finally {
            unlink($path);
        }
    }

    private function purchaseWorkbook(): string
    {
        return $this->workbook([1 => ['A' => 'No Order', 'B' => 'Tanggal', 'C' => 'Kode Pemasok', 'D' => 'Pemasok', 'E' => 'Pembeli', 'F' => 'Total', 'G' => 'Status'],
            2 => ['A' => 'P00062', 'B' => '2026-12-14', 'C' => 'C0144', 'D' => 'Vendor Satu', 'E' => 'Arga', 'F' => '1000', 'G' => 'Order']]);
    }

    private function openingWorkbook(): string
    {
        return $this->workbook([1 => ['A' => 'Saldo Awal per 14 Desember 2026 - Contoh Produksi'],
            4 => ['A' => 'Akun', 'B' => 'Usulan saldo awal (Rp)'],
            6 => ['A' => 'Kas & Bank', 'B' => '0'], 7 => ['A' => 'Piutang usaha', 'B' => '300'],
            8 => ['A' => 'Persediaan', 'B' => '500'], 9 => ['A' => 'Aset tetap', 'B' => '200'],
            13 => ['A' => 'Utang usaha', 'B' => '0'], 14 => ['A' => 'Pasiva lain-lain', 'B' => '0']]);
    }

    private function workbook(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'erp-manual-');
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $number => $cells) {
            $xml .= '<row r="'.$number.'">';
            foreach ($cells as $column => $value) {
                $xml .= '<c r="'.$column.$number.'" t="inlineStr"><is><t>'.htmlspecialchars((string) $value, ENT_XML1).'</t></is></c>';
            }
            $xml .= '</row>';
        }
        $archive = new ZipArchive;
        $archive->open($path, ZipArchive::OVERWRITE);
        $archive->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
        $archive->close();

        return $path;
    }

    private function upload(string $path): UploadedFile
    {
        return new UploadedFile($path, 'migrasi.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
