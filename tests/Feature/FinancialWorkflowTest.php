<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Domain\Erp\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class FinancialWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private int $cash;

    private function signInOwner(): User
    {
        $owner = User::factory()->create();
        $owner->forceFill(['role' => 'owner'])->save();
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $this->cash = app(Documents::class)->create('accounts', ['code' => 'cash-test', 'name' => 'Kas uji', 'type' => 'asset', 'is_cash' => true]);
        app(Documents::class)->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);

        return $owner;
    }

    public function test_invoice_payment_and_reversal_update_only_actual_cash_and_open_balances(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        $this->signInOwner();
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer uji', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP', 'type' => 'raw', 'sale_price' => 1000]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => '2026-12-01', 'items' => [['product_id' => $product, 'units' => 1000]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $this->post(route('invoices.store', $order->id), [
            'description' => 'Cup uji', 'issue_date' => '2026-12-08', 'due_date' => '2026-12-10', 'total' => 1000000,
        ])->assertSessionHasNoErrors();
        $invoice = DB::table('invoices')->first();
        $this->post(route('invoices.post', $invoice->id))->assertRedirect();
        $this->assertSame(0, $this->cashBalance());
        $this->get(route('invoices.show', $invoice->id))->assertOk()->assertSee('Lewat jatuh tempo');
        $pdf = $this->post(route('invoices.pdf', $invoice->id))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        foreach (['Faktur '.$invoice->number, 'Tanggal Jatuh Tempo', '10/12/2026', 'Rp 1.000.000,00', 'Komunikasi Pembayaran', config('erp.documents.payment_account'), config('erp.documents.terms')[0], 'Halaman 1 / 1'] as $expected) {
            $this->assertStringContainsString($expected, $pdf);
        }
        $this->assertStringNotContainsStringIgnoringCase('odoo', $pdf);

        $payment = $this->pay($customer, $invoice->id, 300000, '2026-12-10');
        $this->assertStringContainsString('Sisa tagihan', $this->post(route('invoices.pdf', $invoice->id))->getContent());
        $this->assertSame(300000, $this->cashBalance());
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'paid_amount' => 300000, 'paid_on' => null]);
        $this->post(route('payments.action', [$payment, 'post']))->assertRedirect();
        $this->assertSame(300000, $this->cashBalance());

        $last = $this->pay($customer, $invoice->id, 700000, '2026-12-11');
        $this->assertSame(1000000, $this->cashBalance());
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'paid_amount' => 1000000, 'paid_on' => '2026-12-11']);
        $this->get(route('invoices.show', $invoice->id))->assertDontSee('<span class="status bad">Lewat jatuh tempo</span>', false);
        $this->post(route('payments.action', [$last, 'reverse']), ['date' => '2026-12-11', 'reason' => 'Koreksi pembayaran'])->assertRedirect();
        $this->assertSame(300000, $this->cashBalance());
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'paid_amount' => 300000, 'paid_on' => null]);
        $this->assertDatabaseHas('payment_status_history', ['invoice_id' => $invoice->id, 'status' => 'paid', 'was_late' => true]);
        $this->assertDatabaseHas('journal_entries', ['source_type' => 'payments', 'source_id' => $last, 'event' => 'reverse', 'reason' => 'Koreksi pembayaran']);
        $this->assertSame(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));
    }

    public function test_partial_receipt_and_bill_before_receipt_do_not_move_cash(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        $this->signInOwner();
        $documents = app(Documents::class);
        $vendor = $documents->create('vendors', ['name' => 'Vendor uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP', 'type' => 'raw', 'sale_price' => 1200]);
        $warehouse = DB::table('warehouses')->value('id');
        $this->post(route('purchase-orders.store'), [
            'vendor_id' => $vendor, 'warehouse_id' => $warehouse, 'order_date' => '2026-12-01',
            'items' => [['product_id' => $product, 'units' => 1000, 'unit_price' => 1000]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('purchase_orders')->first();
        $item = DB::table('purchase_order_items')->first();
        $this->post(route('purchase-orders.order', $order->id))->assertRedirect();
        $this->post(route('purchase-orders.bill', $order->id), [
            'vendor_reference' => 'REF-UJI', 'issue_date' => '2026-12-02', 'due_date' => '2026-12-20',
            'items' => [['purchase_order_item_id' => $item->id, 'quantity' => 600]],
        ])->assertSessionHasNoErrors();
        $bill = DB::table('supplier_bills')->first();
        $this->post(route('supplier-bills.post', $bill->id))->assertRedirect();
        $this->assertSame(0, $this->cashBalance());
        $this->post(route('purchase-orders.receipt', $order->id), [
            'receipt_date' => '2026-12-05', 'request_key' => (string) Str::uuid(),
            'items' => [['purchase_order_item_id' => $item->id, 'good' => 600, 'damaged' => 0]],
        ])->assertSessionHasNoErrors();
        $receipt = DB::table('goods_receipts')->first();
        $this->post(route('goods-receipts.post', $receipt->id))->assertRedirect();
        $this->post(route('goods-receipts.post', $receipt->id))->assertRedirect();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'on_hand' => 600, 'value' => 600000]);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('purchase_order_items', ['id' => $item->id, 'received' => 600, 'quantity' => 1000]);
        $this->get(route('master.index', 'products'))->assertOk()->assertSee('600 pcs');
        $this->assertSame(0, $this->cashBalance());
        $this->assertSame(0, $this->accountBalance(DB::table('accounts')->where('code', 'purchase_clearing')->value('id')));

        $key = (string) Str::uuid();
        $this->post(route('payments.store'), [
            'vendor_id' => $vendor, 'account_id' => $this->cash, 'actual_paid_on' => '2026-12-10',
            'method' => 'transfer', 'request_key' => $key, 'amount' => 150000,
            'allocations' => [['supplier_bill_id' => $bill->id, 'amount' => 150000]],
        ])->assertSessionHasNoErrors();
        $payment = DB::table('payments')->where('request_key', $key)->value('id');
        $this->post(route('payments.action', [$payment, 'verify']))->assertRedirect();
        $this->post(route('payments.action', [$payment, 'post']))->assertRedirect();
        $this->assertSame(-150000, $this->cashBalance());
        $this->assertDatabaseHas('supplier_bills', ['id' => $bill->id, 'paid_amount' => 150000]);
        $receiptLine = DB::table('goods_receipt_items')->where('goods_receipt_id', $receipt->id)->value('id');
        $return = ['goods_receipt_item_id' => $receiptLine, 'quantity' => 100, 'returned_on' => '2026-12-11', 'reason' => 'Pengembalian uji', 'request_key' => (string) Str::uuid()];
        $this->post(route('goods-receipts.return', $receipt->id), $return)->assertRedirect();
        $this->post(route('goods-receipts.return', $receipt->id), $return)->assertRedirect();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'on_hand' => 500, 'value' => 500000]);
        $this->assertDatabaseCount('purchase_returns', 1);
        $this->assertSame(100000, $this->accountBalance(DB::table('accounts')->where('code', 'vendor_credit')->value('id')));
        $this->assertSame(-150000, $this->cashBalance());
        $returnId = DB::table('purchase_returns')->value('id');
        $credit = ['supplier_bill_id' => $bill->id, 'amount' => 100000, 'allocated_on' => '2026-12-11', 'reason' => 'Kredit vendor diterima', 'request_key' => (string) Str::uuid()];
        $owner = $this->app['auth']->user();
        $admin = User::factory()->create(['role' => 'admin']);
        DB::table('user_permissions')->insert(['user_id' => $admin->id, 'permission' => 'finance.post']);
        $this->actingAs($admin)->post(route('purchase-returns.credit', $returnId), $credit)->assertForbidden();
        $this->actingAs($owner);
        $this->get(route('purchase-orders.show', $order->id))->assertOk()->assertSee('Kredit vendor tersedia');
        $this->post(route('purchase-returns.credit', $returnId), $credit)->assertRedirect();
        $this->post(route('purchase-returns.credit', $returnId), $credit)->assertRedirect();
        $this->assertDatabaseHas('supplier_bills', ['id' => $bill->id, 'credited_amount' => 100000]);
        $this->assertDatabaseCount('supplier_credit_allocations', 1);
        $this->assertSame(0, $this->accountBalance(DB::table('accounts')->where('code', 'vendor_credit')->value('id')));
        $this->assertSame(-150000, $this->cashBalance());
    }

    public function test_stock_count_requires_a_fresh_snapshot_and_posting_is_idempotent(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        $actor = $this->signInOwner();
        $documents = app(Documents::class);
        $product = $documents->create('products', ['name' => 'Bahan opname', 'sku' => 'CUP-COUNT', 'type' => 'raw', 'sale_price' => 0]);
        $location = DB::table('locations')->where('code', 'raw')->value('id');
        $balance = DB::table('stock_balances')->insertGetId(['product_id' => $product, 'location_id' => $location, 'on_hand' => 100, 'value' => 10000]);
        $this->post(route('stock-counts.store'), ['product_id' => $product])->assertRedirect();
        $old = DB::table('stock_counts')->latest('id')->value('id');
        $this->post(route('stock-counts.submit', $old), ['actual' => 90, 'reason' => 'Hitung uji'])->assertRedirect();
        DB::transaction(fn () => app(Stock::class)->movement($balance, 5, 500, 0, [
            'actor_id' => $actor->id, 'source_type' => 'test_fixture', 'source_id' => 1, 'source_line_id' => 1,
            'event' => 'receipt_test', 'effective_on' => '2026-12-11',
        ]));
        $this->post(route('stock-counts.post', $old), ['date' => '2026-12-11'])->assertConflict();

        $this->post(route('stock-counts.store'), ['product_id' => $product])->assertRedirect();
        $fresh = DB::table('stock_counts')->latest('id')->value('id');
        $this->post(route('stock-counts.submit', $fresh), ['actual' => 95, 'reason' => 'Rekonsiliasi hasil hitung'])->assertRedirect();
        $this->post(route('stock-counts.post', $fresh), ['date' => '2026-12-11'])->assertRedirect();
        $this->post(route('stock-counts.post', $fresh), ['date' => '2026-12-11'])->assertRedirect();
        $this->assertDatabaseHas('stock_balances', ['id' => $balance, 'on_hand' => 95, 'value' => 9500]);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->get(route('inventory.movements'))->assertOk()->assertSee('Opname')->assertSee('Perubahan nilai');
    }

    public function test_locked_period_rejects_backdated_post_and_sales_cannot_access_finance(): void
    {
        $owner = $this->signInOwner();
        $period = DB::table('fiscal_periods')->value('id');
        $this->post(route('accounting.periods.lock', $period), ['reason' => 'Periode ditutup'])->assertRedirect();
        $customer = app(Documents::class)->create('customers', ['name' => 'Customer uji']);
        $payment = app(Documents::class)->create('payments', [
            'number' => 'PAY-UJI', 'customer_id' => $customer, 'account_id' => $this->cash,
            'actor_id' => $owner->id, 'verified_by' => $owner->id, 'actual_paid_on' => '2026-12-01',
            'method' => 'cash', 'status' => 'verified', 'request_key' => (string) Str::uuid(), 'amount' => 100,
        ]);
        $this->post(route('payments.action', [$payment, 'post']))->assertConflict();
        $this->assertDatabaseHas('payments', ['id' => $payment, 'status' => 'verified']);
        $this->assertDatabaseCount('journal_entries', 0);

        $sales = User::factory()->create();
        $sales->forceFill(['role' => 'sales'])->save();
        $this->actingAs($sales)->get(route('payments.show', $payment))->assertForbidden();
        $this->get(route('accounting.settings'))->assertForbidden();
        $this->get(route('payments.proof', $payment))->assertForbidden();
    }

    public function test_customer_advance_credit_note_and_refund_keep_balances_explicit(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        $this->signInOwner();
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer uang muka', 'address' => 'Alamat tes']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-CREDIT', 'type' => 'raw', 'sale_price' => 1000]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => '2026-12-01', 'items' => [['product_id' => $product, 'units' => 1000]],
        ])->assertRedirect();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $this->post(route('invoices.store', $order->id), [
            'description' => 'Uang muka order', 'total' => 1000000, 'issue_date' => '2026-12-09', 'due_date' => '2026-12-20',
            'copy_order_items' => 1,
        ])->assertSessionHasNoErrors();
        $invoice = DB::table('invoices')->first();
        $this->assertDatabaseHas('invoice_items', ['invoice_id' => $invoice->id, 'quantity' => 1000, 'total' => 1000000]);
        $this->post(route('invoices.post', $invoice->id))->assertRedirect();
        $note = ['credit_on' => '2026-12-10', 'amount' => 100000, 'reason' => 'Koreksi nominal', 'request_key' => (string) Str::uuid()];
        $this->post(route('invoices.credit', $invoice->id), $note)->assertRedirect();
        $this->post(route('invoices.credit', $invoice->id), $note)->assertRedirect();
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'credited_amount' => 100000]);

        $this->post(route('payments.store'), [
            'customer_id' => $customer, 'account_id' => $this->cash, 'actual_paid_on' => '2026-12-10', 'method' => 'transfer',
            'request_key' => (string) Str::uuid(), 'amount' => 1000000,
        ])->assertRedirect();
        $payment = DB::table('payments')->first();
        $this->post(route('payments.action', [$payment->id, 'verify']))->assertRedirect();
        $this->post(route('payments.action', [$payment->id, 'post']))->assertRedirect();
        $this->post(route('payments.allocate', $payment->id), [
            'invoice_id' => $invoice->id, 'amount' => 900000, 'effective_on' => '2026-12-11', 'request_key' => (string) Str::uuid(),
        ])->assertRedirect();
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'paid_amount' => 900000, 'paid_on' => '2026-12-11']);
        $refund = ['refund_on' => '2026-12-11', 'amount' => 100000, 'account_id' => $this->cash, 'reason' => 'Kembalikan selisih', 'request_key' => (string) Str::uuid()];
        $this->post(route('payments.refund', $payment->id), $refund)->assertRedirect();
        $this->post(route('payments.refund', $payment->id), $refund)->assertRedirect();
        $this->assertSame(900000, $this->cashBalance());
        $this->assertDatabaseCount('customer_refunds', 1);
        $this->assertSame(0, $this->accountBalance(DB::table('accounts')->where('code', 'customer_advance')->value('id')));
        $this->assertSame(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));
        $this->get(route('payments.show', $payment->id))->assertOk()->assertSee('Refund uang muka');
    }

    private function pay(int $customer, int $invoice, int $amount, string $date): int
    {
        $key = (string) Str::uuid();
        $request = [
            'customer_id' => $customer, 'account_id' => $this->cash, 'actual_paid_on' => $date,
            'method' => 'transfer', 'request_key' => $key, 'amount' => $amount,
            'allocations' => [['invoice_id' => $invoice, 'amount' => $amount]],
        ];
        $this->post(route('payments.store'), $request)->assertSessionHasNoErrors()->assertRedirect();
        $id = DB::table('payments')->where('request_key', $key)->value('id');
        $this->post(route('payments.store'), $request)->assertRedirect(route('payments.show', $id));
        $this->post(route('payments.action', [$id, 'post']))->assertConflict();
        $this->post(route('payments.action', [$id, 'verify']))->assertRedirect();
        $this->post(route('payments.action', [$id, 'post']))->assertRedirect();

        return $id;
    }

    private function cashBalance(): int
    {
        return $this->accountBalance($this->cash);
    }

    private function accountBalance(int $id): int
    {
        return (int) DB::table('journal_lines')->where('account_id', $id)->selectRaw('COALESCE(SUM(debit - credit), 0) as total')->value('total');
    }
}
