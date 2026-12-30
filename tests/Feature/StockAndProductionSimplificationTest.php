<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StockAndProductionSimplificationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $vendor;

    private int $cup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(10, 0));
        $this->owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($this->owner)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $this->vendor = $documents->create('vendors', ['name' => 'Pabrik Cup Jaya']);
        $this->cup = $documents->create('products', ['name' => 'Cup PP Datar 14 oz', 'sku' => 'CUP-14', 'type' => 'raw', 'sale_price' => 500]);
    }

    private function raw(): object
    {
        return DB::table('stock_balances as balance')->join('locations as location', 'location.id', '=', 'balance.location_id')
            ->where('location.code', 'raw')->where('balance.product_id', $this->cup)
            ->selectRaw('COALESCE(SUM(balance.on_hand), 0) as on_hand, COALESCE(SUM(balance.reserved), 0) as reserved, COALESCE(SUM(balance.value), 0) as value')->first();
    }

    private function save(array $stock): TestResponse
    {
        return $this->put(route('master.update', ['products', $this->cup]), ['name' => 'Cup PP', 'cup_type' => 'Datar', 'size' => '14 oz', 'sale_price' => 500] + $stock);
    }

    public function test_total_and_usable_stock_are_set_on_their_own_and_usable_cannot_pass_the_total(): void
    {
        $this->save(['on_hand' => 100, 'available' => 100])->assertSessionHasNoErrors();
        $this->save(['on_hand' => 100, 'available' => 60])->assertSessionHasNoErrors();
        $this->assertEquals([100, 40], [(int) $this->raw()->on_hand, (int) $this->raw()->reserved]);

        // Changing the total leaves the usable stock as it was.
        $this->save(['on_hand' => 150, 'available' => 60])->assertSessionHasNoErrors();
        $this->assertEquals([150, 90], [(int) $this->raw()->on_hand, (int) $this->raw()->reserved]);

        $this->save(['on_hand' => 150, 'available' => 151])->assertSessionHasErrors('available');
        $this->assertSame(150, (int) $this->raw()->on_hand);

        $this->get(route('master.edit', ['products', $this->cup]))->assertOk()
            ->assertSee('name="available"', false)->assertDontSee('name="reserved"', false)->assertSee('Stok dipesan ke vendor');
    }

    public function test_vendor_goods_wait_for_a_confirmation_before_they_count_and_dipesan_means_ordered_from_the_vendor(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->post(route('purchase-orders.store'), [
            'vendor_id' => $this->vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-17',
            'items' => [['product_id' => $this->cup, 'unit' => 'pcs', 'units' => 1000, 'unit_price' => 300]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('purchase_orders')->first();
        if ($order->status === 'draft') {
            $this->post(route('purchase-orders.order', $order->id))->assertSessionHasNoErrors();
        }

        $this->get(route('master.index', 'products'))->assertOk()->assertSee('Dipesan ke vendor')->assertSee('1.000 pcs');

        $this->post(route('purchase-orders.complete', $order->id), ['received_on' => '2026-12-17'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'konfirmasi'));
        $this->assertSame(0, (int) $this->raw()->on_hand);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $admin->id, 'title' => 'Barang vendor menunggu konfirmasi']);
        $this->assertDatabaseHas('supplier_bills', ['purchase_order_id' => $order->id]);

        $page = $this->get(route('master.index', 'products'))->assertOk()->assertSee('Barang vendor menunggu konfirmasi')->assertSee('1.000 menunggu konfirmasi');
        $receipt = DB::table('goods_receipts')->where('purchase_order_id', $order->id)->value('id');
        $page->assertSee(route('stock.receipt.confirm', $receipt), false);

        $this->post(route('stock.receipt.confirm', $receipt))->assertSessionHasNoErrors();
        $this->assertEquals([1000, 0, 300000], [(int) $this->raw()->on_hand, (int) $this->raw()->reserved, (int) $this->raw()->value]);
        $this->get(route('master.index', 'products'))->assertDontSee('Barang vendor menunggu konfirmasi');
        // A second press changes nothing.
        $this->post(route('stock.receipt.confirm', $receipt))->assertSessionHasNoErrors();
        $this->assertSame(1000, (int) $this->raw()->on_hand);

        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->post(route('stock.receipt.confirm', $receipt))->assertForbidden();
    }

    public function test_cancelling_a_purchase_takes_back_goods_still_waiting_for_confirmation(): void
    {
        $this->post(route('purchase-orders.store'), [
            'vendor_id' => $this->vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-17',
            'items' => [['product_id' => $this->cup, 'unit' => 'pcs', 'units' => 10, 'unit_price' => 300]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('purchase_orders')->first();
        if ($order->status === 'draft') {
            $this->post(route('purchase-orders.order', $order->id));
        }
        $this->post(route('purchase-orders.complete', $order->id), ['received_on' => '2026-12-17'])->assertSessionHasNoErrors();
        $this->post(route('purchase-orders.cancel', $order->id), ['reason' => 'Salah input'])->assertSessionHasNoErrors();
        $this->assertSame(0, (int) DB::table('stock_balances')->where('product_id', $this->cup)->sum('on_hand'));
    }
}
