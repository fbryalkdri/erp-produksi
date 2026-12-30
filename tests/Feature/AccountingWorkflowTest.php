<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class AccountingWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_transfer_reconciliation_and_expense_reports_are_balanced_and_permissioned(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        $owner = User::factory()->create();
        $owner->forceFill(['role' => 'owner'])->save();
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $source = $documents->create('accounts', ['code' => 'cash-test', 'name' => 'Kas uji', 'type' => 'asset', 'is_cash' => true]);
        $destination = $documents->create('accounts', ['code' => 'bank-test', 'name' => 'Bank uji', 'type' => 'asset', 'is_cash' => true]);
        $transfer = ['request_key' => (string) Str::uuid(), 'from_account_id' => $source, 'to_account_id' => $destination, 'transfer_on' => '2026-12-09', 'amount' => 75000];
        $this->post(route('accounting.transfer'), $transfer)->assertRedirect();
        $this->post(route('accounting.transfer'), $transfer)->assertRedirect();
        $this->assertDatabaseCount('cash_transfers', 1);
        $cash = $this->get(route('reports.show', ['report' => 'cash', 'from' => '2026-12-01', 'to' => '2026-12-31']));
        $cash->assertOk()->assertDontSee('cash_transfers')->assertSee('Tidak ada data pada periode ini.');

        $this->post(route('expenses.store'), [
            'category' => 'Operasional', 'description' => 'Biaya uji', 'expense_on' => '2026-12-09', 'amount' => 12000,
        ])->assertSessionHasNoErrors();
        $expense = DB::table('expenses')->first();
        $this->post(route('expenses.approve', $expense->id))->assertRedirect();
        $this->assertDatabaseHas('expenses', ['id' => $expense->id, 'status' => 'payable', 'paid_on' => null]);
        $this->post(route('expenses.pay', $expense->id), ['account_id' => $source, 'paid_on' => '2026-12-10'])->assertRedirect();
        $this->get(route('reports.show', 'cash'))->assertOk()->assertSee('Rp12.000');

        $statement = ['account_id' => $source, 'statement_on' => '2026-12-10', 'external_reference' => 'UJI-1', 'description' => 'Debit test', 'amount' => -12000];
        $this->post(route('bank-statements.store'), $statement)->assertRedirect();
        $csv = "external_reference,statement_on,description,amount\nUJI-1,2026-12-10,Debit test,-12000\nUJI-2,2026-12-11,Kredit test,75000\n";
        $this->post(route('bank-statements.import'), [
            'account_id' => $source, 'statement' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('bank_statement_lines', 2);
        $bank = DB::table('bank_statement_lines')->first();
        $line = DB::table('journal_lines')->where(['account_id' => $source, 'credit' => 12000])->first();
        $this->post(route('bank-statements.match', $bank->id), ['journal_line_id' => $line->id, 'amount' => 12000])->assertRedirect();
        $this->assertDatabaseHas('bank_matches', ['bank_statement_line_id' => $bank->id, 'amount' => 12000]);
        $this->get(route('accounting.operations'))->assertOk()->assertSee('Cocok');
        $this->assertDatabaseCount('journal_entries', 3);
        $this->assertSame(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));

        $this->get(route('finance.dashboard'))->assertOk()->assertSee('Laba bersih operasional')->assertSee('Transaksi Desember 2026');
        $this->get(route('reports.show', 'income'))->assertOk()->assertSee('Laba bersih periode')->assertSee('−Rp12.000');
        $this->post(route('reports.export', 'income'))->assertDownload('income.csv');
        $this->get(route('reports.show', 'trial'))->assertOk()->assertSee('Saldo debit net');
        $this->get(route('reports.show', 'balance'))->assertOk()->assertSee('Laba terakumulasi dalam ekuitas');
        $this->get(route('reports.show', 'ar'))->assertOk();
        $this->get(route('reports.show', 'ap'))->assertOk();

        $download = $this->post(route('reports.export', 'cash'), ['format' => 'xlsx'])->assertDownload('cash.xlsx');
        $archive = new ZipArchive;
        $path = $download->baseResponse->getFile()->getPathname();
        try {
            $this->assertTrue($archive->open($path));
            $this->assertStringContainsString('<v>12000</v>', $archive->getFromName('xl/worksheets/sheet1.xml'));
            $archive->close();
        } finally {
            unlink($path);
        }
    }
}
