<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Domain\Erp\OdooExport;
use App\Domain\Erp\OdooHistory;
use App\Domain\Erp\OdooWorkbook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OdooWorkbookTest extends TestCase
{
    use RefreshDatabase;

    public function test_newer_workbook_limits_shipment_to_legacy_balance_after_erp_transit(): void
    {
        [$order, $item, $product] = $this->orderWithStock('Cup uji migrasi', 'CUP-UJI-MIGRASI', 1000);
        $reference = 'SO-PARTIAL-WORKBOOK';
        $this->linkOdooOrder($order, $reference);
        $row = ['no_order' => $reference, 'produk' => 'Cup uji migrasi', 'jenis' => 'produk', 'qty' => '800', 'qty_terkirim' => '450'];
        [$batch] = app(OdooExport::class)->stageRecords('migration.sales_order_detail', hash('sha256', $reference), array_keys($row),
            [
                ['key' => $reference.'|1', 'data' => $row],
                ['key' => $reference.'|2', 'data' => array_replace($row, ['qty' => '200', 'qty_terkirim' => '150'])],
            ]);
        DB::table('import_batches')->where('id', $batch)->update(['status' => 'published']);

        $this->post(route('deliveries.store', $order), $this->shipment($item, 401))->assertSessionHasErrors('legacy_stock');
        $this->assertDatabaseCount('deliveries', 0);
        $this->post(route('deliveries.store', $order), $this->shipment($item, 250))->assertSessionHasNoErrors();
        $delivery = DB::table('deliveries')->value('id');
        $this->post(route('deliveries.dispatch', $delivery), ['lid_from_warehouse' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'on_hand' => 750]);
        $this->post(route('deliveries.store', $order), $this->shipment($item, 151))->assertSessionHasErrors('legacy_stock');
        $this->post(route('deliveries.store', $order), $this->shipment($item, 150))->assertSessionHasNoErrors();
    }

    public function test_order_fully_shipped_in_the_legacy_system_skips_production_and_delivery_guidance(): void
    {
        [$order] = $this->orderWithStock('Cup uji terkirim penuh', 'CUP-UJI-TERKIRIM', 1000);
        $this->linkOdooOrder($order, 'SO-SHIPPED-WORKBOOK');
        $this->publishLegacyDetail('SO-SHIPPED-WORKBOOK', 'Cup uji terkirim penuh', 1000, 1000);

        $this->get(route('sales-orders.show', $order))->assertOk()
            ->assertSee('Barang sudah diterima. Buat invoice, lalu tunggu pembayaran.')
            ->assertDontSee('Buat work order agar tim produksi')
            ->assertSee('Diproduksi<span class="sr-only"> (selesai)</span>', false)
            ->assertSee('(tahap saat ini)', false);
    }

    public function test_order_partly_shipped_in_the_legacy_system_still_waits_for_production(): void
    {
        [$order] = $this->orderWithStock('Cup uji terkirim sebagian', 'CUP-UJI-SEBAGIAN-KIRIM', 1000);
        $this->linkOdooOrder($order, 'SO-PARTLY-SHIPPED');
        $this->publishLegacyDetail('SO-PARTLY-SHIPPED', 'Cup uji terkirim sebagian', 1000, 400);

        $this->get(route('sales-orders.show', $order))->assertOk()
            ->assertSee('Order dibuat<span class="sr-only"> (tahap saat ini)</span>', false)
            ->assertDontSee('Diproduksi<span class="sr-only"> (selesai)</span>', false);
    }

    public function test_complete_workbook_preview_and_import_keep_bank_payments_unposted(): void
    {
        $path = dirname(__DIR__, 3).'/Migrasi Odoo Contoh Produksi 14-12-2026 (2).xlsx';
        if (! is_file($path)) {
            $this->markTestSkipped('Workbook sumber tidak tersedia di lingkungan ini.');
        }
        $inspection = app(OdooWorkbook::class)->inspect($path);
        $this->assertSame([], $inspection['errors']);
        $this->assertSame(14, count($inspection['counts']));
        $this->assertSame(292, $inspection['counts']['tagihan_pembelian']);
        $this->assertSame('201465642.92', $inspection['totals']['tagihan_pembelian']);

        $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
        $this->post(route('odoo-import.store'), ['files' => [new UploadedFile($path, 'migrasi.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true)]])
            ->assertSessionHasErrors('files.0');
        $upload = new UploadedFile($path, 'migrasi.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->post(route('odoo-import.workbook.upload'), ['workbook' => $upload])
            ->assertRedirect(route('odoo-import.workbook.preview'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('import_batches', 0);
        $this->get(route('odoo-import.workbook.preview'))->assertOk()->assertSee('S00117')->assertSee('P00009');
        $this->post(route('odoo-import.workbook.confirm'))->assertSessionHasErrors('reviewed');
        $this->post(route('odoo-import.workbook.confirm'), ['reviewed' => '1'])
            ->assertRedirect(route('odoo-import.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('import_batches', ['dataset' => 'migration.tagihan_pembelian', 'row_count' => 292]);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->get(route('purchase-orders.index'))->assertOk()->assertSee('BILL/2026/12/0007')->assertSee('Prive pemilik');
        $this->get(route('purchase-orders.index', ['tab' => 'po']))->assertOk()->assertSee('Purchase order');

        $this->assertSame(292, DB::table('import_rows')->whereIn('import_batch_id', DB::table('import_batches')
            ->where('dataset', 'migration.tagihan_pembelian')->select('id'))->count());
    }

    private function orderWithStock(string $name, string $sku, int $quantity): array
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(10, 0));
        $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
        $customer = $documents->create('customers', ['name' => 'Pelanggan migrasi', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['sku' => $sku, 'name' => $name, 'type' => 'raw', 'sale_price' => 0]);
        $raw = DB::table('locations')->where('code', 'raw')->value('id');
        DB::table('stock_balances')->insert(['product_id' => $product, 'location_id' => $raw, 'on_hand' => $quantity, 'value' => $quantity * 300]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(), 'items' => [['product_id' => $product, 'units' => $quantity]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->value('id');
        $this->post(route('sales-orders.confirm', $order))->assertRedirect()->assertSessionHasNoErrors();

        return [$order, DB::table('sales_order_items')->value('id'), $product];
    }

    private function linkOdooOrder(int $order, string $reference): void
    {
        $row = ['Referensi Order' => $reference, 'Tanggal Pembuatan' => '2026-12-12', 'Pelanggan' => 'Pelanggan migrasi',
            'Penjual' => 'Sales', 'Total' => '1000', 'Status' => 'Order Penjualan'];
        [$batch] = app(OdooExport::class)->stageRecords('sale.order', hash('sha256', 'header|'.$reference), array_keys($row),
            [['key' => $reference, 'data' => $row]]);
        app(OdooHistory::class)->publish([$batch => false]);
        DB::table('odoo_history_records')->where(['dataset' => 'sale.order', 'reference' => $reference])->update(['sales_order_id' => $order]);
    }

    private function publishLegacyDetail(string $reference, string $product, int $ordered, int $shipped): void
    {
        $row = ['no_order' => $reference, 'produk' => $product, 'jenis' => 'produk', 'qty' => (string) $ordered, 'qty_terkirim' => (string) $shipped];
        [$batch] = app(OdooExport::class)->stageRecords('migration.sales_order_detail', hash('sha256', 'detail|'.$reference), array_keys($row),
            [['key' => $reference.'|1', 'data' => $row]]);
        DB::table('import_batches')->where('id', $batch)->update(['status' => 'published']);
    }

    private function shipment(int $item, int $quantity): array
    {
        return ['request_key' => (string) Str::uuid(), 'dispatch_on' => Documents::today(), 'courier' => 'Kurir uji', 'delivery_cost' => 0,
            'items' => [['sales_order_item_id' => $item, 'quantity' => $quantity]]];
    }
}
