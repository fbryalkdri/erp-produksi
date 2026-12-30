<?php

namespace Tests\Feature;

use App\Domain\Erp\Audit;
use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_page_shows_readable_changes_and_filters_by_kind_user_and_month(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(10, 0));
        $owner = User::factory()->create(['role' => 'owner', 'name' => 'Arga']);
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Rina']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $docs = app(Documents::class);
        $customer = $docs->create('customers', ['name' => 'Kopi Senja', 'address' => 'Jl. A']);
        $order = DB::table('sales_orders')->insertGetId(['number' => 'SO-77', 'customer_id' => $customer, 'actor_id' => $owner->id, 'pic_id' => $owner->id, 'address' => 'Jl. A', 'order_date' => '2026-12-10',
            'status' => 'confirmed', 'total' => 175000, 'created_at' => now(), 'updated_at' => now()]);
        $audit = app(Audit::class);
        $audit->record($owner->id, 'order.confirm', 'sales_orders', $order, ['status' => 'draft', 'total' => 150000, 'requested_on' => '2026-12-20'],
            ['status' => 'confirmed', 'total' => 175000, 'requested_on' => '2026-12-22']);
        $audit->record($admin->id, 'payment.update', 'payments', 9, ['amount' => 50000, 'customer_id' => $customer], ['amount' => 60000, 'customer_id' => $customer], 'Salah ketik');
        DB::table('audit_logs')->insert(['actor_id' => $admin->id, 'action' => 'login', 'entity_type' => 'login', 'correlation_id' => 'x',
            'after' => json_encode(['email' => 'rina@contoh.test']), 'created_at' => '2026-11-03 02:00:00']);

        $this->get(route('settings.audit'))->assertOk()
            ->assertSee('Mengonfirmasi order SO-77')->assertSee(route('sales-orders.show', $order), false)
            ->assertSeeInOrder(['Status:', 'Draft', '→', 'Dikonfirmasi'])->assertSeeInOrder(['Total:', 'Rp150.000', '→', 'Rp175.000'])
            ->assertSeeInOrder(['Jadwal kirim:', '20/12/2026', '→', '22/12/2026'])
            ->assertSeeInOrder(['Jumlah:', 'Rp50.000', '→', 'Rp60.000'])->assertSeeInOrder(['Alasan:', 'Salah ketik'])
            ->assertDontSee('{&quot;', false);
        $this->get(route('settings.audit', ['jenis' => 'pembayaran']))->assertSee('Rp60.000')->assertDontSee('SO-77');
        $this->get(route('settings.audit', ['jenis' => 'sistem']))->assertSee('rina@contoh.test')->assertDontSee('SO-77');
        $this->get(route('settings.audit', ['pengguna' => $owner->id]))->assertSee('SO-77')->assertDontSee('Rp60.000');
        $this->get(route('settings.audit', ['bulan' => '2026-11']))->assertSee('rina@contoh.test')->assertDontSee('SO-77');
        $this->assertFalse(collect(app('router')->getRoutes()->getRoutesByMethod()['DELETE'] ?? [])->keys()->contains(fn (string $uri): bool => str_contains($uri, 'audit')));
    }

    public function test_order_page_shows_its_history_with_related_documents(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($owner)->withSession(['erp_session_version' => $owner->session_version]);
        $docs = app(Documents::class);
        $docs->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $cup = $docs->create('products', ['name' => 'Cup PP 14 oz', 'sku' => 'CUP-14', 'type' => 'raw', 'sale_price' => 1000]);
        $customer = $docs->create('customers', ['name' => 'Kopi Senja', 'address' => 'Jl. A']);
        $this->post(route('sales-orders.store'), ['customer_id' => $customer, 'order_date' => Documents::today(), 'address' => 'Jl. A',
            'items' => [['product_id' => $cup, 'units' => 300]]]);
        $order = DB::table('sales_orders')->max('id');
        $this->post(route('sales-orders.confirm', $order));
        $this->post(route('invoices.store', $order), ['issue_date' => Documents::today(), 'due_date' => Documents::today(), 'copy_order_items' => 1]);

        $this->get(route('sales-orders.show', $order))->assertOk()
            ->assertSee('Riwayat')->assertSeeInOrder(['Mengonfirmasi order', 'Dikonfirmasi'])->assertSee('invoice');
    }
}
