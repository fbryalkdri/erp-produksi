<?php

namespace App\Console\Commands;

use App\Domain\Erp\OdooExport;
use App\Domain\Erp\OdooHistory;
use Illuminate\Console\Command;
use RuntimeException;

class InspectOdooExport extends Command
{
    protected $signature = 'erp:odoo {files* : Path workbook XLSX}
        {--stage : Simpan baris terenkripsi di staging}
        {--publish : Tampilkan data di modul ERP dan daftarkan nama customer dari ekspor penjualan}';

    protected $description = 'Validasi dan impor data Odoo dari workbook XLSX';

    public function handle(OdooExport $export, OdooHistory $history): int
    {
        $failed = false;
        $publish = $this->option('publish');
        $batches = [];
        foreach ($this->argument('files') as $path) {
            try {
                $result = $export->inspect($path, $publish || $this->option('stage'));
            } catch (RuntimeException $exception) {
                $this->error(basename($path).' · '.$exception->getMessage());
                $failed = true;

                continue;
            }
            $this->line(sprintf('%s · %d baris valid · %s', $result['dataset'], $result['rows'], $result['checksum']));
            if ($result['batch']) {
                $this->line('Batch '.$result['batch'].($result['existing'] ? ' sudah tersedia' : ' tersimpan'));
                $batches[$result['batch']] = $result['date1904'];
            }
            if ($result['errors'] !== []) {
                $this->error(implode(PHP_EOL, $result['errors']));
                $failed = true;
            }
        }

        if ($publish && ! $failed) {
            try {
                $result = $history->publish($batches);
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
            $this->info(sprintf('Data ERP: %d baris diperiksa, %d baru, %d diperbarui, %d sama, %d tidak ditimpa, %d customer baru.',
                $result['rows'], $result['new'], $result['updated'], $result['same'], $result['kept'], $result['customers']));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
