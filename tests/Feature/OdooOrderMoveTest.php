<?php

namespace Tests\Feature;

use App\Domain\Erp\OdooOrders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use XMLWriter;
use ZipArchive;

class OdooOrderMoveTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'owner', 'email' => 'owner@example.test']);
        $path = $this->workbook(
            ['Referensi Order', 'Tanggal Pembuatan', 'Pelanggan', 'Penjual', 'Total', 'Status'],
            [
                ['S-NOV', 46356, 'Pelanggan Lama', 'Arga', 300000, 'Order Penjualan'],
                ['S-DES-1', 46357.5, 'Pelanggan A', 'Arga', 890000, 'Order Penjualan'],
                ['S-DES-2', 46358, 'Pelanggan B', 'Arga', 1250000, 'Order Penjualan'],
                ['S-QT', 46358, 'Pelanggan B', 'Arga', 50000, 'Penawaran'],
            ],
        );
        try {
            $this->artisan('erp:odoo', ['files' => [$path], '--publish' => true])->assertSuccessful();
        } finally {
            unlink($path);
        }
    }

    public function test_dry_run_lists_orders_from_the_start_date_without_writing(): void
    {
        $this->artisan('erp:odoo-orders', ['owner-email' => 'owner@example.test', '--from' => '2026-12-01', '--dry-run' => true])
            ->expectsOutputToContain('S-DES-1')->expectsOutputToContain('2 order · total Rp2.140.000')
            ->doesntExpectOutputToContain('S-NOV')->doesntExpectOutputToContain('S-QT')->assertSuccessful();

        $this->assertDatabaseCount('sales_orders', 0);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_orders_become_confirmed_sales_orders_once_and_replace_the_history_rows(): void
    {
        $this->artisan('erp:odoo-orders', ['owner-email' => 'owner@example.test', '--from' => '2026-12-01'])
            ->expectsQuestion('Kata sandi owner', 'password')
            ->expectsConfirmation('Buat 2 sales order aktif dari data Odoo di atas?', 'yes')
            ->expectsOutputToContain('2 order Odoo dipindahkan menjadi sales order aktif.')->assertSuccessful();

        $this->assertDatabaseCount('sales_orders', 2);
        $this->assertDatabaseHas('products', ['sku' => 'SO-TOTAL', 'type' => 'service', 'active' => true]);
        $order = DB::table('sales_orders')->where('total', 890000)->first();
        $this->assertSame('confirmed', $order->status);
        $this->assertSame('2026-12-01', $order->order_date);
        $this->assertSame($this->owner->id, $order->pic_id);
        $this->assertStringContainsString('S-DES-1', $order->notes);
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $order->id, 'units' => 1, 'unit_price' => 890000, 'total' => 890000]);
        $history = DB::table('odoo_history_records')->where('reference', 'S-DES-1')->first();
        $this->assertSame($order->id, $history->sales_order_id);
        $this->assertNull(DB::table('odoo_history_records')->where('reference', 'S-NOV')->value('sales_order_id'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'import.order_moved', 'entity_id' => $order->id]);

        $this->artisan('erp:odoo-orders', ['owner-email' => 'owner@example.test', '--from' => '2026-12-01'])
            ->expectsOutputToContain('Tidak ada order Odoo yang perlu dipindahkan.')->assertSuccessful();
        $this->assertDatabaseCount('sales_orders', 2);

        $this->actingAs($this->owner)->withSession(['erp_session_version' => 0]);
        $this->get(route('sales-orders.index'))->assertOk()
            ->assertSee($order->number)->assertSee('S-NOV')->assertDontSee(route('sales-orders.document', $history->id));
        $this->get(route('sales-orders.document', $history->id))->assertRedirect(route('sales-orders.show', $order->id));
        $this->get(route('sales-orders.show', $order->id))->assertOk()->assertSee('890.000');
        $this->get(route('dashboard'))->assertOk()->assertSee($order->number)->assertDontSee(OdooOrders::PLACEHOLDER_SKU);
    }

    public function test_a_wrong_owner_password_moves_nothing(): void
    {
        $this->artisan('erp:odoo-orders', ['owner-email' => 'owner@example.test', '--from' => '2026-12-01'])
            ->expectsQuestion('Kata sandi owner', 'salah')
            ->expectsOutputToContain('Autorisasi owner gagal.')->assertFailed();

        $this->assertDatabaseCount('sales_orders', 0);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_the_start_date_must_be_a_valid_date(): void
    {
        $this->artisan('erp:odoo-orders', ['owner-email' => 'owner@example.test', '--from' => '2026-13-01', '--dry-run' => true])
            ->expectsOutputToContain('Isi --from dengan tanggal format Y-m-d.')->assertFailed();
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
