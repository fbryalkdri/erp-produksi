<?php

namespace Tests\Feature;

use App\Domain\Erp\Documents;
use App\Domain\Erp\Sales;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConcurrentReservationTest extends TestCase
{
    public function test_concurrent_confirmations_cannot_reserve_more_than_stock(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required for concurrent transactions.');
        }

        $directory = sys_get_temp_dir().'/erp-reservation-'.Str::uuid();
        mkdir($directory, 0700);
        $database = $directory.'/erp.sqlite';
        touch($database);
        config(['database.connections.sqlite.database' => $database]);
        DB::purge('sqlite');

        try {
            $this->artisan('migrate')->assertSuccessful();
            $documents = app(Documents::class);
            $sale = app(Sales::class);
            $customer = $documents->create('customers', ['name' => 'Customer uji', 'address' => 'Alamat sintetis']);
            $product = $documents->create('products', ['name' => 'Cup', 'sku' => 'CUP-RACE', 'type' => 'raw', 'sale_price' => 1000]);
            $location = DB::table('locations')->where('code', 'raw')->value('id');
            DB::table('stock_balances')->insert(['location_id' => $location, 'product_id' => $product, 'on_hand' => 1000]);
            $workers = [];
            for ($worker = 0; $worker < 2; $worker++) {
                $actor = User::factory()->create();
                $workers[] = [
                    $actor->id,
                    $sale->create('sales_orders', [
                        'order_date' => Documents::today(), 'customer_id' => $customer,
                        'items' => [['product_id' => $product, 'units' => 700]],
                    ], $actor->id),
                ];
            }

            DB::disconnect('sqlite');
            $children = [];
            foreach ($workers as [$actor, $order]) {
                $child = pcntl_fork();
                if ($child === 0) {
                    DB::purge('sqlite');
                    try {
                        $sale->confirmOrder($order, $actor);
                        exit(0);
                    } catch (\Throwable) {
                        exit(1);
                    }
                }
                $this->assertGreaterThan(0, $child);
                $children[] = $child;
            }
            foreach ($children as $child) {
                pcntl_waitpid($child, $status);
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
            $this->assertDatabaseHas('stock_balances', ['product_id' => $product, 'on_hand' => 1000, 'reserved' => 1000]);
            $this->assertSame([300, 700], DB::table('stock_reservations')->orderBy('held')->pluck('held')->all());
            $this->assertSame(2, DB::table('sales_orders')->where('status', 'confirmed')->count());
        } finally {
            DB::purge('sqlite');
            File::deleteDirectory($directory);
        }
    }
}
