<?php

namespace App\Console\Commands;

use App\Domain\Erp\Documents;
use App\Domain\Erp\ProductCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SynchronizeProducts extends Command
{
    protected $signature = 'erp:sync-products {--date= : Tanggal saldo awal stok impor (Y-m-d), default hari ini}';

    protected $description = 'Rapikan katalog produk: nama "nama jenis ukuran", harga dari order terakhir, dan stok impor langsung bisa dipakai';

    public function handle(ProductCatalog $catalog): int
    {
        $actor = DB::table('users')->where(['role' => 'owner', 'active' => true])->orderBy('id')->value('id');
        if ($actor === null) {
            $this->error('Tidak ada owner aktif untuk dicatat sebagai pelaku koreksi.');

            return self::FAILURE;
        }
        $result = $catalog->synchronize($this->option('date') ?: Documents::today(), $actor);

        $this->info("Produk dari data impor dibuat: {$result['created']}");
        $this->info("Nama produk dirapikan: {$result['renamed']}");
        $this->info("Harga jual diisi dari file impor atau order terakhir: {$result['priced']}");
        $this->info("Stok impor diaktifkan: {$result['activated']}");
        foreach ($result['skipped'] as $reason) {
            $this->warn('Dilewati - '.$reason);
        }

        return self::SUCCESS;
    }
}
