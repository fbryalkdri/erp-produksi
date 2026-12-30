<?php

namespace Tests\Feature;

use App\Domain\Erp\Accounting;
use App\Domain\Erp\Documents;
use App\Domain\Erp\Purchasing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class OwnerAdminCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_manages_basic_users_without_gaining_owner_permissions(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);

        $this->get(route('settings.users'))->assertOk()->assertSee('Tambah pengguna')->assertDontSee('Akses harga modal');
        $this->post(route('settings.users.store'), ['name' => 'Admin lain', 'email' => 'other-admin@example.test',
            'password' => 'password-123456', 'role' => 'admin'])->assertSessionHasErrors('role');
        $this->post(route('settings.users.store'), ['name' => 'Sales baru', 'email' => 'new-sales@example.test',
            'password' => 'password-123456', 'role' => 'sales'])->assertSessionHasNoErrors();
        $sales = User::query()->where('email', 'new-sales@example.test')->firstOrFail();
        $this->put(route('settings.users.update', $sales), ['name' => 'Sales baru', 'email' => 'updated-sales@example.test',
            'role' => 'production', 'active' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['id' => $sales->id, 'email' => 'updated-sales@example.test', 'role' => 'production']);
        $this->put(route('settings.users.update', $sales), ['role' => 'admin', 'active' => 1, 'view_cost' => 1])->assertSessionHasErrors('role');
        $this->put(route('settings.users.update', $owner), ['role' => 'sales', 'active' => 0])->assertForbidden();
        $this->delete(route('settings.users.destroy', $owner))->assertForbidden();
        $this->delete(route('settings.users.destroy', $admin))->assertForbidden();
        $this->get(route('settings.users'))->assertDontSee('Hapus pengguna');
        $this->get(route('odoo-import.index'))->assertForbidden();
        $this->get(route('dashboard'))->assertDontSee('Impor data');
        $this->delete(route('settings.users.destroy', $sales))->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $sales->id]);
        $this->put(route('settings.users.update', $sales), ['role' => 'production', 'active' => 0])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['id' => $sales->id, 'active' => 0]);
        $this->assertDatabaseMissing('user_permissions', ['user_id' => $admin->id, 'permission' => 'finance.view_cost']);
    }

    public function test_owner_and_admin_can_remove_unlinked_leads_and_draft_quotes(): void
    {
        foreach (['owner', 'admin'] as $role) {
            $actor = User::factory()->create(['role' => $role]);
            $this->actingAs($actor)->withSession(['erp_session_version' => 0]);
            $this->post(route('master.store', 'leads'), ['name' => 'Prospek '.$role, 'status' => 'contact', 'estimated_value' => 0])->assertSessionHasNoErrors();
            $lead = DB::table('leads')->where('name', 'Prospek '.$role)->first();
            $this->post(route('leads.follow-up', $lead->id), ['description' => 'Hubungi lagi'])->assertSessionHasNoErrors();
            $activity = DB::table('lead_activities')->where('lead_id', $lead->id)->first();
            $this->put(route('leads.follow-up.update', [$lead->id, $activity->id]),
                ['description' => 'Hubungi besok', 'follow_up_on' => Documents::today()])->assertSessionHasNoErrors();
            $this->assertDatabaseHas('lead_activities', ['id' => $activity->id, 'description' => 'Hubungi besok']);
            $this->get(route('master.edit', ['leads', $lead->id]))->assertOk()->assertSee('Hapus prospek');
            $this->delete(route('master.destroy', ['leads', $lead->id]))->assertRedirect();
            $this->assertDatabaseMissing('leads', ['id' => $lead->id]);

            $documents = app(Documents::class);
            $product = $documents->create('products', ['name' => 'Jasa '.$role, 'sku' => 'JASA-'.strtoupper($role),
                'type' => 'service', 'sale_price' => 1000]);
            $this->post(route('products.conversion', $product), ['unit' => 'dus', 'pcs_per_unit' => 12])->assertRedirect();
            $this->delete(route('products.conversion.destroy', [$product, 'dus']))->assertRedirect();
            $this->assertDatabaseMissing('product_unit_conversions', ['product_id' => $product, 'unit' => 'dus']);
            $customer = $documents->create('customers', ['name' => 'Customer '.$role, 'address' => 'Alamat']);
            $input = ['customer_id' => $customer, 'issue_date' => Documents::today(), 'valid_until' => Documents::today(),
                'items' => [['product_id' => $product, 'unit' => 'pcs', 'units' => 1]]];
            $this->post(route('quotations.store'), $input)->assertSessionHasNoErrors();
            $quote = DB::table('quotations')->latest('id')->first();
            $this->get(route('quotations.show', $quote->id))->assertOk()->assertSee(route('quotations.destroy', $quote->id));
            $this->delete(route('quotations.destroy', $quote->id))->assertRedirect();
            $this->assertDatabaseMissing('quotations', ['id' => $quote->id]);
            $this->post(route('quotations.store'), $input)->assertSessionHasNoErrors();
            $sent = DB::table('quotations')->latest('id')->first();
            $this->post(route('quotations.action', [$sent->id, 'send']))->assertRedirect();
            $this->delete(route('quotations.destroy', $sent->id))->assertConflict();
        }
    }

    public function test_admin_edits_draft_po_and_removes_only_draft_purchase_documents(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $vendor = $documents->create('vendors', ['name' => 'Vendor CRUD']);
        $product = $documents->create('products', ['name' => 'Bahan', 'sku' => 'BAHAN-CRUD', 'type' => 'raw', 'sale_price' => 0]);
        $warehouse = DB::table('warehouses')->where('code', 'MAIN')->value('id');
        $data = ['vendor_id' => $vendor, 'warehouse_id' => $warehouse, 'order_date' => Documents::today(),
            'items' => [['product_id' => $product, 'unit' => 'pcs', 'units' => 2, 'unit_price' => 1000]]];

        app(Purchasing::class)->createOrder($data, $admin->id);
        $order = DB::table('purchase_orders')->latest('id')->first();
        $this->get(route('purchase-orders.show', $order->id))->assertOk()->assertSee('Simpan perubahan');
        $changed = $data;
        $changed['items'][0]['units'] = 3;
        $changed['items'][0]['unit_price'] = 1200;
        $this->put(route('purchase-orders.update', $order->id), $changed)
            ->assertRedirect(route('purchase-orders.show', $order->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'total' => 3600]);
        DB::table('products')->where('id', $product)->update(['active' => false]);
        $this->put(route('purchase-orders.update', $order->id), $changed)->assertSessionHasNoErrors();
        DB::table('products')->where('id', $product)->update(['active' => true]);
        $this->delete(route('purchase-orders.destroy', $order->id))->assertRedirect();
        $this->assertDatabaseMissing('purchase_orders', ['id' => $order->id]);

        app(Purchasing::class)->createOrder($data, $admin->id);
        $ordered = DB::table('purchase_orders')->latest('id')->first();
        $this->post(route('purchase-orders.order', $ordered->id))->assertRedirect();
        $this->get(route('purchase-orders.show', $ordered->id))->assertOk()->assertSee('Simpan perubahan');
        $line = DB::table('purchase_order_items')->where('purchase_order_id', $ordered->id)->first();
        $this->post(route('purchase-orders.receipt', $ordered->id), ['request_key' => (string) Str::uuid(),
            'receipt_date' => Documents::today(), 'items' => [['purchase_order_item_id' => $line->id, 'good' => 1, 'damaged' => 0]]])->assertSessionHasNoErrors();
        $receipt = DB::table('goods_receipts')->latest('id')->first();
        $this->put(route('goods-receipts.update', $receipt->id), ['receipt_date' => Documents::today(),
            'items' => [['purchase_order_item_id' => $line->id, 'good' => 2, 'damaged' => 0]]])
            ->assertRedirect(route('purchase-orders.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('goods_receipt_items', ['goods_receipt_id' => $receipt->id, 'good' => 2]);
        $this->delete(route('goods-receipts.destroy', $receipt->id))->assertRedirect();
        $this->assertDatabaseMissing('goods_receipts', ['id' => $receipt->id]);
        $this->post(route('purchase-orders.bill', $ordered->id), ['vendor_reference' => 'BILL-CRUD', 'issue_date' => Documents::today(),
            'due_date' => Documents::today(), 'items' => [['purchase_order_item_id' => $line->id, 'quantity' => 1]]])->assertSessionHasNoErrors();
        $bill = DB::table('supplier_bills')->latest('id')->first();
        $this->put(route('supplier-bills.update', $bill->id), ['vendor_reference' => 'BILL-CRUD-EDIT',
            'issue_date' => Documents::today(), 'due_date' => Documents::today(),
            'items' => [['purchase_order_item_id' => $line->id, 'quantity' => 2]]])
            ->assertRedirect(route('purchase-orders.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('supplier_bills', ['id' => $bill->id, 'vendor_reference' => 'BILL-CRUD-EDIT', 'total' => 2000]);
        $this->delete(route('supplier-bills.destroy', $bill->id))->assertRedirect();
        $this->assertDatabaseMissing('supplier_bills', ['id' => $bill->id]);
        $this->put(route('purchase-orders.update', $ordered->id), $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->delete(route('purchase-orders.destroy', $ordered->id))->assertRedirect(route('purchase-orders.index'));
        $this->assertDatabaseMissing('purchase_orders', ['id' => $ordered->id]);
    }

    public function test_owner_removes_only_draft_invoice_and_expense(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer invoice', 'address' => 'Alamat']);
        $product = $documents->create('products', ['name' => 'Jasa', 'sku' => 'JASA-INV', 'type' => 'service', 'sale_price' => 10000]);
        $this->post(route('sales-orders.store'), ['customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [['product_id' => $product, 'unit' => 'pcs', 'units' => 1]]])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        // A locked month keeps the new invoice a draft instead of posting it straight away.
        DB::table('fiscal_periods')->insert(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'locked' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('invoices.store', $order->id), ['issue_date' => Documents::today(), 'due_date' => Documents::today(),
            'description' => 'Jasa', 'total' => 10000])->assertSessionHasNoErrors();
        $invoice = DB::table('invoices')->first();
        $this->get(route('invoices.show', $invoice->id))->assertOk()->assertSee(route('invoices.destroy', $invoice->id));
        $this->put(route('invoices.update', $invoice->id), ['issue_date' => Documents::today(), 'due_date' => Documents::today(),
            'description' => 'Jasa diperbarui', 'total' => 9000,
            'items' => [['description' => 'Jasa diperbarui', 'quantity' => 1, 'unit_price' => 9000]]])
            ->assertRedirect(route('invoices.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'total' => 9000, 'description' => 'Jasa diperbarui']);
        $this->delete(route('invoices.destroy', $invoice->id))->assertRedirect();
        $this->assertDatabaseMissing('invoices', ['id' => $invoice->id]);

        $expense = app(Accounting::class)->expense(['category' => 'Operasional', 'description' => 'Biaya uji',
            'expense_on' => Documents::today(), 'amount' => 5000], $owner->id);
        $this->put(route('expenses.update', $expense), ['category' => 'Operasional', 'description' => 'Biaya diperbarui',
            'expense_on' => Documents::today(), 'amount' => 6000])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('expenses', ['id' => $expense, 'amount' => 6000]);
        $this->delete(route('expenses.destroy', $expense))->assertRedirect();
        $this->assertDatabaseMissing('expenses', ['id' => $expense]);
        $posted = app(Accounting::class)->expense(['category' => 'Operasional', 'description' => 'Biaya lain',
            'expense_on' => Documents::today(), 'amount' => 5000], $owner->id);
        DB::table('expenses')->where('id', $posted)->update(['status' => 'payable']);
        $this->delete(route('expenses.destroy', $posted))->assertConflict();
    }

    public function test_owner_can_edit_only_unmatched_bank_statement_and_delete_only_draft_stock_count(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $account = $documents->create('accounts', ['code' => 'cash-crud', 'name' => 'Kas CRUD', 'type' => 'asset', 'is_cash' => true]);
        $statement = ['account_id' => $account, 'statement_on' => Documents::today(),
            'external_reference' => 'CRUD-BANK-1', 'description' => 'Mutasi awal', 'amount' => 5000];
        $this->post(route('bank-statements.store'), $statement)->assertSessionHasNoErrors();
        $bank = DB::table('bank_statement_lines')->first();
        $this->get(route('accounting.operations'))->assertOk()->assertSee(route('bank-statements.update', $bank->id));
        $updated = $statement;
        $updated['description'] = 'Mutasi diperbarui';
        $updated['amount'] = 6000;
        $this->put(route('bank-statements.update', $bank->id), $updated)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('bank_statement_lines', ['id' => $bank->id, 'description' => 'Mutasi diperbarui', 'amount' => 6000]);
        $this->delete(route('bank-statements.destroy', $bank->id))->assertRedirect();
        $this->assertDatabaseMissing('bank_statement_lines', ['id' => $bank->id]);

        $product = $documents->create('products', ['name' => 'Bahan opname CRUD', 'sku' => 'COUNT-CRUD',
            'type' => 'raw', 'sale_price' => 0]);
        $this->post(route('stock-counts.store'), ['product_id' => $product])->assertSessionHasNoErrors();
        $count = DB::table('stock_counts')->latest('id')->first();
        $this->get(route('stock-counts.index'))->assertOk()->assertSee(route('stock-counts.destroy', $count->id));
        $this->delete(route('stock-counts.destroy', $count->id))->assertRedirect();
        $this->assertDatabaseMissing('stock_counts', ['id' => $count->id]);
        $this->post(route('stock-counts.store'), ['product_id' => $product])->assertSessionHasNoErrors();
        $submitted = DB::table('stock_counts')->latest('id')->first();
        $this->post(route('stock-counts.submit', $submitted->id), ['actual' => 0, 'reason' => 'Hasil opname'])->assertRedirect();
        $this->delete(route('stock-counts.destroy', $submitted->id))->assertConflict();
    }

    public function test_owner_can_edit_and_delete_unused_cash_account_only(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $this->post(route('accounting.accounts'), ['code' => 'cash-unused', 'name' => 'Kas belum dipakai'])->assertSessionHasNoErrors();
        $account = DB::table('accounts')->where('code', 'cash-unused')->first();
        $this->get(route('accounting.settings'))->assertOk()->assertSee(route('accounting.accounts.destroy', $account->id));
        $this->put(route('accounting.accounts.update', $account->id), ['name' => 'Kas cadangan'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('accounts', ['id' => $account->id, 'name' => 'Kas cadangan']);
        $this->delete(route('accounting.accounts.destroy', $account->id))->assertRedirect();
        $this->assertDatabaseMissing('accounts', ['id' => $account->id]);
        $systemAccount = DB::table('accounts')->where('code', 'ar')->first();
        $this->put(route('accounting.accounts.update', $systemAccount->id), ['name' => 'Ubah'])->assertConflict();
        $this->delete(route('accounting.accounts.destroy', $systemAccount->id))->assertConflict();
    }

    public function test_admin_edits_and_deletes_only_unstarted_work_and_draft_delivery(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer fulfillment', 'address' => 'Alamat']);
        $product = $documents->create('products', ['name' => 'Cup fulfillment', 'sku' => 'CUP-FUL',
            'type' => 'raw', 'sale_price' => 1000]);
        $this->post(route('sales-orders.store'), ['customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [['product_id' => $product, 'unit' => 'pcs', 'units' => 5]]])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $item = DB::table('sales_order_items')->where('sales_order_id', $order->id)->first();

        $this->post(route('work-orders.store', $order->id), ['sales_order_item_id' => $item->id,
            'assigned_to' => $admin->id, 'target_quantity' => 2])->assertSessionHasNoErrors();
        $work = DB::table('work_orders')->first();
        $this->get(route('work-orders.show', $work->id))->assertOk()->assertSee(route('work-orders.update', $work->id));
        $this->put(route('work-orders.update', $work->id), ['assigned_to' => $admin->id,
            'target_quantity' => 3, 'target_on' => Documents::today(), 'notes' => 'Prioritas'])
            ->assertRedirect(route('work-orders.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('work_orders', ['id' => $work->id, 'target_quantity' => 3]);
        $this->post(route('work-orders.designs.store', $work->id), [
            'design' => UploadedFile::fake()->createWithContent('design.pdf', "%PDF-1.4\n"),
        ])->assertSessionHasNoErrors();
        $designPath = DB::table('design_versions')->where('work_order_id', $work->id)->value('file_path');
        Storage::disk('local')->assertExists($designPath);
        $this->delete(route('work-orders.destroy', $work->id))->assertRedirect();
        $this->assertDatabaseMissing('work_orders', ['id' => $work->id]);
        Storage::disk('local')->assertMissing($designPath);
        $this->post(route('work-orders.store', $order->id), ['sales_order_item_id' => $item->id,
            'assigned_to' => $admin->id, 'target_quantity' => 2])->assertSessionHasNoErrors();
        $started = DB::table('work_orders')->latest('id')->first();
        DB::table('work_orders')->where('id', $started->id)->update(['status' => 'in_progress', 'started_at' => now()]);
        $this->delete(route('work-orders.destroy', $started->id))->assertConflict();

        $deliveryData = ['request_key' => (string) Str::uuid(), 'dispatch_on' => Documents::today(),
            'courier' => 'Kurir awal', 'delivery_cost' => 0,
            'items' => [['sales_order_item_id' => $item->id, 'quantity' => 1]]];
        $this->post(route('deliveries.store', $order->id), $deliveryData)->assertSessionHasNoErrors();
        $delivery = DB::table('deliveries')->first();
        $this->get(route('deliveries.show', $delivery->id))->assertOk()->assertSee(route('deliveries.update', $delivery->id));
        $changed = $deliveryData;
        $changed['courier'] = 'Kurir baru';
        $changed['items'][0]['quantity'] = 2;
        unset($changed['request_key']);
        $this->put(route('deliveries.update', $delivery->id), $changed)
            ->assertRedirect(route('deliveries.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('deliveries', ['id' => $delivery->id, 'courier' => 'Kurir baru']);
        $this->assertDatabaseHas('delivery_items', ['delivery_id' => $delivery->id, 'quantity' => 2]);
        $this->delete(route('deliveries.destroy', $delivery->id))->assertRedirect();
        $this->assertDatabaseMissing('deliveries', ['id' => $delivery->id]);
        $deliveryData['request_key'] = (string) Str::uuid();
        $this->post(route('deliveries.store', $order->id), $deliveryData)->assertSessionHasNoErrors();
        $dispatched = DB::table('deliveries')->latest('id')->first();
        DB::table('deliveries')->where('id', $dispatched->id)->update(['status' => 'dispatched']);
        $this->delete(route('deliveries.destroy', $dispatched->id))->assertConflict();
    }

    public function test_owner_edits_only_draft_payment(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer pembayaran']);
        $account = $documents->create('accounts', ['code' => 'cash-payment', 'name' => 'Kas pembayaran',
            'type' => 'asset', 'is_cash' => true]);
        $this->post(route('payments.store'), ['request_key' => (string) Str::uuid(), 'customer_id' => $customer,
            'account_id' => $account, 'actual_paid_on' => Documents::today(), 'method' => 'cash', 'amount' => 5000])
            ->assertSessionHasNoErrors();
        $payment = DB::table('payments')->first();
        $this->get(route('payments.show', $payment->id))->assertOk()->assertSee(route('payments.update', $payment->id));
        $data = ['account_id' => $account, 'actual_paid_on' => Documents::today(), 'method' => 'transfer', 'amount' => 6000];
        $this->put(route('payments.update', $payment->id), $data)
            ->assertRedirect(route('payments.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'method' => 'transfer', 'amount' => 6000]);
        $this->post(route('payments.action', [$payment->id, 'verify']))->assertRedirect();
        $this->put(route('payments.update', $payment->id), $data)->assertConflict();
    }
}
