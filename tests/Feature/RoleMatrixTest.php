<?php

namespace Tests\Feature;

use App\Domain\Erp\Billing;
use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivery_can_be_dispatched_before_invoice_or_payment(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        $owner = User::factory()->create(['role' => 'owner']);
        $admin = User::factory()->create(['role' => 'admin']);
        $sales = User::factory()->create(['role' => 'sales']);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $customer = $documents->create('customers', ['name' => 'Customer kredit admin', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-KREDIT-ADMIN', 'type' => 'raw', 'sale_price' => 1000]);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [['product_id' => $product, 'units' => 1]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $item = DB::table('sales_order_items')->first();
        $this->post(route('deliveries.store', $order->id), [
            'request_key' => (string) Str::uuid(), 'dispatch_on' => Documents::today(),
            'courier' => 'Kurir uji', 'delivery_cost' => 0,
            'items' => [['sales_order_item_id' => $item->id, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $delivery = DB::table('deliveries')->first();
        DB::table('stock_balances')->where('product_id', $product)
            ->where('location_id', DB::table('locations')->where('code', 'raw')->value('id'))
            ->update(['on_hand' => 1, 'value' => 500]);

        $this->actingAs($sales)->withSession(['erp_session_version' => $sales->session_version]);
        $this->get(route('sales-orders.show', $order->id))->assertOk()->assertDontSee('Setujui kredit order');
        $this->post(route('sales-orders.credit', $order->id), ['reason' => 'Tidak berwenang'])->assertForbidden();

        $this->actingAs($admin)->withSession(['erp_session_version' => $admin->session_version]);
        $this->get(route('sales-orders.show', $order->id))->assertOk()->assertDontSee('Setujui kredit order');
        $this->assertDatabaseMissing('invoices', ['sales_order_id' => $order->id]);
        $this->post(route('deliveries.dispatch', $delivery->id), ['lid_from_warehouse' => 1])->assertRedirect();
        $this->assertDatabaseHas('deliveries', ['id' => $delivery->id, 'status' => 'dispatched']);
    }

    public function test_admin_can_post_invoice_but_sales_cannot(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        $admin = User::factory()->create(['role' => 'admin']);
        $sales = User::factory()->create(['role' => 'sales']);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $customer = $documents->create('customers', ['name' => 'Customer invoice admin', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-INVOICE-ADMIN', 'type' => 'raw', 'sale_price' => 1000]);
        $this->actingAs($admin)->withSession(['erp_session_version' => $admin->session_version]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [['product_id' => $product, 'units' => 10]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->value('id');
        $this->post(route('sales-orders.confirm', $order))->assertRedirect();
        // Admins issue invoices at once from the order; a draft left from before can still be posted from its page.
        $invoice = app(Billing::class)->createInvoice(['sales_order_id' => $order, 'description' => 'Cup', 'issue_date' => '2026-12-11',
            'due_date' => '2026-12-21', 'total' => 10000], $admin->id);

        $this->actingAs($sales)->withSession(['erp_session_version' => $sales->session_version]);
        $this->get(route('invoices.show', $invoice))->assertForbidden();
        $this->post(route('invoices.post', $invoice))->assertForbidden();

        $this->actingAs($admin)->withSession(['erp_session_version' => $admin->session_version]);
        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee('Posting invoice</button>', false);
        $this->post(route('invoices.post', $invoice))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'status' => 'posted']);
    }

    public function test_owner_can_grant_and_revoke_cost_for_admin_without_granting_profit(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $admin = User::factory()->create(['role' => 'admin']);
        $settings = route('settings.users.update', $admin);
        $account = ['role' => 'admin', 'active' => true];

        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->get(route('finance.dashboard'))->assertOk()->assertSee('Pemasukan bersih')->assertDontSee('Laba bersih periode')->assertDontSee('Saldo kas sampai tanggal akhir');
        $this->get(route('reports.show', 'income'))->assertForbidden();
        $this->post(route('reports.export', 'income'))->assertForbidden();
        $this->get(route('settings.users'))->assertOk()->assertDontSee('Akses harga modal');
        $this->get(route('settings.audit'))->assertForbidden();
        $this->put($settings, $account + ['view_cost' => true])->assertForbidden();
        $this->get(route('inventory.index'))->assertRedirect(route('master.index', 'products'));

        $this->actingAs($owner);
        $this->get(route('settings.users'))->assertOk()->assertDontSee('Akses per role')->assertDontSee('Backup dan impor')->assertSee('Akses harga modal');
        $this->get('/settings/system')->assertNotFound();
        $this->put($settings, $account + ['view_cost' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($admin->refresh())->withSession(['erp_session_version' => $admin->session_version]);
        $this->get(route('inventory.index'))->assertRedirect(route('master.index', 'products'));
        $this->get(route('reports.show', 'income'))->assertForbidden();

        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $this->put($settings, $account + ['view_cost' => false])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($admin->refresh())->withSession(['erp_session_version' => $admin->session_version]);
        $this->get(route('master.index', 'products'))->assertOk()->assertDontSee('Valuasi');
    }

    public function test_owner_can_grant_cash_flow_and_journal_access_to_admin_from_users_page(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $admin = User::factory()->create(['role' => 'admin']);
        $settings = route('settings.users.update', $admin);
        $account = ['role' => 'admin', 'active' => true];

        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->get(route('reports.show', 'cash'))->assertForbidden();
        $this->get(route('accounting.journals'))->assertForbidden();

        $this->actingAs($owner);
        $this->get(route('settings.users'))->assertOk()->assertSee('Akses arus kas &amp; jurnal', false);
        $this->put($settings, $account + ['view_ledger' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('user_permissions', ['user_id' => $admin->id, 'permission' => 'finance.view_ledger']);
        $this->assertDatabaseMissing('user_permissions', ['user_id' => $admin->id, 'permission' => 'finance.view_cost']);

        $this->actingAs($admin->refresh())->withSession(['erp_session_version' => $admin->session_version]);
        $this->get(route('reports.show', 'cash'))->assertOk()->assertSee('Arus kas eksternal');
        $this->get(route('accounting.journals'))->assertOk();
        $this->get(route('reports.show', 'income'))->assertForbidden();

        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $this->put($settings, $account + ['view_ledger' => false])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($admin->refresh())->withSession(['erp_session_version' => $admin->session_version]);
        $this->get(route('reports.show', 'cash'))->assertForbidden();
    }

    public function test_owner_can_grant_finance_posting_and_account_management_to_admin_from_users_page(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $admin = User::factory()->create(['role' => 'admin']);
        $settings = route('settings.users.update', $admin);
        $account = ['role' => 'admin', 'active' => true];

        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->get(route('accounting.operations'))->assertForbidden();
        $this->get(route('payments.index'))->assertForbidden();
        $this->get(route('accounting.settings'))->assertForbidden();
        $this->get(route('settings.users'))->assertOk()->assertDontSee('Posting keuangan');

        $this->actingAs($owner);
        $this->get(route('settings.users'))->assertOk()->assertSee('Posting keuangan')->assertSee('Kelola rekening &amp; periode', false);
        $this->put($settings, $account + ['post_finance' => true, 'manage_accounts' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('user_permissions', ['user_id' => $admin->id, 'permission' => 'finance.post']);
        $this->assertDatabaseHas('user_permissions', ['user_id' => $admin->id, 'permission' => 'finance.manage_accounts']);

        $this->actingAs($admin->refresh())->withSession(['erp_session_version' => $admin->session_version]);
        $this->get(route('accounting.operations'))->assertOk();
        $this->get(route('payments.index'))->assertOk();
        $this->get(route('accounting.settings'))->assertOk();
        $this->post(route('accounting.accounts'), ['code' => 'BANK-ADMIN', 'name' => 'Bank admin'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('accounts', ['code' => 'BANK-ADMIN', 'is_cash' => true]);
        $this->get(route('accounting.journals'))->assertOk();

        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $this->put($settings, $account + ['post_finance' => false, 'manage_accounts' => false])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($admin->refresh())->withSession(['erp_session_version' => $admin->session_version]);
        $this->get(route('accounting.operations'))->assertForbidden();
        $this->get(route('accounting.settings'))->assertForbidden();
    }

    public function test_production_reads_every_confirmed_order_without_changing_it(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $production = User::factory()->create(['role' => 'production']);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer produksi', 'address' => 'Alamat produksi']);
        $product = $documents->create('products', ['name' => 'Cup tugas', 'sku' => 'CUP-TUGAS', 'type' => 'raw', 'sale_price' => 123456]);
        $other = $documents->create('products', ['name' => 'Cup lain', 'sku' => 'CUP-LAIN', 'type' => 'raw', 'sale_price' => 12345]);
        $ink = $documents->create('products', ['name' => 'Tinta tugas', 'sku' => 'TINTA-TUGAS', 'type' => 'consumable', 'sale_price' => 0]);
        $orderData = ['customer_id' => $customer, 'order_date' => Documents::today()];
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $this->post(route('sales-orders.store'), $orderData + ['items' => [
            ['product_id' => $product, 'units' => 1], ['product_id' => $other, 'units' => 1],
        ]])->assertSessionHasNoErrors();
        $assigned = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $assigned->id))->assertRedirect();
        $item = DB::table('sales_order_items')->where('product_id', $product)->value('id');
        $this->post(route('work-orders.store', $assigned->id), [
            'sales_order_item_id' => $item, 'assigned_to' => $production->id, 'target_quantity' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $work = DB::table('work_orders')->first();
        $this->post(route('work-orders.materials', $work->id), ['product_id' => $ink, 'planned' => 1])->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('sales-orders.store'), $orderData + ['items' => [['product_id' => $other, 'units' => 1]]])->assertSessionHasNoErrors();
        $unassigned = DB::table('sales_orders')->latest('id')->first();

        $this->actingAs($production);
        $this->get(route('sales-orders.index'))->assertOk()->assertSee($assigned->number)->assertDontSee($unassigned->number)->assertDontSee('Buat order');
        // Confirmed orders reach production on their own, every line of them; prices stay hidden.
        $this->get(route('sales-orders.show', $assigned->id))->assertOk()->assertSee('CUP-TUGAS')->assertSee('CUP-LAIN')->assertDontSee('Rp123.456');
        $this->get(route('sales-orders.show', $unassigned->id))->assertForbidden();
        $this->get(route('sales-orders.edit', $assigned->id))->assertForbidden();
        $this->get(route('inventory.index'))->assertOk()->assertSee('CUP-TUGAS')->assertSee('TINTA-TUGAS')->assertDontSee('Valuasi');
        // The work order is read only: production taps Dikerjakan and Selesai, nothing else.
        $this->get(route('work-orders.show', $work->id))->assertOk()->assertSee('Detail order')->assertSee('Customer produksi')
            ->assertDontSee('Unggah desain')->assertDontSee('Selesaikan produksi')->assertDontSee('Ubah work order');
        $this->post(route('work-orders.start', $work->id))->assertForbidden();
        $this->put(route('work-orders.update', $work->id), ['target_quantity' => 2])->assertForbidden();
        $this->post(route('work-orders.stage', $work->id), ['stage' => 'produksi'])->assertRedirect();
        $this->assertDatabaseHas('work_orders', ['id' => $work->id, 'stage' => 'produksi']);
        foreach (['quotations.index', 'invoices.index', 'purchase-orders.index', 'deliveries.index', 'inventory.movements', 'finance.dashboard'] as $route) {
            $this->get(route($route))->assertForbidden();
        }
    }
}
