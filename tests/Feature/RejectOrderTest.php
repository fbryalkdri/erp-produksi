<?php

namespace Tests\Feature;

use App\Domain\Erp\Billing;
use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RejectOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $customer;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        $this->owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($this->owner)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $this->customer = $documents->create('customers', ['name' => 'Customer tes', 'address' => 'Alamat tes']);
        $this->product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP', 'type' => 'raw', 'sale_price' => 1000]);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        DB::table('stock_balances')->insert(['location_id' => $this->location('raw'), 'product_id' => $this->product, 'on_hand' => 1050, 'value' => 525000]);
    }

    private function location(string $code): int
    {
        return DB::table('locations')->where('code', $code)->value('id');
    }

    private function onHand(string $code): int
    {
        return (int) DB::table('stock_balances')->where('product_id', $this->product)->where('location_id', $this->location($code))->sum('on_hand');
    }

    private function confirmedOrder(int $units = 100): object
    {
        $this->post(route('sales-orders.store'), ['customer_id' => $this->customer, 'order_date' => '2026-12-01',
            'items' => [['product_id' => $this->product, 'units' => $units]]])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->latest('id')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();

        return $order;
    }

    /** Produce, put on the road, and invoice the order. */
    private function orderInDelivery(): array
    {
        $order = $this->confirmedOrder();
        $line = DB::table('sales_order_items')->where('sales_order_id', $order->id)->first();
        $this->post(route('work-orders.store', $order->id), [
            'sales_order_item_id' => $line->id, 'assigned_to' => $this->owner->id, 'target_quantity' => 100, 'requires_design' => 0,
        ])->assertSessionHasNoErrors();
        $work = DB::table('work_orders')->latest('id')->first();
        $this->post(route('work-orders.finish', $work->id), ['good' => 100, 'rejected' => 0, 'completed_on' => '2026-12-11'])->assertSessionHasNoErrors();
        $this->post(route('deliveries.store', $order->id), [
            'request_key' => (string) Str::uuid(), 'dispatch_on' => '2026-12-11', 'courier' => 'Kurir', 'delivery_cost' => 10000,
            'items' => [['sales_order_item_id' => $line->id, 'quantity' => 100]],
        ])->assertSessionHasNoErrors();
        $delivery = DB::table('deliveries')->latest('id')->first();
        $this->post(route('deliveries.dispatch', $delivery->id))->assertSessionHasNoErrors();
        $invoice = app(Billing::class)->createInvoice(['sales_order_id' => $order->id, 'issue_date' => '2026-12-11', 'due_date' => '2026-12-18',
            'description' => 'Tagihan', 'total' => 100000], $this->owner->id);
        app(Billing::class)->postInvoice($invoice, $this->owner->id);

        return [$order, $delivery, $invoice];
    }

    private function arBalance(): int
    {
        return (int) DB::table('journal_lines')->where('account_id', DB::table('accounts')->where('code', 'ar')->value('id'))->sum(DB::raw('debit - credit'));
    }

    public function test_an_order_on_the_road_is_rejected_after_the_goods_come_back_and_stays_in_the_list(): void
    {
        [$order, $delivery, $invoice] = $this->orderInDelivery();
        $this->assertSame(100000, $this->arBalance());

        $this->post(route('sales-orders.cancel', $order->id), ['reason' => 'Customer batal'])
            ->assertSessionHasErrors(['reject' => 'Surat jalan '.$delivery->number.' masih dalam pengantaran. Buka surat jalannya, tekan "Barang kembali dari transit", lalu tolak order.']);
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'pengantaran']);

        $this->post(route('deliveries.fail', $delivery->id), ['date' => '2026-12-11', 'reason' => 'Customer batal'])->assertSessionHasNoErrors();
        $this->assertSame(100, $this->onHand('finished'));
        $this->get(route('sales-orders.show', $order->id))->assertOk()->assertSee('Tolak order')->assertSee('Hasil produksi (100 pcs)');

        $this->post(route('sales-orders.cancel', $order->id), ['reason' => 'Customer batal', 'finished_goods' => 'stock'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'cancelled']);
        $this->assertSame(0, $this->arBalance());
        $this->assertSame(0, $this->onHand('finished'));
        $this->assertSame(1050, $this->onHand('raw'));
        $this->assertSame(0, (int) DB::table('stock_balances')->where('product_id', $this->product)->sum('reserved'));

        $this->get(route('sales-orders.index'))->assertOk()->assertSee($order->number)->assertSee('Ditolak');
        $this->get(route('sales-orders.index', ['stage' => 'cancelled']))->assertOk()->assertSee($order->number);
        $this->get(route('sales-orders.show', $order->id))->assertOk()->assertSee('Order ditolak.')->assertDontSee('Tolak order</button>', false);
        $this->get(route('invoices.index', ['paid' => 'ditolak']))->assertOk()->assertSee(DB::table('invoices')->where('id', $invoice)->value('number'))->assertSee('Ditolak');
    }

    public function test_finished_goods_can_be_written_off_and_a_paid_invoice_blocks_the_rejection(): void
    {
        [$order, $delivery, $invoice] = $this->orderInDelivery();
        $this->post(route('deliveries.fail', $delivery->id), ['date' => '2026-12-11', 'reason' => 'Batal'])->assertSessionHasNoErrors();
        DB::table('invoices')->where('id', $invoice)->update(['paid_amount' => 50000]);
        $this->post(route('sales-orders.cancel', $order->id), ['reason' => 'Batal'])->assertSessionHasErrors('reject');
        DB::table('invoices')->where('id', $invoice)->update(['paid_amount' => 0]);

        $this->post(route('sales-orders.cancel', $order->id), ['reason' => 'Batal', 'finished_goods' => 'reject'])->assertSessionHasNoErrors();
        $this->assertSame(1050 - 100, $this->onHand('raw'));
        $this->assertSame(100, $this->onHand('quarantine'));
    }

    public function test_draft_documents_are_cleared_and_sales_cannot_reject_an_order_with_production(): void
    {
        $order = $this->confirmedOrder();
        $line = DB::table('sales_order_items')->where('sales_order_id', $order->id)->first();
        $this->post(route('work-orders.store', $order->id), [
            'sales_order_item_id' => $line->id, 'assigned_to' => $this->owner->id, 'target_quantity' => 100, 'requires_design' => 1,
        ])->assertSessionHasNoErrors();
        $this->post(route('deliveries.store', $order->id), [
            'request_key' => (string) Str::uuid(), 'dispatch_on' => '2026-12-11', 'courier' => 'Kurir', 'delivery_cost' => 10000,
            'items' => [['sales_order_item_id' => $line->id, 'quantity' => 100]],
        ])->assertSessionHasNoErrors();
        $work = DB::table('work_orders')->first();
        $this->post(route('work-orders.start', $work->id));

        $this->post(route('sales-orders.cancel', $order->id), ['reason' => 'Batal'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('work_orders', ['id' => $work->id, 'status' => 'cancelled']);
        $this->assertDatabaseCount('deliveries', 0);
        $this->assertSame(0, (int) DB::table('stock_balances')->where('product_id', $this->product)->sum('reserved'));

        $second = $this->confirmedOrder();
        $secondLine = DB::table('sales_order_items')->where('sales_order_id', $second->id)->first();
        $this->post(route('work-orders.store', $second->id), [
            'sales_order_item_id' => $secondLine->id, 'assigned_to' => $this->owner->id, 'target_quantity' => 100, 'requires_design' => 0,
        ])->assertSessionHasNoErrors();
        $this->post(route('work-orders.finish', DB::table('work_orders')->latest('id')->value('id')), ['good' => 100, 'rejected' => 0, 'completed_on' => '2026-12-11']);
        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->post(route('sales-orders.cancel', $second->id), ['reason' => 'Batal'])->assertForbidden();
    }

    public function test_a_posted_unpaid_invoice_can_be_rejected_on_its_own(): void
    {
        $order = $this->confirmedOrder();
        $before = (int) DB::table('sales_orders')->where('id', $order->id)->value('unbilled_value');
        $invoice = app(Billing::class)->createInvoice(['sales_order_id' => $order->id, 'issue_date' => '2026-12-11', 'due_date' => '2026-12-18',
            'description' => 'DP', 'total' => 40000], $this->owner->id);
        app(Billing::class)->postInvoice($invoice, $this->owner->id);
        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee('Tolak invoice');

        $this->post(route('invoices.reject', $invoice), [])->assertSessionHasErrors('reason');
        $this->post(route('invoices.reject', $invoice), ['reason' => 'Nominal salah'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'cancelled']);
        $this->assertSame(0, $this->arBalance());
        $this->assertSame($before, (int) DB::table('sales_orders')->where('id', $order->id)->value('unbilled_value'));
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'confirmed']);
        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee('Ditolak')->assertDontSee('Tolak invoice</summary>', false);
    }
}
