<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InvoiceAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_user_can_upload_replace_and_download_a_private_invoice_attachment(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer uji', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-UJI', 'type' => 'raw', 'sale_price' => 1000]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => '2026-12-01',
            'items' => [['product_id' => $product, 'units' => 1000]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $this->post(route('invoices.store', $order->id), [
            'description' => 'Cup uji', 'issue_date' => '2026-12-08',
            'due_date' => '2026-12-20', 'total' => 1000000,
        ])->assertSessionHasNoErrors();
        $invoice = DB::table('invoices')->first();

        $this->post(route('invoices.attachment.store', $invoice->id), [
            'attachment' => UploadedFile::fake()->create('invoice.png', 1, 'image/png'),
        ])->assertRedirect();
        $first = DB::table('invoices')->where('id', $invoice->id)->value('attachment_path');
        Storage::disk('local')->assertExists($first);
        $this->get(route('invoices.attachment.show', $invoice->id))->assertDownload();

        $this->post(route('invoices.attachment.store', $invoice->id), [
            'attachment' => UploadedFile::fake()->create('baru.pdf', 1, 'application/pdf'),
        ])->assertRedirect();
        $second = DB::table('invoices')->where('id', $invoice->id)->value('attachment_path');
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);

        $production = User::factory()->create(['role' => 'production']);
        $this->actingAs($production)->withSession(['erp_session_version' => $production->session_version]);
        $this->get(route('invoices.attachment.show', $invoice->id))->assertForbidden();
    }
}
