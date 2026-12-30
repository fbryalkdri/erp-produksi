<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use ZipArchive;

class ListExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_main_list_downloads_its_filtered_rows_as_excel(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $docs = app(Documents::class);
        $docs->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $vendor = $docs->create('vendors', ['name' => 'Pabrik Cup Jaya', 'phone' => '0811']);
        $cup = $docs->create('products', ['name' => 'Cup PP 14 oz', 'sku' => 'CUP-14', 'type' => 'raw', 'sale_price' => 1000]);
        $customer = $docs->create('customers', ['name' => 'Kopi Senja', 'address' => 'Jl. A']);
        $docs->create('customers', ['name' => 'Toko Lain', 'address' => 'Jl. B']);
        $this->post(route('purchase-orders.store'), ['vendor_id' => $vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-11',
            'items' => [['product_id' => $cup, 'unit' => 'pcs', 'units' => 500, 'unit_price' => 320]]]);
        $this->post(route('sales-orders.store'), ['customer_id' => $customer, 'order_date' => '2026-12-05', 'address' => 'Jl. A',
            'items' => [['product_id' => $cup, 'units' => 300]]]);

        $this->get(route('sales-orders.index'))->assertSee('Unduh Excel')->assertSee('format=xlsx', false);
        $lists = [
            [route('sales-orders.index', ['format' => 'xlsx']), 'order-', ['Kopi Senja', '300000']],
            [route('invoices.index', ['format' => 'xlsx']), 'invoice-', ['Belum dibayar (Rp)']],
            [route('purchase-orders.index', ['format' => 'xlsx']), 'biaya-operasional-', ['Pabrik Cup Jaya', '160000', 'Dipesan']],
            [route('master.index', ['module' => 'customers', 'q' => 'Senja', 'format' => 'xlsx']), 'customer-', ['Kopi Senja']],
            [route('master.index', ['module' => 'vendors', 'format' => 'xlsx']), 'vendor-', ['Pabrik Cup Jaya', '0811']],
            [route('master.index', ['module' => 'products', 'format' => 'xlsx']), 'produk-', ['Cup PP 14 oz', 'CUP-14', 'Aktif']],
        ];
        foreach ($lists as [$url, $prefix, $expected]) {
            $response = $this->get($url)->assertOk();
            $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse, $url);
            $this->assertStringContainsString($prefix, $response->headers->get('content-disposition'));
            $sheet = $this->sheet($response->baseResponse->getFile()->getPathname());
            foreach ($expected as $text) {
                $this->assertStringContainsString($text, $sheet, $url);
            }
            if (str_contains($url, 'Senja')) {
                $this->assertStringNotContainsString('Toko Lain', $sheet);
            }
        }
        $this->assertSame(6, DB::table('audit_logs')->where('action', 'list.export')->count());

        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->withSession(['erp_session_version' => $sales->session_version]);
        $this->get(route('purchase-orders.index', ['format' => 'xlsx']))->assertForbidden();
    }

    private function sheet(string $path): string
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = '';
        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (str_starts_with($zip->getNameIndex($index), 'xl/')) {
                $xml .= $zip->getFromIndex($index);
            }
        }
        $zip->close();

        return $xml;
    }
}
