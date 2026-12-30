<?php

namespace App\Console\Commands;

use App\Domain\Erp\OdooOrders;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Throwable;

class MoveOdooOrders extends Command
{
    protected $signature = 'erp:odoo-orders {owner-email} {--from= : Tanggal awal order Odoo (Y-m-d)} {--dry-run : Hanya tampilkan order yang akan dipindahkan}';

    protected $description = 'Pindahkan order penjualan Odoo menjadi sales order aktif';

    public function handle(OdooOrders $orders): int
    {
        $from = (string) $this->option('from');
        try {
            $valid = CarbonImmutable::createFromFormat('!Y-m-d', $from)->format('Y-m-d') === $from;
        } catch (Throwable) {
            $valid = false;
        }
        if (! $valid) {
            $this->error('Isi --from dengan tanggal format Y-m-d.');

            return self::FAILURE;
        }

        try {
            $pending = $orders->pending($from);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        if ($pending->isEmpty()) {
            $this->info('Tidak ada order Odoo yang perlu dipindahkan.');

            return self::SUCCESS;
        }
        $this->table(['Odoo', 'Customer', 'Tanggal', 'Total'], $pending->map(fn (array $order): array => [
            $order['reference'], $order['customer'], $order['order_date'], number_format($order['total'], 0, ',', '.'),
        ]));
        $this->line($pending->count().' order · total Rp'.number_format($pending->sum('total'), 0, ',', '.'));
        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        if (! $this->input->isInteractive()) {
            $this->error('Pemindahan memerlukan sesi interaktif.');

            return self::FAILURE;
        }
        $owner = User::query()->where(['role' => 'owner', 'active' => true, 'email' => strtolower($this->argument('owner-email'))])->first();
        if (! $owner || ! Hash::check((string) $this->secret('Kata sandi owner'), $owner->password)) {
            $this->error('Autorisasi owner gagal.');

            return self::FAILURE;
        }
        if (! $this->confirm('Buat '.$pending->count().' sales order aktif dari data Odoo di atas?')) {
            return self::FAILURE;
        }

        try {
            $moved = $orders->move($from, $owner->id);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        foreach ($moved as $reference => $number) {
            $this->line($reference.' → '.$number);
        }
        $this->info(count($moved).' order Odoo dipindahkan menjadi sales order aktif.');

        return self::SUCCESS;
    }
}
