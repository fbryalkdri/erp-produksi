<?php

namespace Database\Seeders;

use App\Domain\Erp\Accounting;
use App\Domain\Erp\Billing;
use App\Domain\Erp\Delivery;
use App\Domain\Erp\Documents;
use App\Domain\Erp\Production;
use App\Domain\Erp\Purchasing;
use App\Domain\Erp\Sales;
use App\Domain\Erp\Stock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Fictional data for the portfolio demo. It goes through the domain services, so stock and journals stay consistent.
 */
class DemoSeeder extends Seeder
{
    /** Public on purpose: the demo accounts below hold fictional data only and never get the owner role. */
    public const PASSWORD = 'demo-portofolio';

    public function run(
        Documents $documents, Purchasing $purchasing, Sales $sales, Production $production,
        Delivery $delivery, Billing $billing, Accounting $accounting, Stock $inventory,
    ): void {
        if (User::query()->exists() || DB::table('customers')->exists()) {
            throw new RuntimeException('Data demo hanya dapat dimuat pada database yang masih kosong.');
        }

        $ownerPassword = Str::password(20);
        DB::transaction(function () use ($documents, $purchasing, $sales, $production, $delivery, $billing, $accounting, $inventory, $ownerPassword): void {
            $owner = $this->user('Owner Demo', 'owner', $ownerPassword);
            $admin = $this->user('Admin Demo', 'admin');
            $seller = $this->user('Sales Demo', 'sales');
            $this->user('Produksi Demo', 'production');

            $bank = $documents->create('accounts', ['code' => 'bank_demo', 'name' => 'Bank Contoh', 'type' => 'asset', 'is_cash' => true]);
            $day = fn (int $ago): string => CarbonImmutable::parse(Documents::today())->subDays($ago)->toDateString();
            $pay = fn (int $ago): array => ['request_key' => (string) Str::uuid(), 'account_id' => $bank, 'actual_paid_on' => $day($ago), 'method' => 'transfer'];

            $vendor = $documents->create('vendors', ['name' => 'Pabrik Cup Contoh', 'address' => 'Jl. Contoh Industri No. 8']);
            $products = [];
            foreach ([
                ['CUP-12', 'Cup PET 12 oz', 1250, 480, 18000],
                ['CUP-16', 'Cup PET 16 oz', 1500, 610, 18000],
                ['PAPER-08', 'Paper Cup 8 oz', 1350, 520, 6000],
                ['BOX-M', 'Lunch Box M', 2400, 980, 5000],
            ] as [$sku, $name, $price, $cost, $quantity]) {
                $id = $documents->create('products', ['sku' => $sku, 'name' => $name, 'type' => 'raw', 'sale_price' => $price, 'minimum_stock' => 1500]);
                $products[$sku] = $id;
                $stock[] = ['product_id' => $id, 'units' => $quantity, 'unit_price' => $cost];
            }
            $spending = fn (array $items, int $ago): int => $purchasing->createSpending([
                'vendor_id' => $vendor, 'warehouse_id' => DB::table('warehouses')->value('id'), 'buyer_id' => $admin,
                'order_date' => $day($ago), 'items' => $items,
            ], $admin);
            $bill = $purchasing->complete($spending($stock, 80), $day(75), $admin);
            foreach (DB::table('goods_receipts')->pluck('id') as $receipt) {
                $inventory->confirmReceipt($receipt, $admin);
            }
            $billing->payBill($bill, ['account_id' => $bank, 'actual_paid_on' => $day(60), 'method' => 'transfer'], $admin);
            $spending([['product_id' => $products['BOX-M'], 'units' => 4000, 'unit_price' => 970]], 2);

            Storage::disk('local')->put('designs/demo.png', file_get_contents(public_path('brand/mark.png')));
            // Customer, product, pcs, days ago, and how far the order has come.
            foreach ([
                ['Kedai Kopi Lentera', 'CUP-16', 5000, 68, 'paid'],
                ['Teh Tarik Pelangi', 'CUP-12', 6000, 55, 'paid'],
                ['Roti Bakar Sudut', 'BOX-M', 2000, 47, 'paid'],
                ['Jus Segar Taman', 'CUP-16', 8000, 34, 'paid'],
                ['Kafe Halaman', 'PAPER-08', 4000, 21, 'partial'],
                ['Es Kelapa Bahari', 'CUP-12', 7000, 12, 'delivered'],
                ['Dapur Nusa Contoh', 'BOX-M', 1500, 6, 'ready'],
                ['Kopi Jendela', 'CUP-16', 3000, 4, 'started'],
                ['Boba Awan', 'CUP-12', 4000, 2, 'confirmed'],
                ['Susu Pagi', 'PAPER-08', 2500, 0, 'draft'],
            ] as $index => [$name, $sku, $quantity, $ago, $progress]) {
                $customer = $documents->create('customers', ['name' => $name, 'phone' => '0800000000'.$index, 'address' => 'Jl. Contoh No. '.($index + 1).', Kota Contoh']);
                $order = $sales->create('sales_orders', [
                    'customer_id' => $customer, 'order_date' => $day($ago), 'target_on' => $day($ago - 10), 'pic_id' => $seller,
                    'items' => [['product_id' => $products[$sku], 'units' => $quantity, 'description' => 'Sablon 1 warna']],
                ], $seller);
                $step = array_search($progress, ['draft', 'confirmed', 'started', 'ready', 'delivered', 'partial', 'paid'], true);
                if ($step < 1) {
                    continue;
                }
                $sales->confirmOrder($order, $admin);
                $item = DB::table('sales_order_items')->where('sales_order_id', $order)->value('id');
                $work = DB::table('work_orders')->where('sales_order_item_id', $item)->value('id');
                if ($step < 2) {
                    continue;
                }
                $production->upload($work, 'designs/demo.png', $seller);
                $production->review($work, $production->latestDesign($work)->id, 'approved', 'Disetujui pelanggan (demo)', $admin);
                $production->start($work, $admin);
                if ($step < 3) {
                    continue;
                }
                $production->finish($work, ['good' => $quantity, 'rejected' => 20, 'completed_on' => $day($ago - 4)], $admin);
                if ($step < 4) {
                    continue;
                }
                $shipment = $delivery->create($order, [
                    'request_key' => (string) Str::uuid(), 'dispatch_on' => $day($ago - 5), 'courier' => 'Kurir Demo', 'delivery_cost' => 0,
                    'items' => [['sales_order_item_id' => $item, 'quantity' => $quantity]],
                ], $admin);
                $delivery->dispatch($shipment, $admin);
                $delivery->receive($shipment, ['delivered_on' => $day($ago - 6), 'receiver' => 'Penerima Demo'], $admin);
                $invoice = $billing->invoiceDelivered($order, $day($ago - 6), $admin);
                if ($step < 5) {
                    continue;
                }
                $amount = intdiv((int) DB::table('invoices')->where('id', $invoice)->value('total'), $progress === 'paid' ? 1 : 2);
                $billing->receivePayment($pay($ago - 9) + ['customer_id' => $customer, 'amount' => $amount], [['invoice_id' => $invoice, 'amount' => $amount]], $admin);
            }

            foreach ([['Listrik & air', 'Listrik workshop', 450000, 40], ['Transport', 'Ongkos kirim pesanan', 275000, 18], ['Listrik & air', 'Listrik workshop', 465000, 9]] as [$category, $description, $amount, $ago]) {
                $accounting->recordExpense(['category' => $category, 'description' => $description, 'spent_by' => 'Admin Demo', 'expense_on' => $day($ago), 'amount' => $amount], 'paid', $bank, $admin);
            }
            foreach ([['Kopi Senandika', 'contact', 2500000], ['Teh Rumah Kaca', 'interested', 4200000], ['Bakso Pojok Kota', 'quotation', 3100000], ['Kafe Arunika', 'negotiation', 6800000]] as [$name, $status, $value]) {
                $documents->create('leads', ['owner_id' => $seller, 'pic_id' => $seller, 'name' => $name, 'source' => 'Instagram', 'status' => $status, 'estimated_value' => $value]);
            }
            foreach (['finance.view_cost', 'finance.view_margin', 'finance.view_profit', 'finance.view_ledger'] as $permission) {
                DB::table('user_permissions')->insert(['user_id' => $admin, 'permission' => $permission]);
            }
        });

        $this->command?->info('Akun demo: admin@example.com, sales@example.com, production@example.com. Kata sandi: '.self::PASSWORD);
        $this->command?->warn('Owner (jangan dibagikan): owner@example.com, kata sandi: '.$ownerPassword);
    }

    private function user(string $name, string $role, string $password = self::PASSWORD): int
    {
        $user = new User(['name' => $name, 'email' => $role.'@example.com', 'password' => $password]);
        $user->forceFill(['role' => $role, 'email_verified_at' => now()])->save();

        return $user->id;
    }
}
