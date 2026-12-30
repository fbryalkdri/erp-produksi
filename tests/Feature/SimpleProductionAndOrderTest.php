<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SimpleProductionAndOrderTest extends TestCase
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
        DB::table('stock_balances')->insert(['location_id' => DB::table('locations')->where('code', 'raw')->value('id'),
            'product_id' => $this->product, 'on_hand' => 1050, 'value' => 525000]);
    }

    private function confirmedOrder(): object
    {
        $this->post(route('sales-orders.store'), ['customer_id' => $this->customer, 'order_date' => '2026-12-01',
            'items' => [['product_id' => $this->product, 'units' => 1000]]])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();

        return $order;
    }

    public function test_production_is_finished_in_one_form_and_the_delivery_note_points_to_it(): void
    {
        $order = $this->confirmedOrder();
        $line = DB::table('sales_order_items')->first();
        $this->post(route('work-orders.store', $order->id), [
            'sales_order_item_id' => $line->id, 'assigned_to' => $this->owner->id, 'target_quantity' => 1000, 'requires_design' => 0,
        ])->assertSessionHasNoErrors();
        $work = DB::table('work_orders')->first();

        $this->post(route('deliveries.store', $order->id), [
            'request_key' => (string) Str::uuid(), 'dispatch_on' => '2026-12-11', 'courier' => 'Kurir', 'delivery_cost' => 10000,
            'items' => [['sales_order_item_id' => $line->id, 'quantity' => 1000]],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $delivery = DB::table('deliveries')->first();
        $this->get(route('deliveries.show', $delivery->id))->assertOk()->assertSee('Isi hasil QC')
            ->assertSee(route('work-orders.show', $work->id).'#hasil-qc', false);

        $this->get(route('work-orders.show', $work->id))->assertOk()->assertSee('Selesaikan produksi')
            ->assertSee(route('work-orders.finish', $work->id), false)->assertSee('value="1000"', false);

        $finish = route('work-orders.finish', $work->id);
        $this->post($finish, ['good' => 1000, 'rejected' => 20, 'completed_on' => '2026-12-11'])->assertSessionHasErrors('qc_notes');
        $this->post($finish, ['good' => 1000, 'rejected' => 100, 'completed_on' => '2026-12-11', 'qc_notes' => 'Cetak miring'])
            ->assertSessionHasErrors('good');
        $this->post($finish, ['good' => 1000, 'rejected' => 20, 'completed_on' => '2026-12-11', 'qc_notes' => 'Cetak miring', 'continue_to_delivery' => 1])
            ->assertRedirect(route('deliveries.index', ['order' => $order->id]));
        $this->assertDatabaseHas('work_orders', ['id' => $work->id, 'status' => 'ready', 'issued' => 1020, 'good' => 1000, 'rejected' => 20]);
        $this->assertSame(30, (int) DB::table('stock_balances')->where('product_id', $this->product)
            ->where('location_id', DB::table('locations')->where('code', 'raw')->value('id'))->value('on_hand'));

        $this->get(route('deliveries.show', $delivery->id))->assertOk()->assertDontSee('Isi hasil QC');
        $this->post(route('deliveries.dispatch', $delivery->id))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('deliveries', ['id' => $delivery->id, 'status' => 'draft']);
    }

    public function test_a_work_order_waiting_for_its_design_says_why_the_result_cannot_be_filled_yet(): void
    {
        $order = $this->confirmedOrder();
        $line = DB::table('sales_order_items')->first();
        $this->post(route('work-orders.store', $order->id), [
            'sales_order_item_id' => $line->id, 'assigned_to' => $this->owner->id, 'target_quantity' => 100, 'requires_design' => 1,
        ])->assertSessionHasNoErrors();
        $work = DB::table('work_orders')->first();
        $this->get(route('work-orders.show', $work->id))->assertOk()->assertSee('Hasil produksi bisa diisi setelah desain terbaru disetujui')
            ->assertDontSee(route('work-orders.finish', $work->id), false);
    }

    public function test_the_add_item_form_fills_the_product_price_and_keeps_a_changed_price(): void
    {
        $order = $this->confirmedOrder();
        $page = $this->get(route('sales-orders.show', $order->id))->assertOk();
        $page->assertSee('data-price="1000"', false)->assertSee('data-item-price', false)->assertSee('Harga per satuan (Rp)');

        $this->post(route('sales-orders.items.store', $order->id), [
            'version' => DB::table('sales_orders')->where('id', $order->id)->value('version'), 'reason' => 'Tambah',
            'items' => [['product_id' => $this->product, 'units' => 10, 'unit' => 'pcs', 'unit_price' => 850]],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $order->id, 'quantity' => 10, 'unit_price' => 850]);
    }

    public function test_invoices_are_listed_by_their_running_number_newest_first(): void
    {
        $order = $this->confirmedOrder();
        foreach ([['INV/2026/00131', '2026-12-10'], ['INV/2027/00133', '2026-12-01'], ['INV/2026/00132', '2026-12-11']] as [$number, $date]) {
            DB::table('invoices')->insert(['number' => $number, 'sales_order_id' => $order->id, 'customer_id' => $this->customer,
                'actor_id' => $this->owner->id, 'issue_date' => $date, 'due_date' => $date, 'description' => 'Tes',
                'status' => 'posted', 'total' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->get(route('invoices.index'))->assertOk()->assertSeeInOrder(['INV/2027/00133', 'INV/2026/00132', 'INV/2026/00131']);
    }
}
