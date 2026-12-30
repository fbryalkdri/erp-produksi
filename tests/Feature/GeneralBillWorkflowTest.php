<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class GeneralBillWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_prive_expense_uses_equity_account_instead_of_operating_expense(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(10, 0));
        $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
        app(Documents::class)->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $this->post(route('expenses.store'), ['category' => 'Prive', 'description' => 'Penarikan pemilik',
            'expense_on' => '2026-12-14', 'amount' => 50000])->assertSessionHasNoErrors();
        $expense = DB::table('expenses')->first();
        $draw = DB::table('accounts')->where('code', 'owner_draw')->value('id');
        $this->assertSame($draw, $expense->expense_account_id);
        $this->post(route('expenses.approve', $expense->id))->assertRedirect();
        $this->assertDatabaseHas('journal_lines', ['account_id' => $draw, 'debit' => 50000]);
        $this->assertSame(0, (int) DB::table('journal_lines')->where('account_id',
            DB::table('accounts')->where('code', 'operating_expense')->value('id'))->sum('debit'));
    }

    public function test_bill_without_po_posts_account_lines_and_uses_existing_vendor_payment_flow(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(10, 0));
        $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $vendor = $documents->create('vendors', ['name' => 'Vendor layanan']);
        $cash = $documents->create('accounts', ['code' => 'cash-general-test', 'name' => 'Bank uji', 'type' => 'asset', 'is_cash' => true]);
        $salary = DB::table('accounts')->where('code', 'salary_expense')->value('id');
        $asset = DB::table('accounts')->where('code', 'fixed_assets')->value('id');
        $draw = DB::table('accounts')->where('code', 'owner_draw')->value('id');
        $this->get(route('general-bills.create'))->assertOk()->assertSee('Catat tagihan');

        $data = ['vendor_id' => $vendor, 'vendor_reference' => 'INV-JASA-001',
            'issue_date' => '2026-12-14', 'due_date' => '2026-12-21',
            'lines' => [
                ['account_id' => $salary, 'description' => 'Gaji', 'amount' => 100000],
                ['account_id' => $asset, 'description' => 'Mesin', 'amount' => 200000],
                ['account_id' => $draw, 'description' => 'Prive pemilik', 'amount' => 50000],
            ]];
        $this->post(route('general-bills.store'), $data)->assertRedirect()->assertSessionHasNoErrors();
        $bill = DB::table('supplier_bills')->first();
        $this->assertNull($bill->purchase_order_id);
        $this->assertSame(350000, $bill->total);
        $this->post(route('general-bills.store'), $data)->assertSessionHasErrors('vendor_reference');
        $this->assertDatabaseCount('supplier_bills', 1);
        $this->get(route('general-bills.show', $bill->id))->assertOk()->assertSee('Prive pemilik');
        $this->post(route('general-bills.post', $bill->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('general-bills.post', $bill->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('supplier_bills', ['id' => $bill->id, 'status' => 'posted']);
        $entry = DB::table('journal_entries')->where(['source_type' => 'supplier_bills', 'source_id' => $bill->id, 'event' => 'post'])->value('id');
        $this->assertNotNull($entry);
        $this->assertSame(350000, (int) DB::table('journal_lines')->where('journal_entry_id', $entry)->sum('debit'));
        $this->assertSame(350000, (int) DB::table('journal_lines')->where('journal_entry_id', $entry)->sum('credit'));
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $entry, 'account_id' => $draw, 'debit' => 50000]);
        $this->assertSame(0, (int) DB::table('journal_lines')->where('account_id', $cash)->sum('debit'));

        $this->post(route('payments.store'), ['vendor_id' => $vendor, 'account_id' => $cash,
            'actual_paid_on' => '2026-12-14', 'method' => 'transfer', 'request_key' => (string) Str::uuid(),
            'amount' => 350000, 'allocations' => [['supplier_bill_id' => $bill->id, 'amount' => 350000]]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $payment = DB::table('payments')->value('id');
        $this->post(route('payments.action', [$payment, 'verify']))->assertRedirect();
        $this->post(route('payments.action', [$payment, 'post']))->assertRedirect();
        $this->assertDatabaseHas('supplier_bills', ['id' => $bill->id, 'paid_amount' => 350000]);
        $this->assertSame(350000, (int) DB::table('journal_lines')->where('account_id', $cash)->sum('credit'));
    }
}
