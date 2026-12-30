<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExpenseFormAndSearchTest extends TestCase
{
    use RefreshDatabase;

    private function signInOwner(): User
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(10, 0));
        $owner = User::factory()->create(['role' => 'owner', 'name' => 'Arga']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        app(Documents::class)->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);

        return $owner;
    }

    public function test_paid_expense_without_vendor_posts_cost_and_cash_out(): void
    {
        $this->signInOwner();
        $cash = app(Documents::class)->create('accounts', ['code' => 'cash-expense-test', 'name' => 'Kas kecil', 'type' => 'asset', 'is_cash' => true]);

        $this->get(route('expenses.create'))->assertOk()->assertSee('Catat pengeluaran')
            ->assertSee('Nama pengeluaran')->assertSee('Dilakukan oleh')->assertDontSee('Pilih vendor');
        $this->post(route('expenses.record'), [
            'expense_on' => '2026-12-15', 'description' => 'Tagihan listrik Desember', 'category' => 'Listrik & air',
            'spent_by' => 'Budi', 'status' => 'paid', 'paid_from' => $cash, 'amount' => 750000,
        ])->assertRedirect(route('purchase-orders.index'))->assertSessionHasNoErrors();

        $expense = DB::table('expenses')->first();
        $this->assertNull($expense->vendor_id);
        $this->assertSame('Budi', $expense->spent_by);
        $this->assertSame('paid', $expense->status);
        $this->assertSame($cash, $expense->account_id);
        $this->assertDatabaseHas('journal_lines', ['account_id' => $cash, 'credit' => 750000]);
        $this->assertDatabaseHas('journal_lines', ['account_id' => DB::table('accounts')->where('code', 'operating_expense')->value('id'), 'debit' => 750000]);
    }

    public function test_paid_expense_requires_cash_account_and_draft_stays_out_of_ledger(): void
    {
        $this->signInOwner();
        $data = ['expense_on' => '2026-12-15', 'description' => 'Internet kantor', 'category' => 'Internet & telepon',
            'spent_by' => 'Arga', 'amount' => 300000];

        $this->post(route('expenses.record'), $data + ['status' => 'paid'])->assertSessionHasErrors('paid_from');
        $this->assertDatabaseCount('expenses', 0);

        $this->post(route('expenses.record'), $data + ['status' => 'draft'])->assertSessionHasNoErrors();
        $this->assertSame('draft', DB::table('expenses')->value('status'));
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_purchase_page_search_finds_products_and_expense_names(): void
    {
        $this->signInOwner();
        $documents = app(Documents::class);
        $vendor = $documents->create('vendors', ['name' => 'Toko Kertas']);
        $warehouse = DB::table('warehouses')->value('id');
        foreach (['Kertas Ivory 310' => 'IVORY', 'Lem Kuning' => 'LEM'] as $name => $sku) {
            $product = $documents->create('products', ['name' => $name, 'sku' => $sku, 'type' => 'raw', 'sale_price' => 0]);
            $this->post(route('purchase-orders.store'), ['vendor_id' => $vendor, 'warehouse_id' => $warehouse, 'order_date' => '2026-12-15',
                'items' => [['product_id' => $product, 'units' => 10, 'unit_price' => 1000]]])->assertSessionHasNoErrors();
        }
        $this->post(route('expenses.record'), ['expense_on' => '2026-12-15', 'description' => 'Tagihan listrik Desember',
            'category' => 'Listrik & air', 'spent_by' => 'Arga', 'status' => 'payable', 'amount' => 500000])->assertSessionHasNoErrors();

        $this->get(route('purchase-orders.index', ['q' => 'ivory']))->assertOk()
            ->assertSee('P00001')->assertDontSee('P00002')->assertSee('Cari nomor, vendor, pembeli, atau barang');
    }

    public function test_topbar_search_follows_the_current_page(): void
    {
        $this->signInOwner();

        $this->get(route('purchase-orders.index'))->assertSee('action="'.route('purchase-orders.index').'"', false);
        $this->get(route('inventory.index'))->assertRedirect(route('master.index', 'products'));
        $this->get(route('master.index', 'products'))->assertSee('Cari nama produk…');
        $this->get(route('work-orders.index', ['q' => 'WO']))->assertOk()->assertSee('Cari work order, produk, atau nomor order…');
        $this->get(route('deliveries.index', ['q' => 'SJ']))->assertOk();
        $this->get(route('payments.index', ['q' => 'PAY']))->assertOk();
        $this->get(route('settings.users', ['q' => 'Arga']))->assertOk()->assertSee('Arga');
        $this->get(route('settings.audit', ['q' => 'login']))->assertOk();
        $this->get(route('accounting.operations', ['q' => 'listrik']))->assertOk();
        $this->get(route('inventory.movements', ['q' => 'kertas']))->assertOk();
    }
}
