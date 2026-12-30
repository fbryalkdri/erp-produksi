<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_data_is_balanced_viewable_and_never_loaded_twice(): void
    {
        Storage::fake('local');
        $this->seed(DemoSeeder::class);

        $this->assertDatabaseCount('sales_orders', 10);
        $this->assertSame(0, (int) DB::table('journal_lines')->sum(DB::raw('debit - credit')));
        $this->actingAs(User::query()->where('role', 'admin')->sole())->withSession(['erp_session_version' => 0]);
        foreach (['dashboard', 'sales-orders.index', 'invoices.index', 'work-orders.index'] as $page) {
            $this->get(route($page))->assertOk();
        }

        $this->expectException(RuntimeException::class);
        $this->seed(DemoSeeder::class);
    }
}
