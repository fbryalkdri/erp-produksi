<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Domain\Erp\Sales;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductionIntakeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_confirmed_order_goes_to_production_and_follows_a_revision_until_work_begins(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $worker = User::factory()->create(['role' => 'production']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer alur', 'address' => 'Alamat uji']);
        $cup = $documents->create('products', ['name' => 'Cup sablon', 'sku' => 'CUP-ALUR', 'type' => 'raw', 'sale_price' => 1000]);
        $lid = $documents->create('products', ['name' => 'Tutup', 'sku' => 'LID-ALUR', 'type' => 'raw', 'sale_price' => 100]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(), 'target_on' => Documents::today(),
            'items' => [['product_id' => $cup, 'units' => 10], ['product_id' => $lid, 'units' => 10]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->assertDatabaseEmpty('work_orders');

        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        // One work order for the cup, put on the production account; the lid is sent from the warehouse.
        $this->assertDatabaseCount('work_orders', 1);
        $work = DB::table('work_orders')->first();
        $this->assertSame([10, $worker->id, Documents::today()], [(int) $work->target_quantity, (int) $work->assigned_to, $work->target_on]);

        // Nobody touched it yet, so revising the order makes the work order again for the new quantity.
        $order = DB::table('sales_orders')->find($order->id);
        app(Sales::class)->revise('sales_orders', $order->id, [
            'customer_id' => $customer, 'order_date' => $order->order_date, 'target_on' => $order->target_on, 'version' => $order->version,
            'reason' => 'Customer menambah jumlah', 'items' => [['product_id' => $cup, 'units' => 25]],
        ], true, $admin->id);
        $this->assertDatabaseCount('work_orders', 1);
        $this->assertSame(25, (int) DB::table('work_orders')->value('target_quantity'));

        // Once production taps Dikerjakan the order's lines are locked.
        $this->actingAs($worker)->post(route('work-orders.stage', DB::table('work_orders')->value('id')), ['stage' => 'produksi'])->assertRedirect();
        $this->assertFalse(app(Sales::class)->canReviseOrderItems(DB::table('sales_orders')->find($order->id)));
    }

    public function test_a_rejected_order_leaves_the_production_queue(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $worker = User::factory()->create(['role' => 'production']);
        $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer gagal', 'address' => 'Alamat uji']);
        $cup = $documents->create('products', ['name' => 'Cup gagal', 'sku' => 'CUP-GAGAL', 'type' => 'raw', 'sale_price' => 1000]);
        $mug = $documents->create('products', ['name' => 'Cup jadi', 'sku' => 'CUP-JADI', 'type' => 'raw', 'sale_price' => 1000]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [['product_id' => $cup, 'units' => 10], ['product_id' => $mug, 'units' => 5]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        [$open, $made] = DB::table('work_orders')->orderBy('id')->get()->all();
        // One work order already passed QC before the customer cancelled.
        DB::table('work_orders')->where('id', $made->id)->update(['status' => 'ready']);

        $this->post(route('sales-orders.cancel', $order->id), ['reason' => 'Customer membatalkan'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('work_orders', ['id' => $open->id, 'status' => 'cancelled']);

        $this->actingAs($worker);
        $this->get('/')->assertOk()->assertDontSee($open->number)->assertDontSee($made->number);
        $this->get(route('work-orders.index'))->assertOk()->assertDontSee($open->number)->assertDontSee($made->number);
        $this->get(route('sales-orders.index'))->assertOk()->assertDontSee($order->number);
        $this->get(route('inventory.index'))->assertOk()->assertDontSee('CUP-GAGAL');
        $this->post(route('work-orders.stage', $made->id), ['stage' => 'produksi'])->assertStatus(409);
    }

    public function test_the_order_page_shows_production_only_approved_or_admin_designs_ready_to_preview(): void
    {
        Storage::fake('local');
        $sales = User::factory()->create(['role' => 'sales']);
        $admin = User::factory()->create(['role' => 'admin']);
        $worker = User::factory()->create(['role' => 'production']);
        $this->actingAs($sales)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer desain', 'address' => 'Alamat uji']);
        $printed = $documents->create('products', ['name' => 'Cup sablon logo', 'sku' => 'CUP-LOGO', 'type' => 'raw', 'sale_price' => 1000]);
        $draft = $documents->create('products', ['name' => 'Cup sablon menu', 'sku' => 'CUP-MENU', 'type' => 'raw', 'sale_price' => 1000]);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => Documents::today(),
            'items' => [['product_id' => $printed, 'units' => 10], ['product_id' => $draft, 'units' => 10]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        [$logoWork, $menuWork] = DB::table('work_orders')->orderBy('id')->get()->all();

        // Sales uploads both; only the logo is approved. The admin then adds a PDF for the menu cup.
        $this->post(route('work-orders.designs.store', $logoWork->id), ['design' => UploadedFile::fake()->createWithContent('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))])->assertSessionHasNoErrors();
        $this->post(route('work-orders.designs.store', $menuWork->id), ['design' => UploadedFile::fake()->createWithContent('menu.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))])->assertSessionHasNoErrors();
        $logo = DB::table('design_versions')->where('work_order_id', $logoWork->id)->first();
        $this->actingAs($admin);
        $this->post(route('work-orders.designs.review', [$logoWork->id, $logo->id]), ['status' => 'approved', 'evidence' => 'Disetujui customer lewat WhatsApp'])->assertSessionHasNoErrors();
        $this->assertSame('approved', DB::table('design_versions')->where('id', $logo->id)->value('status'));
        $pending = DB::table('design_versions')->where('work_order_id', $menuWork->id)->first();

        $this->actingAs($worker);
        $this->get(route('sales-orders.show', $order->id))->assertOk()
            ->assertSee('<img src="'.route('work-orders.designs.show', [$logoWork->id, $logo->id]).'"', false)
            ->assertDontSee(route('work-orders.designs.show', [$menuWork->id, $pending->id]), false)
            ->assertDontSee('vendor/pdfjs/pdf.min.js', false);

        $this->actingAs($admin);
        $this->post(route('work-orders.designs.store', $menuWork->id), ['design' => UploadedFile::fake()->createWithContent('menu.pdf', "%PDF-1.4\n")])->assertSessionHasNoErrors();
        $adminPdf = DB::table('design_versions')->where('work_order_id', $menuWork->id)->latest('version')->first();

        $this->actingAs($worker);
        $pdfUrl = route('work-orders.designs.show', [$menuWork->id, $adminPdf->id]);
        $this->get(route('sales-orders.show', $order->id))->assertOk()
            ->assertSee('data-pdf-preview data-src="'.$pdfUrl.'"', false)
            ->assertSee('vendor/pdfjs/pdf.min.js', false)->assertSee('erp-pdf.js', false);
        $response = $this->get($pdfUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
    }
}
