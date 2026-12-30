<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CrmPipelineTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 17)->setTime(10, 0));
        $this->owner = User::factory()->create(['role' => 'owner']);
        $this->actingAs($this->owner)->withSession(['erp_session_version' => $this->owner->session_version]);
        $this->product = app(Documents::class)->create('products', ['name' => 'Cup 16oz', 'sku' => 'CUP-CRM-16', 'type' => 'raw', 'sale_price' => 1000]);
    }

    public function test_prospect_moves_from_contact_to_deal_through_an_offer(): void
    {
        $sales = User::factory()->create(['role' => 'sales', 'name' => 'Sinta Sales']);
        $this->post(route('master.store', 'leads'), [
            'name' => 'Kafe Senja', 'contact' => 'Rina', 'phone' => '0812 3456', 'source' => 'Instagram',
            'pic_id' => $sales->id, 'status' => 'contact', 'estimated_value' => 500000,
        ])->assertSessionHasNoErrors();
        $lead = DB::table('leads')->where('name', 'Kafe Senja')->value('id');
        $this->assertDatabaseHas('leads', ['id' => $lead, 'pic_id' => $sales->id, 'source' => 'Instagram']);
        $this->get(route('master.index', 'leads'))->assertRedirect(route('crm.pipeline'));
        $this->get(route('crm.pipeline'))->assertOk()
            ->assertSeeInOrder(['Kontak', 'Rp500.000', 'Kafe Senja', 'PIC Rina', 'Sinta Sales', 'Instagram', 'Lanjut ke Tertarik', 'Tertarik']);

        $this->post(route('crm.move', [$lead, 'interested']))->assertRedirect();
        $this->assertDatabaseHas('leads', ['id' => $lead, 'status' => 'interested']);
        $this->post(route('leads.follow-up', $lead), ['description' => 'Kirim katalog', 'follow_up_on' => '2026-12-17'])->assertRedirect();
        $this->get(route('crm.pipeline'))->assertOk()->assertSeeInOrder(['Perlu dihubungi hari ini', 'Kafe Senja', 'Follow-up: Kirim katalog', 'Hari ini'])
            ->assertSee('Buat penawaran');
        $this->get(route('dashboard'))->assertOk()->assertSeeInOrder(['Perlu dihubungi', 'Kafe Senja', 'Follow-up: Kirim katalog']);

        $activity = DB::table('lead_activities')->where('lead_id', $lead)->value('id');
        $this->post(route('crm.follow-up.done', [$lead, $activity]), ['next_on' => '2026-12-20'])->assertRedirect();
        $this->assertNotNull(DB::table('lead_activities')->where('id', $activity)->value('done_at'));
        $this->assertDatabaseHas('lead_activities', ['lead_id' => $lead, 'follow_up_on' => '2026-12-20', 'done_at' => null]);
        $this->get(route('crm.pipeline'))->assertOk()->assertDontSee('Perlu dihubungi hari ini')->assertSee('Follow-up 20 Des');

        $response = $this->post(route('crm.offer', $lead));
        $customer = DB::table('leads')->where('id', $lead)->value('customer_id');
        $this->assertNotNull($customer);
        $response->assertRedirect(route('sales-orders.create', ['customer_id' => $customer, 'prospek' => $lead]));
        $this->get(route('sales-orders.create', ['customer_id' => $customer, 'prospek' => $lead]))->assertOk()
            ->assertSee('name="prospek" value="'.$lead.'"', false);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => '2026-12-17', 'prospek' => $lead, 'address' => 'Jl. Senja 1',
            'items' => [['product_id' => $this->product, 'units' => 500]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->max('id');
        $this->assertDatabaseHas('leads', ['id' => $lead, 'status' => 'quotation', 'sales_order_id' => $order]);
        $this->get(route('crm.pipeline'))->assertOk()->assertSee('Lihat penawaran')->assertSee(route('sales-orders.show', $order));
        $this->post(route('crm.offer', $lead))->assertRedirect(route('sales-orders.show', $order));

        $this->post(route('sales-orders.confirm', $order))->assertRedirect();
        $this->assertDatabaseHas('leads', ['id' => $lead, 'status' => 'won']);
        $this->assertNotNull(DB::table('leads')->where('id', $lead)->value('won_at'));

        $this->actingAs($sales)->withSession(['erp_session_version' => $sales->session_version]);
        $this->get(route('crm.pipeline'))->assertOk()->assertSeeInOrder(['Deal', 'Kafe Senja', 'Lihat order']);
    }

    public function test_lost_prospects_keep_a_reason_and_can_be_reopened(): void
    {
        $lead = app(Documents::class)->create('leads', ['owner_id' => $this->owner->id, 'name' => 'Toko Mawar', 'status' => 'negotiation', 'estimated_value' => 0]);
        $this->post(route('crm.lose', $lead), [])->assertSessionHasErrors('lost_category');
        $this->post(route('crm.lose', $lead), ['lost_category' => 'price', 'lost_note' => 'Minta di bawah modal'])->assertRedirect();
        $this->assertDatabaseHas('leads', ['id' => $lead, 'status' => 'lost', 'lost_category' => 'price', 'lost_reason' => 'Minta di bawah modal']);
        $this->get(route('crm.pipeline'))->assertOk()->assertDontSee('Toko Mawar');
        $this->get(route('crm.pipeline', ['gagal' => 1]))->assertOk()->assertSeeInOrder(['Toko Mawar', 'Harga: Minta di bawah modal', 'Aktifkan lagi']);

        $this->post(route('crm.move', [$lead, 'contact']))->assertRedirect();
        $this->assertDatabaseHas('leads', ['id' => $lead, 'status' => 'contact', 'lost_category' => null]);
    }

    public function test_repeat_order_reminders_appear_without_a_scheduler_and_clear_when_contacted(): void
    {
        $customer = app(Documents::class)->create('customers', ['name' => 'Bakery Lama', 'address' => 'Jl. Lama']);
        $this->post(route('sales-orders.store'), [
            'customer_id' => $customer, 'order_date' => '2026-10-01', 'items' => [['product_id' => $this->product, 'units' => 100]],
        ])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->max('id');
        DB::table('sales_orders')->where('id', $order)->update(['status' => 'selesai', 'completed_at' => now()->subDays(65)]);

        $this->get(route('crm.pipeline'))->assertOk()
            ->assertSeeInOrder(['Perlu dihubungi hari ini', 'Bakery Lama', 'Repeat order: sudah 60 hari', 'Buat order repeat', 'Sudah dihubungi'])
            ->assertDontSee('Repeat order: sudah 30 hari');
        $this->assertSame(2, DB::table('repeat_reminders')->where('sales_order_id', $order)->count());

        $reminder = DB::table('repeat_reminders')->where(['sales_order_id' => $order, 'interval_days' => 60])->value('id');
        $this->post(route('crm.reminder.contacted', $reminder))->assertRedirect();
        $this->assertSame(0, DB::table('repeat_reminders')->where('sales_order_id', $order)->whereNull('contacted_at')->count());
        $this->get(route('crm.pipeline'))->assertOk()->assertDontSee('Bakery Lama');
    }
}
