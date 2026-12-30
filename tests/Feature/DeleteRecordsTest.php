<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeleteRecordsTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();
        $this->actingAs($user)->withSession(['erp_session_version' => 0]);

        return $user;
    }

    /**
     * @return array{customer: int, product: int}
     */
    private function catalog(): array
    {
        $documents = app(Documents::class);

        return [
            'customer' => $documents->create('customers', ['name' => 'Kedai Uji', 'active' => true, 'reminder_opt_out' => false]),
            'product' => $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP', 'type' => 'raw', 'sale_price' => 1000]),
        ];
    }

    private function draftOrder(int $customer, int $product): object
    {
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(), 'address' => 'Alamat uji',
            'items' => [['product_id' => $product, 'unit' => 'pcs', 'units' => 10]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        return DB::table('sales_orders')->latest('id')->first();
    }

    public function test_draft_order_is_deleted_with_its_lines_and_audited(): void
    {
        $this->signIn('sales');
        ['customer' => $customer, 'product' => $product] = $this->catalog();
        $own = $this->draftOrder($customer, $product);
        $this->delete(route('sales-orders.destroy', $own->id))->assertRedirect(route('sales-orders.index'));
        $this->assertDatabaseMissing('sales_orders', ['id' => $own->id]);
        $order = $this->draftOrder($customer, $product);

        $user = $this->signIn('admin');

        $this->delete(route('sales-orders.destroy', $order->id))
            ->assertRedirect(route('sales-orders.index'))
            ->assertSessionHas('status', 'Order '.$order->number.' dihapus.');

        $this->assertDatabaseMissing('sales_orders', ['id' => $order->id]);
        $this->assertDatabaseMissing('sales_order_items', ['sales_order_id' => $order->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.delete', 'entity_type' => 'sales_orders', 'entity_id' => $order->id, 'actor_id' => $user->id]);
    }

    public function test_confirmed_order_is_kept_as_a_record_and_only_drafts_are_deleted(): void
    {
        $this->signIn('owner');
        ['customer' => $customer, 'product' => $product] = $this->catalog();
        $order = $this->draftOrder($customer, $product);
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();

        $this->from(route('sales-orders.show', $order->id))->delete(route('sales-orders.destroy', $order->id))
            ->assertSessionHasErrors(['order' => 'Order '.$order->number.' sudah dikonfirmasi, jadi tidak bisa dihapus. Batalkan order sebagai gantinya.']);
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'confirmed']);

        $draft = $this->draftOrder($customer, $product);
        $this->delete(route('sales-orders.destroy', $draft->id))->assertRedirect(route('sales-orders.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sales_orders', ['id' => $draft->id]);
    }

    public function test_confirmed_order_with_an_invoice_cannot_be_deleted(): void
    {
        $this->signIn('owner');
        ['customer' => $customer, 'product' => $product] = $this->catalog();
        $order = $this->draftOrder($customer, $product);
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $this->post(route('invoices.store', $order->id), ['issue_date' => Documents::today(), 'due_date' => Documents::today(), 'copy_order_items' => 1])->assertSessionHasNoErrors();

        $this->from(route('sales-orders.show', $order->id))
            ->delete(route('sales-orders.destroy', $order->id))
            ->assertRedirect(route('sales-orders.show', $order->id))
            ->assertSessionHasErrors('order');

        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'confirmed']);
    }

    public function test_unused_customer_is_deleted_but_customer_with_orders_is_kept(): void
    {
        $this->signIn('sales');
        ['customer' => $customer, 'product' => $product] = $this->catalog();
        $unused = app(Documents::class)->create('customers', ['name' => 'Belum Order', 'active' => true, 'reminder_opt_out' => false]);
        $this->draftOrder($customer, $product);

        $this->delete(route('master.destroy', ['customers', $unused]))
            ->assertRedirect(route('master.index', 'customers'))
            ->assertSessionHas('status', '“Belum Order” dihapus dari daftar customer.');
        $this->assertDatabaseMissing('customers', ['id' => $unused]);

        $this->from(route('master.edit', ['customers', $customer]))
            ->delete(route('master.destroy', ['customers', $customer]))
            ->assertRedirect(route('master.edit', ['customers', $customer]))
            ->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('customers', ['id' => $customer]);
    }

    public function test_vendor_delete_requires_purchasing_permission(): void
    {
        $vendor = app(Documents::class)->create('vendors', ['name' => 'Pemasok Uji', 'active' => true]);

        $this->signIn('sales');
        $this->delete(route('master.destroy', ['vendors', $vendor]))->assertForbidden();
        $this->assertDatabaseHas('vendors', ['id' => $vendor]);

        $this->signIn('admin');
        $this->delete(route('master.destroy', ['vendors', $vendor]))->assertRedirect(route('master.index', 'vendors'));
        $this->assertDatabaseMissing('vendors', ['id' => $vendor]);
    }

    public function test_catalog_manager_can_delete_an_unused_product_with_its_conversions(): void
    {
        ['product' => $product] = $this->catalog();
        DB::table('product_unit_conversions')->insert(['product_id' => $product, 'unit' => 'dus', 'pcs_per_unit' => 100]);
        $route = route('master.destroy', ['products', $product]);
        $this->signIn('sales');
        $this->get(route('master.index', 'products'))->assertOk()->assertDontSee('Hapus Cup');
        $this->delete($route)->assertForbidden();
        $this->assertDatabaseHas('products', ['id' => $product]);

        $owner = $this->signIn('owner');
        $this->get(route('master.index', 'products'))->assertOk()->assertSee('Hapus Cup');
        $this->get(route('master.edit', ['products', $product]))->assertOk()->assertSee('Hapus produk');
        $this->delete($route)->assertRedirect(route('master.index', 'products'))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('products', ['id' => $product]);
        $this->assertDatabaseMissing('product_unit_conversions', ['product_id' => $product]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'master.delete', 'entity_type' => 'products', 'entity_id' => $product, 'actor_id' => $owner->id]);
    }

    public function test_product_in_an_order_is_kept_and_can_be_made_inactive(): void
    {
        $this->signIn('owner');
        ['customer' => $customer, 'product' => $product] = $this->catalog();
        $order = $this->draftOrder($customer, $product);
        DB::table('product_unit_conversions')->insert(['product_id' => $product, 'unit' => 'dus', 'pcs_per_unit' => 100]);

        $this->delete(route('master.destroy', ['products', $product]))
            ->assertRedirect(route('master.edit', ['products', $product]))->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('product_unit_conversions', ['product_id' => $product, 'unit' => 'dus']);
        $this->assertDatabaseHas('sales_order_items', ['sales_order_id' => $order->id, 'product_id' => $product]);

        $this->put(route('master.update', ['products', $product]), [
            'name' => 'Cup', 'cup_type' => 'Datar', 'size' => '12 oz', 'sale_price' => 1000, 'active' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $product, 'active' => false]);
        $this->get(route('master.index', ['module' => 'products', 'product_status' => 'inactive']))->assertOk()->assertSee('Cup');
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(), 'address' => 'Alamat uji',
            'items' => [['product_id' => $product, 'unit' => 'pcs', 'units' => 5]],
        ])->assertSessionHasErrors('items.0.product_id');
        $this->get(route('sales-orders.show', $order->id))->assertOk()->assertSee('Cup');
    }
}
