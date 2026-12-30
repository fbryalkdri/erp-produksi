<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OutstandingPaymentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoice_remains_in_payment_until_incoming_bank_transaction_is_matched(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(10, 0));
        $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $customer = $documents->create('customers', ['name' => 'Pelanggan uji', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-BANK-UJI', 'type' => 'raw', 'sale_price' => 1000]);
        $bank = $documents->create('accounts', ['code' => 'bank-incoming-test', 'name' => 'Bank masuk uji', 'type' => 'asset', 'is_cash' => true]);
        $this->put(route('accounting.payment-mode'), ['payment_mode' => 'outstanding'])->assertRedirect();
        $this->post(route('sales-orders.store'), ['customer_id' => $customer, 'order_date' => '2026-12-11',
            'items' => [['product_id' => $product, 'units' => 1000]]])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->value('id');
        $this->post(route('sales-orders.confirm', $order))->assertRedirect();
        $this->post(route('invoices.store', $order), ['description' => 'Cup', 'issue_date' => '2026-12-12',
            'due_date' => '2026-12-21', 'total' => 1000000])->assertSessionHasNoErrors();
        $invoice = DB::table('invoices')->value('id');
        $this->post(route('invoices.post', $invoice))->assertRedirect();
        $this->post(route('payments.store'), [
            'customer_id' => $customer, 'account_id' => $bank, 'actual_paid_on' => '2026-12-12',
            'method' => 'transfer', 'request_key' => (string) Str::uuid(), 'amount' => 1000000,
            'allocations' => [['invoice_id' => $invoice, 'amount' => 1000000]],
        ])->assertSessionHasNoErrors();
        $payment = DB::table('payments')->value('id');
        $this->post(route('payments.action', [$payment, 'verify']))->assertRedirect();
        $this->post(route('payments.action', [$payment, 'post']))->assertRedirect();
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'paid_amount' => 1000000, 'paid_on' => null]);
        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee('Menunggu bank');

        $this->post(route('bank-statements.store'), ['account_id' => $bank, 'external_reference' => 'REF-IN',
            'statement_on' => '2026-12-13', 'description' => 'Masuk dari pelanggan', 'amount' => 1000000])->assertSessionHasNoErrors();
        $statement = DB::table('bank_statement_lines')->value('id');
        $this->post(route('bank-statements.match-payment', $statement), ['payment_id' => $payment, 'amount' => 1000000])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('invoices', ['id' => $invoice, 'paid_amount' => 1000000, 'paid_on' => '2026-12-13']);
        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee('Lunas');
        $this->assertDatabaseHas('payment_status_history', ['invoice_id' => $invoice, 'status' => 'in_payment']);
        $this->assertDatabaseHas('payment_status_history', ['invoice_id' => $invoice, 'status' => 'paid']);
    }

    public function test_transfer_waits_in_clearing_account_until_bank_is_matched_and_can_be_reversed(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(10, 0));
        $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $vendor = $documents->create('vendors', ['name' => 'Vendor uji']);
        $bank = $documents->create('accounts', ['code' => 'bank-clearing-test', 'name' => 'Bank uji', 'type' => 'asset', 'is_cash' => true]);
        $clearing = DB::table('accounts')->where('code', 'outstanding_payments')->value('id');

        $this->put(route('accounting.payment-mode'), ['payment_mode' => 'outstanding'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('payments.store'), [
            'vendor_id' => $vendor, 'account_id' => $bank, 'actual_paid_on' => '2026-12-12',
            'method' => 'transfer', 'request_key' => (string) Str::uuid(), 'amount' => 100000,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $payment = DB::table('payments')->first();
        $this->assertSame('outstanding', $payment->settlement_mode);
        $this->put(route('payments.update', $payment->id), ['account_id' => $bank,
            'actual_paid_on' => '2026-12-12', 'method' => 'cash', 'amount' => 100000])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'settlement_mode' => 'direct']);
        $this->put(route('payments.update', $payment->id), ['account_id' => $bank,
            'actual_paid_on' => '2026-12-12', 'method' => 'transfer', 'amount' => 100000])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'settlement_mode' => 'outstanding']);
        $this->post(route('payments.action', [$payment->id, 'verify']))->assertRedirect();
        $this->post(route('payments.action', [$payment->id, 'post']))->assertRedirect();
        $this->assertDatabaseHas('journal_lines', ['account_id' => $clearing, 'credit' => 100000]);
        $this->assertSame(0, (int) DB::table('journal_lines')->where('account_id', $bank)->sum('credit'));
        $this->get(route('payments.show', $payment->id))->assertOk()->assertSee('Menunggu bank');

        foreach ([['REF-1', -40000], ['REF-2', -60000]] as [$reference, $amount]) {
            $this->post(route('bank-statements.store'), [
                'account_id' => $bank, 'external_reference' => $reference, 'statement_on' => '2026-12-13',
                'description' => 'Debit bank '.$reference, 'amount' => $amount,
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $first = DB::table('bank_statement_lines')->where('external_reference', 'REF-1')->value('id');
        $second = DB::table('bank_statement_lines')->where('external_reference', 'REF-2')->value('id');
        $this->get(route('accounting.operations'))->assertOk()->assertSee($payment->number);
        $this->post(route('bank-statements.match-payment', $first), ['payment_id' => $payment->id, 'amount' => 40000])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(40000, (int) DB::table('journal_lines')->where('account_id', $bank)->sum('credit'));
        $this->assertNull(DB::table('payments')->where('id', $payment->id)->value('bank_reconciled_at'));
        $this->post(route('bank-statements.match-payment', $second), ['payment_id' => $payment->id, 'amount' => 60000])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull(DB::table('payments')->where('id', $payment->id)->value('bank_reconciled_at'));
        $this->assertSame(100000, (int) DB::table('journal_lines')->where('account_id', $bank)->sum('credit'));
        $this->assertSame(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));
        $this->get(route('payments.show', $payment->id))->assertOk()->assertSee('Bank cocok');
        $this->post(route('payments.action', [$payment->id, 'reverse']), ['date' => '2026-12-14', 'reason' => 'Uji'])
            ->assertStatus(409);

        foreach (DB::table('bank_payment_matches')->orderByDesc('id')->pluck('id') as $matchId) {
            $this->post(route('bank-payment-matches.reverse', $matchId), [
                'date' => '2026-12-14', 'reason' => 'Mutasi salah',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertNull(DB::table('payments')->where('id', $payment->id)->value('bank_reconciled_at'));
        $this->assertSame(0, DB::table('bank_matches')->count());
        $this->post(route('payments.action', [$payment->id, 'reverse']), ['date' => '2026-12-14', 'reason' => 'Uji'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'reversed']);
        $this->assertSame(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));
    }
}
