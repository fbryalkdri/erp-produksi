<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderGuidanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_copying_order_items_creates_full_invoice_without_manual_description_or_total(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer invoice penuh', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-PENUH', 'type' => 'raw', 'sale_price' => 1000]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => '2026-12-01',
            'items' => [['product_id' => $product, 'units' => 1000]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $this->get(route('sales-orders.show', $order->id))->assertOk()
            ->assertSee('Nominal dan deskripsi diisi otomatis dari item order.');

        $this->post(route('invoices.store', $order->id), [
            'issue_date' => '2026-12-08', 'due_date' => '2026-12-20',
            'copy_order_items' => 1, 'total' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $invoice = DB::table('invoices')->first();
        $this->assertDatabaseHas('invoices', [
            'id' => $invoice->id, 'description' => 'Tagihan penuh untuk order '.$order->number, 'total' => 1000000,
        ]);
        $this->assertDatabaseHas('invoice_items', [
            'invoice_id' => $invoice->id, 'quantity' => 1000, 'unit_price' => 1000, 'total' => 1000000,
        ]);
    }

    public function test_full_invoice_shows_a_form_error_when_the_order_was_partly_invoiced(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer invoice sebagian', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-SEBAGIAN', 'type' => 'raw', 'sale_price' => 1000]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => '2026-12-01',
            'items' => [['product_id' => $product, 'units' => 1000]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $this->post(route('invoices.store', $order->id), [
            'issue_date' => '2026-12-08', 'due_date' => '2026-12-20',
            'description' => 'Tagihan sebagian', 'total' => 500000,
        ])->assertSessionHasNoErrors();

        $this->from(route('sales-orders.show', $order->id))->post(route('invoices.store', $order->id), [
            'issue_date' => '2026-12-09', 'due_date' => '2026-12-20', 'copy_order_items' => 1,
        ])->assertRedirect(route('sales-orders.show', $order->id))
            ->assertSessionHasErrors(['copy_order_items' => 'Nilai invoice melampaui sisa nilai order. Jika order sudah pernah ditagih, buat invoice ringkas untuk sisa nilainya.']);

        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_manual_invoice_still_requires_a_description_and_total(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer invoice manual', 'address' => 'Alamat uji']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-MANUAL', 'type' => 'raw', 'sale_price' => 1000]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => '2026-12-01',
            'items' => [['product_id' => $product, 'units' => 1000]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();

        $this->from(route('sales-orders.show', $order->id))->post(route('invoices.store', $order->id), [
            'issue_date' => '2026-12-08', 'due_date' => '2026-12-20',
        ])->assertRedirect(route('sales-orders.show', $order->id))
            ->assertSessionHasErrors(['description', 'total']);

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_order_page_shows_the_next_step_and_invoice_links_to_a_prefilled_payment(): void
    {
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

        $this->get(route('sales-orders.show', $order->id))->assertOk()
            ->assertSee('Langkah berikutnya')->assertSee('Konfirmasi order')
            ->assertSee(route('sales-orders.confirm', $order->id), false);

        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $this->get(route('sales-orders.show', $order->id))->assertOk()
            ->assertSee('Order sudah masuk ke Produksi.')->assertSee('data-open-dialog="order-production"', false)
            ->assertSee('Belum ada invoice')->assertSee('Belum dibayar')->assertDontSee('#order-credit', false);

        // A locked month keeps the new invoice a draft instead of posting it straight away.
        DB::table('fiscal_periods')->insert(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'locked' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->post(route('invoices.store', $order->id), [
            'description' => 'Cup uji', 'issue_date' => '2026-12-08', 'due_date' => '2026-12-20', 'total' => 1000000,
        ])->assertSessionHasNoErrors();
        $invoice = DB::table('invoices')->first();
        $this->get(route('invoices.show', $invoice->id))->assertOk()->assertSee('Invoice masih draft')
            ->assertDontSee(route('payments.index', ['invoice' => $invoice->id]), false);

        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'posted']);
        $this->get(route('invoices.show', $invoice->id))->assertOk()->assertSee('Catat pembayaran')
            ->assertSee(route('sales-orders.show', [$invoice->sales_order_id, 'bayar' => $invoice->id]).'#order-payment', false)->assertSee('08/12/2026', false);

        $this->get(route('payments.index', ['invoice' => $invoice->id]))->assertOk()
            ->assertSee('sisa tagihan Rp1.000.000', false)->assertSee('value="1000000"', false)
            ->assertSee('<option value="'.$invoice->id.'" selected>', false);

        $sales = User::factory()->create(['role' => 'sales']);
        $this->actingAs($sales)->withSession(['erp_session_version' => $sales->session_version]);
        $this->get(route('payments.index', ['invoice' => $invoice->id]))->assertForbidden();
    }
}
