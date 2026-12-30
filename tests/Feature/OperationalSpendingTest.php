<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OperationalSpendingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $vendor;

    private int $cup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(10, 0));
        $this->owner = User::factory()->create(['role' => 'owner', 'name' => 'Arga']);
        $this->actingAs($this->owner)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $this->vendor = $documents->create('vendors', ['name' => 'Pabrik Cup Jaya']);
        $this->cup = $documents->create('products', ['name' => 'Cup PP Datar 14 oz', 'sku' => 'CUP-14', 'type' => 'raw', 'sale_price' => 500]);
    }

    public function test_spending_moves_from_ordered_to_shipped_to_done_and_adds_stock_and_a_bill(): void
    {
        $this->get(route('purchase-orders.create'))->assertOk()->assertDontSee('name="buyer_id"', false)->assertSee('Cup PP Datar 14 oz')->assertDontSee('CUP-14');
        $this->post(route('purchase-orders.store'), [
            'vendor_id' => $this->vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-17',
            'items' => [['product_id' => $this->cup, 'unit' => 'pcs', 'units' => 1000, 'unit_price' => 300]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $order = DB::table('purchase_orders')->first();
        $this->assertSame('P00001', $order->number);
        $this->assertSame('ordered', $order->status);
        $this->assertSame($this->owner->id, $order->buyer_id);
        $this->get(route('purchase-orders.index'))->assertOk()->assertSee('P00001')->assertSee('Pabrik Cup Jaya')
            ->assertSee('Arga')->assertSee('Rp300.000')->assertSee('Dipesan');

        $this->get(route('purchase-orders.edit', $order->id))->assertRedirect(route('purchase-orders.show', $order->id));
        $this->get(route('purchase-orders.show', $order->id))->assertOk()->assertSee('Simpan perubahan')->assertSee('name="items[0][product_id]"', false)
            ->assertDontSee('Repeat order')->assertDontSee(route('purchase-orders.repeat', $order->id))->assertSee('Hapus');
        $this->put(route('purchase-orders.update', $order->id), [
            'vendor_id' => $this->vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-17', 'buyer_id' => $this->owner->id,
            'items' => [['product_id' => $this->cup, 'unit' => 'pcs', 'units' => 1000, 'unit_price' => 300]],
        ])->assertRedirect(route('purchase-orders.show', $order->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'number' => 'P00001', 'status' => 'ordered']);
        $this->post(route('purchase-orders.ship', $order->id))->assertRedirect();
        $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'status' => 'shipped', 'shipped_on' => '2026-12-17']);
        $this->get(route('purchase-orders.index', ['stage' => 'dikirim']))->assertSee('P00001');

        $this->post(route('purchase-orders.complete', $order->id), ['received_on' => '2026-12-17'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'status' => 'received']);
        $this->assertSame(1000, (int) DB::table('stock_balances')->where('product_id', $this->cup)->sum('on_hand'));
        $this->post(route('stock.receipt.confirm', DB::table('goods_receipts')->where('purchase_order_id', $order->id)->value('id')))->assertSessionHasNoErrors();
        $this->get(route('master.edit', ['products', $this->cup]))->assertOk()->assertSee('value="1000"', false);
        $bill = DB::table('supplier_bills')->first();
        $this->assertSame('BILL/26-12-01', $bill->number);
        $this->assertSame('posted', $bill->status);
        $this->assertSame(300000, $bill->total);
        $this->assertSame('P00001', $bill->vendor_reference);
        $this->get(route('purchase-orders.show', $order->id))->assertOk()->assertSee('BILL/26-12-01')->assertSee('Selesai')
            ->assertDontSee('name="items[0][product_id]"', false)->assertDontSee('name="buyer_id"', false)->assertDontSee('Repeat order');
        $this->put(route('purchase-orders.update', $order->id), ['buyer_id' => $this->owner->id, 'notes' => 'Datang lengkap'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'notes' => 'Datang lengkap', 'status' => 'received', 'total' => 300000]);

        $this->get(route('general-bills.index'))->assertOk()->assertSee('BILL/26-12-01')->assertSee('Baru');
        $cash = app(Documents::class)->create('accounts', ['code' => 'bank-test', 'name' => 'Bank uji', 'type' => 'asset', 'is_cash' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('general-bills.pay', $bill->id), ['account_id' => $cash, 'actual_paid_on' => '2026-12-17', 'method' => 'transfer'])
            ->assertForbidden();
        $this->actingAs($this->owner)->post(route('general-bills.pay', $bill->id), ['account_id' => $cash, 'actual_paid_on' => '2026-12-17', 'method' => 'transfer'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('supplier_bills', ['id' => $bill->id, 'paid_amount' => 300000]);
        $this->assertDatabaseHas('payments', ['vendor_id' => $this->vendor, 'amount' => 300000, 'status' => 'posted']);
        $this->get(route('general-bills.index', ['stage' => 'selesai']))->assertSee('BILL/26-12-01');
        $this->get(route('general-bills.index', ['stage' => 'baru']))->assertDontSee('BILL/26-12-01');

        $this->delete(route('purchase-orders.destroy', $order->id))->assertRedirect()->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('purchase_orders', ['id' => $order->id]);
        $this->post(route('purchase-orders.repeat', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $repeat = DB::table('purchase_orders')->latest('id')->first();
        $this->assertSame('P00002', $repeat->number);
        $this->assertSame('ordered', $repeat->status);
        $this->assertSame(300000, $repeat->total);
        $this->post(route('purchase-orders.bulk'), ['action' => 'repeat', 'ids' => [$order->id, $repeat->id]])->assertRedirect();
        $this->assertSame(['P00001', 'P00002', 'P00003', 'P00004'], DB::table('purchase_orders')->orderBy('id')->pluck('number')->all());
    }

    public function test_purchase_tracks_arrival_shows_stock_and_is_paid_on_its_own_page(): void
    {
        DB::table('user_permissions')->insert(['user_id' => $this->owner->id, 'permission' => 'finance.view_profit']);
        $this->get(route('purchase-orders.create'))->assertOk()->assertSee('name="expected_on"', false)->assertSee('Cup PP Datar 14 oz (stok 0 pcs)');
        $this->post(route('purchase-orders.store'), [
            'vendor_id' => $this->vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-10', 'expected_on' => '2026-12-15',
            'items' => [['product_id' => $this->cup, 'unit' => 'pcs', 'units' => 1000, 'unit_price' => 300]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('purchase_orders')->first();
        $this->assertSame('2026-12-15', $order->expected_on);
        $this->get(route('purchase-orders.index'))->assertOk()->assertSee('Terlambat')->assertSee('Datang 15/12/2026');
        $this->get(route('purchase-orders.show', $order->id))->assertOk()->assertSee('Perkiraan datang 15/12/2026, sudah lewat.');
        $this->get(route('finance.dashboard', ['tab' => 'hpp']))->assertOk()->assertSeeInOrder(['HPP / modal', 'Rp0']);

        $this->post(route('purchase-orders.complete', $order->id), ['received_on' => '2026-12-17'])->assertSessionHasNoErrors();
        $this->assertSame(1000, (int) DB::table('stock_balances')->where('product_id', $this->cup)->sum('on_hand'));
        $this->get(route('purchase-orders.index'))->assertOk()->assertDontSee('Terlambat');
        $this->post(route('stock.receipt.confirm', DB::table('goods_receipts')->where('purchase_order_id', $order->id)->value('id')))->assertSessionHasNoErrors();
        $this->get(route('purchase-orders.create'))->assertOk()->assertSee('Cup PP Datar 14 oz (stok 1.000 pcs)');
        $bill = DB::table('supplier_bills')->where('purchase_order_id', $order->id)->value('id');
        $cash = app(Documents::class)->create('accounts', ['code' => 'bank-test', 'name' => 'Bank uji', 'type' => 'asset', 'is_cash' => true]);
        $this->get(route('purchase-orders.show', $order->id))->assertOk()->assertSee('Belum dibayar')
            ->assertSee(route('general-bills.pay', $bill), false)->assertSee('Bayar Rp300.000');
        $this->get(route('finance.dashboard', ['tab' => 'hpp']))->assertOk()->assertSeeInOrder(['HPP / modal', 'Rp0']);

        $this->post(route('general-bills.pay', $bill), ['account_id' => $cash, 'actual_paid_on' => '2026-12-17', 'method' => 'transfer', 'return_to' => 'purchase'])
            ->assertRedirect(route('purchase-orders.show', $order->id).'#tagihan')->assertSessionHasNoErrors();
        $this->get(route('purchase-orders.show', $order->id))->assertOk()->assertSee('Lunas')->assertDontSee('Bayar Rp300.000');
        $this->get(route('finance.dashboard', ['tab' => 'hpp']))->assertOk()->assertSeeInOrder(['HPP / modal', 'Rp300.000'])
            ->assertSeeInOrder(['P00001', 'Lunas']);
    }

    public function test_other_bills_start_new_and_can_be_repeated(): void
    {
        $electricity = DB::table('accounts')->where('code', 'operating_expense')->value('id');
        $this->get(route('general-bills.create'))->assertOk()->assertSee('Catat tagihan');
        $this->post(route('general-bills.store'), [
            'vendor_id' => $this->vendor, 'issue_date' => '2026-12-17',
            'lines' => [['account_id' => $electricity, 'description' => 'Listrik Desember', 'amount' => 450000]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $bill = DB::table('supplier_bills')->first();
        $this->assertSame('BILL/26-12-01', $bill->number);
        $this->assertSame('posted', $bill->status);
        $this->assertSame('2026-12-17', $bill->due_date);
        $this->get(route('general-bills.show', $bill->id))->assertOk()->assertSee('Listrik Desember')->assertSee('Bayar & selesai');

        $this->post(route('general-bills.repeat', $bill->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('general-bills.bulk'), ['action' => 'repeat', 'ids' => [$bill->id]])->assertRedirect();
        $this->assertSame(['BILL/26-12-01', 'BILL/26-12-02', 'BILL/26-12-03'], DB::table('supplier_bills')->orderBy('id')->pluck('number')->all());
        $this->assertSame(3, DB::table('supplier_bills')->where(['status' => 'posted', 'total' => 450000])->count());
        $this->get(route('general-bills.index', ['q' => 'listrik']))->assertOk()->assertSee('BILL/26-12-03');

        $this->get(route('general-bills.show', $bill->id))->assertDontSee('Repeat order')->assertSee('Batalkan tagihan')->assertDontSee('>Hapus<', false);
        $last = DB::table('supplier_bills')->where('number', 'BILL/26-12-03')->value('id');
        // An issued bill is never removed: deleting it is refused, cancelling keeps it marked Batal.
        $this->actingAs($this->owner)->from(route('general-bills.show', $last))->delete(route('general-bills.destroy', $last))->assertSessionHasErrors('delete');
        $this->actingAs(User::factory()->create(['role' => 'admin']))->post(route('general-bills.cancel', $last), ['reason' => 'Salah input'])->assertForbidden();
        $this->actingAs($this->owner)->post(route('general-bills.cancel', $last), ['reason' => 'Salah input'])->assertRedirect(route('general-bills.show', $last));
        $this->assertDatabaseHas('supplier_bills', ['id' => $last, 'status' => 'cancelled']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'general_bill.cancel', 'entity_id' => $last, 'reason' => 'Salah input']);
        $this->get(route('general-bills.show', $last))->assertSee('Membatalkan tagihan')->assertSee('Salah input');
        $entries = DB::table('journal_entries')->where(['source_type' => 'supplier_bills', 'source_id' => $last])->pluck('id');
        $this->assertCount(2, $entries);
        $this->assertSame(0, (int) DB::table('journal_lines')->whereIn('journal_entry_id', $entries)->where('account_id', DB::table('accounts')->where('code', 'ap')->value('id'))
            ->selectRaw('sum(debit) - sum(credit) as net')->value('net'));
    }

    public function test_menu_groups_order_and_accounting_pages(): void
    {
        $page = $this->get(route('sales-orders.index'))->assertOk();
        $page->assertSee('Akuntansi')->assertSee('Biaya Operasional')->assertDontSee('Pengeluaran Operasional')->assertSee('Tagihan')->assertSee(route('invoices.index'), false)
            ->assertDontSee('>Penawaran<', false)->assertDontSee('Ringkasan keuangan')->assertDontSee('Biaya &amp; bank', false)
            ->assertDontSee('Keuangan</summary>', false);
        $this->get(route('invoices.index', ['paid' => 'belum']))->assertOk()->assertSee('Belum dibayar');
    }

    public function test_finished_spending_is_cancelled_by_reversal_and_never_deleted(): void
    {
        $this->post(route('purchase-orders.store'), [
            'vendor_id' => $this->vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-17',
            'items' => [['product_id' => $this->cup, 'unit' => 'pcs', 'units' => 1000, 'unit_price' => 300]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('purchase_orders')->first();
        $this->post(route('purchase-orders.complete', $order->id), ['received_on' => '2026-12-17'])->assertSessionHasNoErrors();
        $this->assertSame(1000, (int) DB::table('stock_balances')->where('product_id', $this->cup)->sum('on_hand'));

        $this->get(route('purchase-orders.show', $order->id))->assertOk()->assertDontSee('secara permanen')
            ->assertSee(route('purchase-orders.cancel', $order->id), false);
        $this->delete(route('purchase-orders.destroy', $order->id))->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'status' => 'received']);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post(route('purchase-orders.cancel', $order->id), ['reason' => 'Salah input'])->assertForbidden();
        $this->actingAs($this->owner)->post(route('purchase-orders.cancel', $order->id), ['reason' => 'Salah input'])
            ->assertRedirect(route('purchase-orders.show', $order->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('supplier_bills', ['purchase_order_id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('goods_receipts', ['purchase_order_id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'purchase.cancel', 'entity_id' => $order->id]);
        $this->delete(route('purchase-orders.destroy', $order->id))->assertSessionHasErrors('delete');
        $this->get(route('purchase-orders.show', $order->id))->assertOk()->assertSee('Batal');
        $this->assertSame(0, (int) DB::table('stock_balances')->where('product_id', $this->cup)->sum('on_hand'));
        $this->assertSame(0, (int) DB::table('stock_balances')->where('product_id', $this->cup)->sum('value'));
        $balances = DB::table('journal_lines')->selectRaw('account_id, sum(debit) - sum(credit) as net')->groupBy('account_id')->pluck('net')->map(fn ($net): int => (int) $net)->unique()->values()->all();
        $this->assertSame([0], $balances);

        $this->post(route('purchase-orders.store'), [
            'vendor_id' => $this->vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'order_date' => '2026-12-17',
            'items' => [['product_id' => $this->cup, 'unit' => 'pcs', 'units' => 10, 'unit_price' => 300]],
        ])->assertSessionHasNoErrors();
        $draft = DB::table('purchase_orders')->latest('id')->first();
        $this->actingAs($admin)->delete(route('purchase-orders.destroy', $draft->id))->assertRedirect(route('purchase-orders.index'));
        $this->assertDatabaseMissing('purchase_orders', ['id' => $draft->id]);
    }
}
