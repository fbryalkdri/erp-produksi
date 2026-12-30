<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentExpenseAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_delete_verified_unallocated_payment_and_its_proof(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer uji', 'address' => 'Alamat uji']);
        $account = $documents->create('accounts', ['code' => 'cash-delete', 'name' => 'Kas uji', 'type' => 'asset', 'is_cash' => true]);

        $this->post(route('payments.store'), [
            'customer_id' => $customer, 'account_id' => $account, 'actual_paid_on' => '2026-12-10',
            'method' => 'transfer', 'request_key' => (string) Str::uuid(), 'amount' => 5000,
            'proof' => UploadedFile::fake()->create('bukti.png', 1, 'image/png'),
        ])->assertSessionHasNoErrors();
        $payment = DB::table('payments')->first();
        Storage::disk('local')->assertExists($payment->proof_path);

        $this->post(route('payments.action', [$payment->id, 'verify']))->assertRedirect();
        $this->get(route('payments.show', $payment->id))->assertSee('Hapus pembayaran');
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => $admin->session_version]);
        $this->delete(route('payments.destroy', $payment->id))->assertForbidden();
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $this->delete(route('payments.destroy', $payment->id))->assertRedirect(route('payments.index'));

        $this->assertDatabaseMissing('payments', ['id' => $payment->id]);
        Storage::disk('local')->assertMissing($payment->proof_path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.delete', 'entity_type' => 'payments', 'entity_id' => $payment->id, 'actor_id' => $owner->id]);
    }

    public function test_posted_payment_cannot_be_deleted(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer uji', 'address' => 'Alamat uji']);
        $account = $documents->create('accounts', ['code' => 'cash-posted', 'name' => 'Kas uji', 'type' => 'asset', 'is_cash' => true]);
        $payment = $documents->create('payments', [
            'number' => 'PAY/2026/12/99999', 'request_key' => (string) Str::uuid(),
            'customer_id' => $customer, 'account_id' => $account, 'actor_id' => $owner->id,
            'actual_paid_on' => '2026-12-10', 'method' => 'transfer', 'status' => 'posted', 'amount' => 5000,
        ]);

        $this->get(route('payments.show', $payment))->assertDontSee('Hapus pembayaran');
        $this->delete(route('payments.destroy', $payment))->assertStatus(409);
        $this->assertDatabaseHas('payments', ['id' => $payment]);
    }

    public function test_existing_payment_and_expense_can_receive_private_proof_files(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer uji', 'address' => 'Alamat uji']);
        $account = $documents->create('accounts', ['code' => 'cash-proof', 'name' => 'Kas bukti', 'type' => 'asset', 'is_cash' => true]);
        $this->post(route('payments.store'), [
            'customer_id' => $customer, 'account_id' => $account, 'actual_paid_on' => '2026-12-10',
            'method' => 'transfer', 'request_key' => (string) Str::uuid(), 'amount' => 100000,
        ])->assertSessionHasNoErrors();
        $payment = DB::table('payments')->first();
        $this->post(route('expenses.store'), [
            'category' => 'Operasional', 'description' => 'Nota pemasok',
            'expense_on' => '2026-12-10', 'amount' => 25000,
        ])->assertSessionHasNoErrors();
        $expense = DB::table('expenses')->first();

        $this->post(route('payments.proof.store', $payment->id), [
            'proof' => UploadedFile::fake()->create('transfer.png', 1, 'image/png'),
        ])->assertRedirect();
        $paymentPath = DB::table('payments')->where('id', $payment->id)->value('proof_path');
        Storage::disk('local')->assertExists($paymentPath);
        $this->get(route('payments.proof', $payment->id))->assertDownload();

        $this->post(route('expenses.proof.store', $expense->id), [
            'proof' => UploadedFile::fake()->create('nota.png', 1, 'image/png'),
        ])->assertRedirect();
        $expensePath = DB::table('expenses')->where('id', $expense->id)->value('proof_path');
        Storage::disk('local')->assertExists($expensePath);
        $this->get(route('expenses.proof', $expense->id))->assertDownload();

        $production = User::factory()->create(['role' => 'production']);
        $this->actingAs($production)->withSession(['erp_session_version' => $production->session_version]);
        $this->get(route('payments.proof', $payment->id))->assertForbidden();
        $this->get(route('expenses.proof', $expense->id))->assertForbidden();
    }
}
