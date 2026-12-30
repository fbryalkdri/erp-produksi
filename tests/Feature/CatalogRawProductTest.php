<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Domain\Erp\ProductCatalog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CatalogRawProductTest extends TestCase
{
    use RefreshDatabase;

    public function test_editing_a_product_returns_to_the_same_filtered_catalog_page(): void
    {
        $documents = app(Documents::class);
        $products = [];
        for ($number = 1; $number <= 27; $number++) {
            $suffix = str_pad((string) $number, 2, '0', STR_PAD_LEFT);
            $products[$number] = $documents->create('products', [
                'name' => 'Produk '.$suffix, 'sku' => 'SKU-'.$suffix, 'type' => 'raw', 'sale_price' => 0,
            ]);
        }
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);

        $listing = route('master.index', ['module' => 'products', 'q' => 'Produk', 'product_status' => 'active', 'page' => 2]);
        $edit = route('master.edit', [
            'module' => 'products', 'id' => $products[26], 'list_q' => 'Produk', 'list_status' => 'active', 'list_page' => 2,
        ]);
        $this->get($listing)->assertOk()->assertSee('Produk 26')->assertSee($edit);
        $this->get($edit)->assertOk()->assertSee('name="list_q" value="Produk"', false)
            ->assertSee('name="list_status" value="active"', false)
            ->assertSee('name="list_page" value="2"', false)->assertSee($listing);
        $this->put(route('master.update', ['products', $products[26]]), [
            'name' => 'Produk 26 baru', 'cup_type' => 'Datar', 'size' => '12oz', 'sale_price' => 900,
            'list_q' => 'Produk', 'list_status' => 'active', 'list_page' => 2,
        ])->assertRedirect($listing)->assertSessionHasNoErrors();
        $this->get($listing)->assertOk()->assertSee('Produk 26 baru Datar 12 oz')->assertSee('value="active" selected', false);
        $this->assertDatabaseHas('products', ['id' => $products[26], 'name' => 'Produk 26 baru Datar 12 oz', 'size' => '12 oz', 'sku' => 'SKU-26']);
    }

    public function test_existing_catalog_products_become_raw_while_internal_order_placeholder_stays_hidden(): void
    {
        $documents = app(Documents::class);
        $finished = $documents->create('products', ['name' => 'Cup lama', 'sku' => 'CUP-LAMA', 'type' => 'finished', 'sale_price' => 0]);
        $consumable = $documents->create('products', ['name' => 'Tutup lama', 'sku' => 'TUTUP-LAMA', 'type' => 'consumable', 'sale_price' => 0]);
        $placeholder = $documents->create('products', ['name' => 'Total order', 'sku' => 'SO-TOTAL', 'type' => 'service', 'sale_price' => 0]);

        (require database_path('migrations/2026_12_14_020812_normalize_catalog_products_as_raw.php'))->up();

        $this->assertDatabaseHas('products', ['id' => $finished, 'type' => 'raw']);
        $this->assertDatabaseHas('products', ['id' => $consumable, 'type' => 'raw']);
        $this->assertDatabaseHas('products', ['id' => $placeholder, 'type' => 'service']);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $this->get(route('master.index', 'products'))->assertOk()->assertSee('Cup lama')->assertDontSee('Total order');
        $this->get(route('master.edit', ['products', $placeholder]))->assertNotFound();
        // The product form only asks for name, cup type, size and price: no SKU or type to choose.
        $this->get(route('master.edit', ['products', $finished]))->assertOk()
            ->assertSee('name="cup_type"', false)->assertSee('name="size"', false)->assertSee('name="sale_price"', false)
            ->assertDontSee('name="type"', false)->assertDontSee('name="sku"', false);

        $form = ['name' => 'Cup', 'cup_type' => 'inject datar frosted', 'size' => '12 OZ', 'sale_price' => 850];
        $this->post(route('master.store', 'products'), $form)
            ->assertRedirect(route('master.index', 'products'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['name' => 'Cup inject datar frosted 12 oz', 'cup_type' => 'inject datar frosted',
            'size' => '12 oz', 'sku' => 'CUP-INJECT-DATAR-FROSTED-12-OZ', 'type' => 'raw', 'sale_price' => 850, 'active' => true]);
        $this->assertSame(3, DB::table('products')->where('type', 'raw')->count());

        $this->from(route('master.create', 'products'))->post(route('master.store', 'products'), ['name' => 'Cup'])
            ->assertSessionHasErrors(['cup_type', 'size', 'sale_price']);
    }

    public function test_product_names_split_into_name_cup_type_and_size(): void
    {
        $this->assertSame(['name' => 'Cup', 'cup_type' => 'Inject PP Datar Frosted', 'size' => '14 oz'],
            ProductCatalog::parse('CUP INJECT PP 14 OZ DATAR FROSTED'));
        $this->assertSame(['name' => 'Cup', 'cup_type' => 'Sablon', 'size' => '16 oz'], ProductCatalog::parse('[C16] Cup sablon 16oz'));
        $this->assertSame(['name' => 'Paper Cup', 'cup_type' => null, 'size' => '8 oz'], ProductCatalog::parse('PAPER CUP 8 OZ'));
        $this->assertNull(ProductCatalog::parse('TUTUP CUP CADANGAN'));
        $this->assertSame('12 oz', ProductCatalog::normalizeSize('12OZ'));
        $this->assertSame('250 ml', ProductCatalog::normalizeSize('250 ML'));
        $this->assertSame('Cup', ProductCatalog::baseName((object) ['name' => 'Cup Inject Datar Frosted 12 oz', 'cup_type' => 'Inject Datar Frosted', 'size' => '12 oz']));
    }
}
