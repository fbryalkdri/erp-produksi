<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductionDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_dashboard_lists_open_work_nearest_target_first(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $production = User::factory()->create(['role' => 'production']);
        $colleague = User::factory()->create(['role' => 'production']);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Kedai Kopi Senja', 'address' => 'Jalan Produksi']);
        $products = collect(['CUP-A' => 'Cup Senja 12 oz', 'CUP-B' => 'Cup Senja 16 oz', 'CUP-C' => 'Cup Rekan'])
            ->map(fn (string $name, string $sku) => $documents->create('products', ['name' => $name, 'sku' => $sku, 'type' => 'raw', 'sale_price' => 1000]));
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $this->post(route('sales-orders.store'), ['customer_id' => $customer, 'order_date' => Documents::today(), 'items' => $products->values()->map(fn (int $id) => ['product_id' => $id, 'units' => 1])->all()])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $today = CarbonImmutable::parse(Documents::today());
        foreach ([['CUP-A', $production, $today->addDays(5)], ['CUP-B', $production, $today->subDay()], ['CUP-C', $colleague, $today]] as [$sku, $user, $target]) {
            $item = DB::table('sales_order_items')->where('product_id', $products[$sku])->value('id');
            $this->post(route('work-orders.store', $order->id), ['sales_order_item_id' => $item, 'assigned_to' => $user->id, 'target_quantity' => 1])->assertSessionHasNoErrors();
            DB::table('work_orders')->where('sales_order_item_id', $item)->update(['target_on' => $target->toDateString()]);
        }

        $this->get('/')->assertOk()->assertDontSee('Pekerjaan produksi');

        $this->actingAs($production)->get('/')->assertOk()
            ->assertSee('Pekerjaan produksi')->assertSee('Lewat target')->assertSee('Kerjakan lebih dulu')
            // Production accounts share one queue, so a colleague's work order shows too.
            ->assertSeeInOrder(['Yang perlu dikerjakan', 'Cup Senja 16 oz', 'terlambat', 'Cup Rekan', 'Cup Senja 12 oz']);

        // Persediaan follows the latest stock while it stays open: the table refreshes itself.
        $this->actingAs($production)->get(route('inventory.index'))->assertOk()
            ->assertSee('data-live-refresh', false)->assertSee('data-live-time', false)->assertSee('Angka diperbarui otomatis');
    }

    public function test_finished_this_month_keeps_shipped_work_and_follows_pontianak_time(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $production = User::factory()->create(['role' => 'production']);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Kedai Hitung', 'address' => 'Jalan Hitung']);
        $products = collect(['CUP-1' => 'Cup satu', 'CUP-2' => 'Cup dua', 'CUP-3' => 'Cup tiga'])
            ->map(fn (string $name, string $sku) => $documents->create('products', ['name' => $name, 'sku' => $sku, 'type' => 'raw', 'sale_price' => 1000]));
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $this->post(route('sales-orders.store'), ['customer_id' => $customer, 'order_date' => Documents::today(), 'items' => $products->values()->map(fn (int $id) => ['product_id' => $id, 'units' => 1])->all()])->assertSessionHasNoErrors();
        $this->post(route('sales-orders.confirm', DB::table('sales_orders')->value('id')))->assertRedirect();
        [$shipped, $waiting, $lastMonth] = DB::table('work_orders')->orderBy('id')->pluck('id')->all();
        $this->actingAs($production);
        foreach ([$shipped, $waiting, $lastMonth] as $work) {
            $this->post(route('work-orders.stage', $work), ['stage' => 'pengantaran'])->assertRedirect();
        }
        // The first one has been delivered since; the last one was tapped Selesai at 06.00 Kota Contoh time on the 1st,
        // which is still the previous day in UTC, and then in the previous month.
        DB::table('work_orders')->where('id', $shipped)->update(['status' => 'done', 'updated_at' => now()->addMinute()]);
        $monthStart = CarbonImmutable::parse(Documents::today(), 'Asia/Pontianak')->startOfMonth();
        $previousMonth = $monthStart->subDay()->setTime(6, 0)->utc()->format('Y-m-d H:i:s');
        DB::table('audit_logs')->where(['action' => 'work.stage', 'entity_id' => $lastMonth])->update(['created_at' => $previousMonth]);
        DB::table('work_orders')->where('id', $lastMonth)->update(['updated_at' => $previousMonth]);
        DB::table('audit_logs')->where(['action' => 'work.stage', 'entity_id' => $waiting])
            ->update(['created_at' => $monthStart->setTime(6, 0)->utc()->format('Y-m-d H:i:s')]);

        $cards = collect($this->get('/')->assertOk()->viewData('myWork')['cards'])->keyBy('label');
        $this->assertSame(2, $cards['Selesai bulan ini']['value']);
    }
}
