<?php

namespace Tests\Feature;

use App\Domain\Erp\Billing;
use App\Domain\Erp\Documents;
use App\Domain\Erp\Sales;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DocumentNumberingTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_21_090000_continue_legacy_document_numbers.php';

    private int $actor;

    private int $customer;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->create();
        $owner->forceFill(['role' => 'owner'])->save();
        $this->actor = $owner->id;
        $documents = app(Documents::class);
        $this->customer = $documents->create('customers', ['name' => 'Toko Uji', 'address' => 'Alamat uji']);
        $this->product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP', 'type' => 'raw', 'sale_price' => 1000]);
    }

    public function test_new_orders_and_invoices_continue_the_old_numbers_across_months_and_years(): void
    {
        $first = $this->order('2026-12-21');
        $second = $this->order('2027-01-02');
        $this->assertSame(['S00124', 'S00125'], [$this->number('sales_orders', $first), $this->number('sales_orders', $second)]);

        $december = $this->invoice($first, '2026-12-21');
        $january = $this->invoice($second, '2027-01-02');
        $this->assertSame(['INV/2026/00131', 'INV/2027/00132'], [$this->number('invoices', $december), $this->number('invoices', $january)]);
        $this->assertDatabaseHas('invoices', ['id' => $december, 'description' => 'Tagihan penuh untuk order S00124']);
    }

    public function test_changing_the_date_of_a_draft_invoice_keeps_its_running_number(): void
    {
        $invoice = $this->invoice($this->order('2026-12-21'), '2026-12-21');

        $this->redate($invoice, '2026-11-30');
        $this->assertSame('INV/2026/00131', $this->number('invoices', $invoice));
        $this->redate($invoice, '2027-01-03');
        $this->assertSame('INV/2027/00131', $this->number('invoices', $invoice));
        $this->assertSame('INV/2027/00132', $this->number('invoices', $this->invoice($this->order('2027-01-04'), '2027-01-04')));
    }

    public function test_existing_documents_are_renumbered_once_in_the_order_they_were_made(): void
    {
        $orders = [$this->order('2026-12-15'), $this->order('2026-12-16'), $this->order('2026-12-16')];
        $invoices = [$this->invoice($orders[0], '2026-12-15'), $this->invoice($orders[1], '2026-12-16')];
        // Put back the numbers these documents had before the change; the third order came from the old system.
        foreach ([[$orders[0], 'SO/2026/12/00001'], [$orders[1], 'SO/2026/12/00002'], [$orders[2], 'S00122']] as [$id, $number]) {
            DB::table('sales_orders')->where('id', $id)->update(['number' => $number]);
        }
        foreach ($invoices as $index => $id) {
            DB::table('invoices')->where('id', $id)->update(['number' => 'INV/2026/12/0000'.($index + 1),
                'description' => 'Tagihan penuh untuk order SO/2026/12/0000'.($index + 1)]);
        }
        DB::table('invoices')->where('id', $invoices[0])->update(['status' => 'posted']);
        DB::table('invoice_items')->where('invoice_id', $invoices[1])->update(['description' => 'Tagihan order SO/2026/12/00002']);
        $legacy = $this->invoice($orders[2], '2026-12-16');
        DB::table('invoices')->where('id', $legacy)->update(['number' => 'INV/2026/00130', 'sales_order_id' => null]);
        DB::table('document_sequences')->whereIn('scope', ['S', 'INV'])->delete();

        $migration = require database_path(self::MIGRATION);
        $migration->up();
        $migration->up();

        $this->assertSame(['S00124', 'S00125', 'S00122'], array_map(fn (int $id): string => $this->number('sales_orders', $id), $orders));
        $this->assertSame(['INV/2026/00131', 'INV/2026/00132', 'INV/2026/00130'],
            array_map(fn (int $id): string => $this->number('invoices', $id), [...$invoices, $legacy]));
        $this->assertDatabaseHas('invoices', ['id' => $invoices[0], 'status' => 'posted', 'description' => 'Tagihan penuh untuk order S00124']);
        $this->assertDatabaseHas('invoice_items', ['invoice_id' => $invoices[1], 'description' => 'Tagihan order S00125']);
        $this->assertSame(4, DB::table('audit_logs')->where('action', 'number.continue')->count());
        $audit = DB::table('audit_logs')->where(['action' => 'number.continue', 'entity_type' => 'invoices', 'entity_id' => $invoices[0]])->first();
        $this->assertSame(['number' => 'INV/2026/12/00001'], json_decode($audit->before, true));
        $this->assertSame(['number' => 'INV/2026/00131'], json_decode($audit->after, true));

        $next = $this->order('2026-12-21');
        $this->assertSame('S00126', $this->number('sales_orders', $next));
        $this->assertSame('INV/2026/00133', $this->number('invoices', $this->invoice($next, '2026-12-21')));
        $this->actingAs(User::query()->findOrFail($this->actor))->withSession(['erp_session_version' => 0])
            ->get(route('settings.audit'))->assertOk()->assertSee('INV/2026/12/00001')->assertSee('INV/2026/00131');
    }

    private function order(string $date): int
    {
        $id = app(Sales::class)->create('sales_orders', ['customer_id' => $this->customer, 'order_date' => $date,
            'items' => [['product_id' => $this->product, 'unit' => 'pcs', 'units' => 10]]], $this->actor);
        DB::table('sales_orders')->where('id', $id)->update(['status' => 'confirmed']);

        return $id;
    }

    private function invoice(int $order, string $date): int
    {
        return app(Billing::class)->createInvoice(['sales_order_id' => $order, 'issue_date' => $date, 'due_date' => $date,
            'copy_order_items' => true], $this->actor);
    }

    private function redate(int $invoice, string $date): void
    {
        app(Billing::class)->updateDraftInvoice($invoice, ['issue_date' => $date, 'due_date' => $date, 'description' => 'Uji', 'total' => 10000,
            'items' => [['description' => 'Cup', 'quantity' => 10, 'unit_price' => 1000]]], $this->actor);
    }

    private function number(string $table, int $id): string
    {
        return (string) DB::table($table)->where('id', $id)->value('number');
    }
}
