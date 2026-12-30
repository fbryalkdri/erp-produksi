<?php

namespace App\Console\Commands;

use App\Domain\Erp\OdooManualImports;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportLegacyPurchases extends Command
{
    protected $signature = 'erp:import-legacy-purchases';

    protected $description = 'Masukkan PO lama hasil impor ke Biaya Operasional sebagai riwayat dengan tahap Selesai';

    public function handle(OdooManualImports $imports): int
    {
        $actor = DB::table('users')->where(['role' => 'owner', 'active' => true])->orderBy('id')->value('id');
        if ($actor === null) {
            $this->error('Tidak ada owner aktif untuk dicatat sebagai pelaku impor.');

            return self::FAILURE;
        }
        $this->info('PO lama masuk ke Biaya Operasional: '.$imports->recordLegacyPurchases($actor));
        $this->info('Tagihan lama masuk ke Tagihan: '.$imports->recordLegacyBills($actor));
        $this->info('Invoice lama yang belum lunas masuk ke Invoice: '.$imports->recordLegacyInvoices($actor));

        return self::SUCCESS;
    }
}
