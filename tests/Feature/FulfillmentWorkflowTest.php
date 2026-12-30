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

class FulfillmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_revision_gates_production_and_partial_delivery_and_return_post_once(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(10, 0));
        Storage::fake('local');
        $owner = User::factory()->create();
        $owner->forceFill(['role' => 'owner'])->save();
        $production = User::factory()->create(['role' => 'production']);
        $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
        $documents = app(Documents::class);
        $customer = $documents->create('customers', ['name' => 'Customer tes', 'address' => 'Alamat tes']);
        $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP', 'type' => 'raw', 'sale_price' => 1000]);
        $documents->create('fiscal_periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $raw = DB::table('locations')->where('code', 'raw')->value('id');
        $finished = DB::table('locations')->where('code', 'finished')->value('id');
        DB::table('stock_balances')->insert(['location_id' => $raw, 'product_id' => $product, 'on_hand' => 1050, 'value' => 525000]);
        $this->post(route('sales-orders.store'), ['customer_id' => $customer, 'order_date' => '2026-12-01', 'items' => [['product_id' => $product, 'units' => 1000]]])->assertSessionHasNoErrors();
        $order = DB::table('sales_orders')->first();
        $line = DB::table('sales_order_items')->first();
        $this->post(route('sales-orders.confirm', $order->id))->assertRedirect();
        $this->assertDatabaseHas('stock_balances', ['location_id' => $raw, 'on_hand' => 1050, 'reserved' => 1000]);
        $this->post(route('work-orders.store', $order->id), [
            'sales_order_item_id' => $line->id, 'assigned_to' => $production->id, 'target_quantity' => 1000,
            'requires_design' => 1, 'design' => UploadedFile::fake()->createWithContent('design.pdf', "%PDF-1.4\n"),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $work = DB::table('work_orders')->first();
        $this->post(route('work-orders.start', $work->id))->assertConflict();
        $this->post(route('sales-orders.credit', $order->id), ['reason' => 'Otorisasi credit uji'])->assertRedirect();

        $design = DB::table('design_versions')->where('work_order_id', $work->id)->value('id');
        $this->assertDatabaseHas('design_versions', ['id' => $design, 'work_order_id' => $work->id, 'version' => 1, 'status' => 'pending']);
        $this->approve($work->id, $design);
        $newDesign = $this->upload($work->id);
        $this->post(route('work-orders.start', $work->id))->assertConflict();
        $this->approve($work->id, $newDesign);
        $this->post(route('work-orders.start', $work->id))->assertRedirect();
        $issue = ['issue_date' => '2026-12-09', 'quantity' => 1050, 'request_key' => (string) Str::uuid()];
        $this->post(route('work-orders.issue', $work->id), $issue)->assertRedirect();
        $this->post(route('work-orders.issue', $work->id), $issue)->assertRedirect();
        $this->assertDatabaseCount('material_issues', 1);
        $this->assertDatabaseHas('stock_balances', ['location_id' => $raw, 'on_hand' => 0, 'reserved' => 0]);

        $ink = $documents->create('products', ['name' => 'Tinta', 'sku' => 'TINTA-UJI', 'type' => 'consumable', 'sale_price' => 0]);
        DB::table('stock_balances')->insert(['location_id' => $raw, 'product_id' => $ink, 'on_hand' => 8, 'value' => 8000]);
        $this->post(route('work-orders.materials', $work->id), ['product_id' => $ink, 'planned' => 8])->assertRedirect();
        $this->post(route('work-orders.issue', $work->id), [
            'request_key' => (string) Str::uuid(), 'issue_date' => '2026-12-09', 'quantity' => 8, 'product_id' => $ink,
        ])->assertRedirect();
        $material = DB::table('work_materials')->where('work_order_id', $work->id)->value('id');
        $this->post(route('work-orders.return-material', $work->id), [
            'request_key' => (string) Str::uuid(), 'returned_on' => '2026-12-09', 'quantity' => 3, 'work_material_id' => $material,
        ])->assertRedirect();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $ink, 'location_id' => $raw, 'on_hand' => 3, 'value' => 3000]);

        $this->post(route('expenses.store'), ['category' => 'Tenaga kerja', 'description' => 'Alokasi uji', 'expense_on' => '2026-12-09', 'amount' => 20000])->assertRedirect();
        $expenseId = DB::table('expenses')->value('id');
        $this->post(route('expenses.approve', $expenseId))->assertRedirect();
        $allocation = ['expense_id' => $expenseId, 'amount' => 20000, 'allocated_on' => '2026-12-09', 'request_key' => (string) Str::uuid(), 'reason' => 'Alokasi biaya terposting', 'category' => 'direct_labor'];
        $this->post(route('work-orders.allocate-expense', $work->id), $allocation)->assertRedirect();
        $this->post(route('work-orders.allocate-expense', $work->id), $allocation)->assertRedirect();
        $this->assertDatabaseCount('production_cost_entries', 1);
        $this->assertSame(0, $this->balance('operating_expense'));

        $workPage = route('work-orders.show', $work->id);
        $complete = route('work-orders.complete', $work->id);
        $deliveryPage = route('deliveries.index', ['order' => $order->id]);
        $qc = [
            'completed_on' => '2026-12-09', 'good' => 1000, 'rejected' => 50, 'abnormal_rejected' => 0, 'qc_notes' => 'Cetak tidak rata', 'qc_approved' => 1,
        ];
        $this->get($workPage)->assertOk()->assertSee('Posting hasil QC dan lanjut ke Pengiriman')->assertDontSee($deliveryPage);
        // Production only reads the work order and taps its stage; the result is recorded by the owner or admin.
        $this->actingAs($production)->get($workPage)->assertOk()
            ->assertSee('Detail order')->assertDontSee('Posting hasil QC');
        $this->post($complete, $qc)->assertForbidden();
        $this->post(route('work-orders.designs.store', $work->id), ['design' => UploadedFile::fake()->createWithContent('baru.pdf', "%PDF-1.4\n")])->assertForbidden();
        $this->assertDatabaseHas('work_orders', ['id' => $work->id, 'status' => 'in_progress']);
        $this->actingAs($owner);
        $this->post($complete, $qc + ['continue_to_delivery' => '1'])->assertRedirect($deliveryPage);
        $this->assertDatabaseHas('work_orders', ['id' => $work->id, 'status' => 'ready', 'good' => 1000, 'rejected' => 50]);
        $this->assertDatabaseHas('stock_balances', ['location_id' => $finished, 'lot_key' => $line->id, 'on_hand' => 1000, 'value' => 550000]);
        $this->assertDatabaseEmpty('deliveries');
        $this->get($workPage)->assertOk()->assertSee($deliveryPage);
        $this->get(route('work-orders.index'))->assertOk()->assertSee($deliveryPage);
        $this->get($deliveryPage)->assertOk()->assertSee($order->number)->assertSee(route('deliveries.store', $order->id));

        $this->post(route('deliveries.store', $order->id), [
            'request_key' => (string) Str::uuid(), 'dispatch_on' => '2026-12-10', 'courier' => 'Kurir tes',
            'delivery_cost' => 10000, 'items' => [['sales_order_item_id' => $line->id, 'quantity' => 600]],
        ])->assertRedirect();
        $delivery = DB::table('deliveries')->first();
        $this->get($deliveryPage)->assertOk()->assertSee($delivery->number);
        $this->post(route('deliveries.dispatch', $delivery->id))->assertRedirect();
        $this->assertDatabaseHas('sales_order_items', ['id' => $line->id, 'quantity' => 1000, 'in_transit' => 600, 'net_delivered' => 0]);
        $this->assertSame(0, $this->balance('revenue'));
        $receive = ['delivered_on' => '2026-12-10', 'receiver' => 'Penerima tes'];
        $this->post(route('deliveries.receive', $delivery->id), $receive)->assertRedirect();
        $this->post(route('deliveries.receive', $delivery->id), $receive)->assertRedirect();
        $this->assertDatabaseHas('sales_order_items', ['id' => $line->id, 'in_transit' => 0, 'net_delivered' => 600]);
        $this->assertSame(-600000, $this->balance('revenue'));
        $this->assertSame(330000, $this->balance('cogs'));

        // Receiving the goods issues the invoice for what was delivered by itself.
        $invoice = DB::table('invoices')->first();
        $this->assertSame(['total' => 600000, 'status' => 'posted', 'issue_date' => '2026-12-10', 'due_date' => '2026-12-17'],
            ['total' => (int) $invoice->total, 'status' => $invoice->status, 'issue_date' => $invoice->issue_date, 'due_date' => $invoice->due_date]);
        $this->assertSame(0, $this->balance('unbilled'));
        $this->post(route('invoices.store', $order->id), [
            'description' => 'Tagihan di muka', 'total' => 200000, 'issue_date' => '2026-12-10', 'due_date' => '2026-12-20',
        ])->assertRedirect()->assertSessionHas('status', fn (string $status): bool => str_ends_with($status, 'diterbitkan.'));
        $this->assertSame(0, $this->balance('unbilled'));
        $this->assertSame(-200000, $this->balance('deferred'));

        $deliveryLine = DB::table('delivery_items')->first();
        $return = ['request_key' => (string) Str::uuid(), 'delivery_item_id' => $deliveryLine->id, 'quantity' => 100, 'usable' => 1, 'reason' => 'Retur uji', 'returned_on' => '2026-12-11'];
        $this->post(route('deliveries.return', $delivery->id), $return)->assertRedirect();
        $this->post(route('deliveries.return', $delivery->id), $return)->assertRedirect();
        $this->assertDatabaseHas('sales_order_items', ['id' => $line->id, 'net_delivered' => 500]);
        $this->assertDatabaseHas('stock_balances', ['location_id' => $finished, 'lot_key' => $line->id, 'on_hand' => 500]);
        $this->assertSame(-500000, $this->balance('revenue'));
        $this->assertSame(275000, $this->balance('cogs'));
        $this->assertSame(-300000, $this->balance('deferred'));
        $this->assertSame(DB::table('journal_lines')->sum('debit'), DB::table('journal_lines')->sum('credit'));

        $this->get(route('sales-orders.show', $order->id))->assertOk()->assertSee('Terkirim')->assertSee('500 pcs');
        $this->get(route('deliveries.show', $delivery->id))->assertOk();
        $this->get(route('work-orders.show', $work->id))->assertOk();
        $this->get(route('settings.audit'))->assertOk()->assertSee('Membuat invoice '.$invoice->number)
            ->assertSee('Menyelesaikan pengerjaan '.$work->number)->assertSee($production->name);

        $this->post(route('deliveries.store', $order->id), [
            'request_key' => (string) Str::uuid(), 'dispatch_on' => '2026-12-11', 'courier' => 'Kurir tes',
            'delivery_cost' => 0, 'items' => [['sales_order_item_id' => $line->id, 'quantity' => 500]],
        ])->assertRedirect();
        $second = DB::table('deliveries')->latest('id')->first();
        $this->post(route('deliveries.dispatch', $second->id))->assertRedirect();
        $this->post(route('deliveries.receive', $second->id), ['delivered_on' => '2026-12-11', 'receiver' => 'Penerima tes'])->assertRedirect();
        $this->assertSame(-1000000, $this->balance('revenue'));
        $this->assertSame(0, $this->balance('deferred'));
        $this->assertSame(0, $this->balance('unbilled'));
        $this->assertDatabaseHas('invoices', ['sales_order_id' => $order->id, 'total' => 200000, 'status' => 'posted',
            'description' => 'Tagihan barang terkirim order '.$order->number]);
        $this->assertSame(1000000, (int) DB::table('invoices')->where('sales_order_id', $order->id)->sum('total'));
        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'status' => 'selesai']);

        $this->actingAs(User::factory()->create(['role' => 'sales']));
        // Sales follows production and handles the design, but recording results and delivery stay with the back office.
        $this->get(route('work-orders.index'))->assertOk();
        $this->get(route('work-orders.show', $work->id))->assertOk()->assertDontSee('Selesaikan produksi');
        $this->get(route('work-orders.designs.show', [$work->id, $newDesign]))->assertOk();
        $this->post(route('work-orders.complete', $work->id))->assertForbidden();
        $this->get(route('deliveries.index'))->assertForbidden();
        $this->get(route('deliveries.show', $delivery->id))->assertForbidden();
        $this->get(route('deliveries.proof', $delivery->id))->assertForbidden();
        $this->post(route('deliveries.dispatch', $delivery->id))->assertForbidden();
        $this->post(route('deliveries.pdf', $delivery->id))->assertForbidden();
        // Sales reads stock on the products page.
        $this->get(route('inventory.index'))->assertRedirect(route('master.index', ['module' => 'products']));
        $this->get(route('inventory.movements'))->assertForbidden();
        $this->get(route('finance.dashboard'))->assertForbidden();

        $other = User::factory()->create();
        $other->forceFill(['role' => 'production'])->save();
        // Every production account reads every work order and its design, but cannot record the result.
        $this->actingAs($other)->get(route('work-orders.designs.show', [$work->id, $newDesign]))->assertOk();
        $this->post(route('work-orders.complete', $work->id))->assertForbidden();
        $this->get(route('work-orders.index'))->assertOk()->assertSee($work->number);
    }

    private function upload(int $work): int
    {
        $this->post(route('work-orders.designs.store', $work), [
            'design' => UploadedFile::fake()->createWithContent('design.pdf', "%PDF-1.4\n"),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return DB::table('design_versions')->where('work_order_id', $work)->latest('version')->value('id');
    }

    private function approve(int $work, int $design): void
    {
        $this->post(route('work-orders.designs.review', [$work, $design]), ['status' => 'approved', 'evidence' => 'Persetujuan uji'])->assertRedirect();
    }

    private function balance(string $account): int
    {
        return (int) DB::table('journal_lines as line')->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('account.code', $account)->selectRaw('COALESCE(SUM(line.debit - line.credit), 0) as total')->value('total');
    }
}
