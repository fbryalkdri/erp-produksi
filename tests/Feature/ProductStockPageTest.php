<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Domain\Erp\Sales;
use App\Domain\Erp\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductStockPageTest extends TestCase
{
    use RefreshDatabase;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 18)->setTime(9, 0));
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $this->product = $documents->create('products', ['name' => 'Lunch Box Polos L', 'sku' => 'LB-L', 'type' => 'raw', 'sale_price' => 1150]);
    }

    public function test_stock_can_be_added_and_reduced_from_the_product_page_but_not_below_what_orders_hold(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->get(route('master.edit', ['products', $this->product]))->assertOk()
            ->assertSee('Jenis cup/lid')->assertSee('Stok dipesan')->assertSee('name="on_hand"', false)->assertDontSee('<select name="active"', false)
            ->assertSee('data-tooltip="Nonaktifkan"', false)->assertSee('data-tooltip="Hapus produk"', false)->assertDontSee('Hapus produk</button>', false);
        $this->put(route('master.update', ['products', $this->product]), ['name' => 'Lunch Box', 'cup_type' => 'Polos', 'size' => 'L', 'sale_price' => 1200, 'on_hand' => 50])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $this->product, 'sale_price' => 1200, 'active' => true]);
        $this->assertSame(50, (int) DB::table('stock_balances')->where('product_id', $this->product)->sum('on_hand'));

        $this->post(route('products.stock', $this->product), ['on_hand' => 500])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(500, (int) DB::table('stock_balances')->where('product_id', $this->product)->sum('on_hand'));
        $this->post(route('products.stock', $this->product), ['on_hand' => 300, 'reason' => 'Hitung ulang gudang'])->assertSessionHasNoErrors();
        $this->assertSame(300, (int) DB::table('stock_balances')->where('product_id', $this->product)->sum('on_hand'));
        $this->assertSame(3, DB::table('stock_counts')->where('status', 'posted')->count());

        $balance = DB::table('stock_balances')->where('product_id', $this->product)->first();
        DB::table('stock_balances')->where('id', $balance->id)->update(['reserved' => 200]);
        $this->post(route('products.stock', $this->product), ['on_hand' => 100])->assertSessionHasErrors('on_hand');
        $this->assertSame(300, (int) DB::table('stock_balances')->where('product_id', $this->product)->sum('on_hand'));
        $this->get(route('master.edit', ['products', $this->product]))->assertSee('name="available" type="number" min="0" max="10000000000" data-stock="available" value="100"', false);

        $this->get(route('master.index', 'products'))->assertOk()->assertSee('Dipesan ke vendor')
            ->assertSee('class="row-menu"', false)->assertSee('Nonaktifkan')->assertDontSee('>Aktifkan<', false)->assertSee('Hapus');
        $this->put(route('master.update', ['products', $this->product]), ['name' => 'Lunch Box', 'cup_type' => 'Polos', 'size' => 'L', 'sale_price' => 1200, 'on_hand' => 100, 'available' => 101])
            ->assertSessionHasErrors('available');
        $page = $this->get(route('sales-orders.index'))->assertOk();
        $page->assertSeeInOrder(['Penjualan', 'Order', 'Produk &amp; stok', 'Customer', 'Vendor', 'Akuntansi'], false)->assertDontSee('Data master');
    }

    public function test_stock_added_to_an_empty_product_is_valued_at_the_last_purchase_price(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $vendor = app(Documents::class)->create('vendors', ['name' => 'Pabrik']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0])->post(route('purchase-orders.store'), [
            'vendor_id' => $vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-18',
            'items' => [['product_id' => $this->product, 'unit' => 'pcs', 'units' => 10, 'unit_price' => 300]],
        ])->assertSessionHasNoErrors();

        app(Stock::class)->setOnHand($this->product, 100, 'Stok awal', $owner->id);
        $this->assertSame(30000, (int) DB::table('stock_balances')->where('product_id', $this->product)->sum('value'));
        $this->assertSame(1, DB::table('journal_entries')->where('source_type', 'stock_counts')->count());
    }

    public function test_total_and_usable_stock_can_be_set_by_hand_and_stay_consistent(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
        $product = ['name' => 'Lunch Box', 'cup_type' => 'Polos', 'size' => 'L', 'sale_price' => 1150];
        $this->get(route('master.edit', ['products', $this->product]))->assertOk()
            ->assertSee('name="available"', false)->assertDontSee('name="reserved"', false)->assertDontSee('Satuan lain');

        $this->put(route('master.update', ['products', $this->product]), $product + ['on_hand' => 500, 'available' => 0, 'reserved' => 500])->assertSessionHasNoErrors();
        $this->assertSame([500, 500], $this->figures());
        $this->put(route('master.update', ['products', $this->product]), $product + ['on_hand' => 500, 'available' => 300, 'reserved' => 200])->assertSessionHasNoErrors();
        $this->assertSame([500, 200], $this->figures());
        $this->put(route('master.update', ['products', $this->product]), $product + ['on_hand' => 800, 'available' => 800, 'reserved' => 0])->assertSessionHasNoErrors();
        $this->assertSame([800, 0], $this->figures());
        $this->put(route('master.update', ['products', $this->product]), $product + ['on_hand' => 100, 'available' => 50, 'reserved' => 50])->assertSessionHasNoErrors();
        $this->assertSame([100, 50], $this->figures());
        $this->put(route('master.update', ['products', $this->product]), $product + ['on_hand' => 100, 'available' => 101])->assertSessionHasErrors('available');
        $this->assertSame([100, 50], $this->figures());
        // Only the total changes: the usable stock stays 50.
        $this->put(route('master.update', ['products', $this->product]), $product + ['on_hand' => 120, 'available' => 50])->assertSessionHasNoErrors();
        $this->assertSame([120, 70], $this->figures());
        $this->get(route('master.index', 'products'))->assertSee('120 pcs')->assertSee('50 pcs');
    }

    public function test_held_stock_lowered_by_hand_frees_order_holds_first_from_the_newest(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $stock = app(Stock::class);
        $stock->setOnHand($this->product, 500, 'awal', $owner->id);
        $balance = DB::table('stock_balances')->where('product_id', $this->product)->first();
        $customer = app(Documents::class)->create('customers', ['name' => 'Toko A', 'address' => 'Alamat uji']);
        $order = app(Sales::class)->create('sales_orders', ['order_date' => Documents::today(), 'customer_id' => $customer,
            'items' => [['product_id' => $this->product, 'units' => 300]]], $owner->id);
        app(Sales::class)->confirmOrder($order, $owner->id);
        $item = DB::table('sales_order_items')->where('sales_order_id', $order)->value('id');
        $this->assertSame([500, 300], $this->figures());

        $stock->setReserved($this->product, 350, $owner->id);
        $this->assertSame([500, 350], $this->figures());
        $stock->setReserved($this->product, 100, $owner->id);
        $this->assertSame([500, 100], $this->figures());
        $this->assertSame(100, (int) DB::table('stock_reservations')->where('sales_order_item_id', $item)->value('held'));
    }

    public function test_a_product_whose_stock_never_moved_can_be_deleted(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
        app(Stock::class)->balance($this->product, app(Stock::class)->location('raw'));
        $this->delete(route('master.destroy', ['products', $this->product]))->assertRedirect(route('master.index', 'products'))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('products', ['id' => $this->product]);
    }

    /** @return array{0: int, 1: int} */
    private function figures(): array
    {
        $row = DB::table('stock_balances')->where('product_id', $this->product)->selectRaw('SUM(on_hand) as on_hand, SUM(reserved) as reserved')->first();

        return [(int) $row->on_hand, (int) $row->reserved];
    }

    public function test_products_are_switched_on_and_off_from_the_list(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))->withSession(['erp_session_version' => 0]);
        $this->patch(route('products.status', $this->product), ['active' => 0])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $this->product, 'active' => false]);
        $this->patch(route('products.status', $this->product), ['active' => 1])->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $this->product, 'active' => true]);
    }
}
