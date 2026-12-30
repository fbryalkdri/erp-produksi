<?php

namespace App\Domain\Erp;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class OdooWorkbook
{
    private const REQUIRED = [
        'kontak' => ['kontak_id', 'nama', 'peran'],
        'produk_stok' => ['produk_id', 'nama_produk', 'stok_di_tangan', 'stok_bebas', 'stok_dipesan', 'hpp_rata2', 'nilai_stok'],
        'sales_order' => ['no_order', 'tanggal', 'kontak_id', 'pelanggan', 'total', 'status'],
        'purchase_order' => ['no_order', 'tanggal', 'kontak_id', 'pemasok', 'total', 'status'],
        'faktur_penjualan' => ['no_faktur', 'tanggal', 'kontak_id', 'pelanggan', 'total', 'status'],
        'tagihan_pembelian' => ['no_tagihan', 'tanggal', 'kontak_id', 'pemasok', 'total', 'status'],
        'sales_order_detail' => ['no_order', 'baris', 'produk_id', 'qty', 'subtotal'],
        'purchase_order_detail' => ['no_order', 'baris', 'produk_id', 'qty', 'harga_satuan', 'subtotal'],
        'faktur_detail' => ['no_faktur', 'baris', 'subtotal'],
        'tagihan_detail' => ['no_tagihan', 'baris', 'keterangan', 'akun', 'subtotal'],
        'SO_belum_dikirim' => ['no_order', 'produk_id', 'qty_belum_kirim'],
        'SO_belum_difakturkan' => ['no_order', 'produk_id', 'qty_belum_faktur', 'nilai_belum_faktur'],
    ];

    private const KEYS = [
        'kontak' => ['kontak_id'], 'produk_stok' => ['produk_id'], 'sales_order' => ['no_order'],
        'purchase_order' => ['no_order'], 'faktur_penjualan' => ['no_faktur'], 'tagihan_pembelian' => ['no_tagihan'],
        'sales_order_detail' => ['no_order', 'baris'], 'purchase_order_detail' => ['no_order', 'baris'],
        'faktur_detail' => ['no_faktur', 'baris'], 'tagihan_detail' => ['no_tagihan', 'baris'],
        'SO_belum_dikirim' => ['no_order', 'produk_id'], 'SO_belum_difakturkan' => ['no_order', 'produk_id'],
    ];

    public function __construct(private OdooExport $export, private OdooHistory $history, private Audit $audit) {}

    public function inspect(string $path): array
    {
        [$data, $errors] = $this->parse($path);
        $counts = array_map(fn (array $sheet): int => count($sheet['records']), $data);
        $warnings = [];
        $totals = [];
        foreach (['sales_order' => 'sales_order_detail', 'purchase_order' => 'purchase_order_detail',
            'faktur_penjualan' => 'faktur_detail', 'tagihan_pembelian' => 'tagihan_detail'] as $headerName => $detailName) {
            $key = self::KEYS[$headerName][0];
            $details = [];
            foreach ($data[$detailName]['records'] ?? [] as $row) {
                $reference = $row[$key];
                $details[$reference] = ($details[$reference] ?? BigDecimal::zero())->plus($this->amount($row['subtotal'] ?? null, $detailName, $errors));
            }
            $sum = BigDecimal::zero();
            foreach ($data[$headerName]['records'] ?? [] as $row) {
                $reference = $row[$key];
                $amount = $this->amount($row['total'] ?? null, $headerName, $errors);
                $sum = $sum->plus($amount);
                if (! isset($details[$reference])) {
                    $warnings[] = $headerName.' '.$reference.': rincian tidak ditemukan.';
                } elseif (! $amount->isEqualTo($details[$reference])) {
                    $warnings[] = $headerName.' '.$reference.': total '.(string) $amount.' berbeda dari rincian '.(string) $details[$reference].'.';
                }
                unset($details[$reference]);
            }
            foreach (array_keys($details) as $reference) {
                $errors[] = $detailName.' '.$reference.': dokumen induk tidak ditemukan.';
            }
            $totals[$headerName] = (string) $sum;
        }
        $contacts = array_column($data['kontak']['records'] ?? [], null, 'kontak_id');
        $products = array_column($data['produk_stok']['records'] ?? [], null, 'produk_id');
        foreach (['sales_order', 'purchase_order', 'faktur_penjualan', 'tagihan_pembelian'] as $name) {
            foreach ($data[$name]['records'] ?? [] as $row) {
                if (! isset($contacts[$row['kontak_id'] ?? ''])) {
                    $errors[] = $name.' '.($row[self::KEYS[$name][0]] ?? '?').': kontak tidak ditemukan.';
                }
                if ($name === 'faktur_penjualan' && $row['status'] === 'batal' && blank($row['tanggal'] ?? null)) {
                    $warnings[] = 'Faktur batal '.$row['no_faktur'].' tidak memiliki tanggal terbit; disimpan sebagai pengecualian.';
                } elseif (! $this->validDate($row['tanggal'] ?? null)) {
                    $errors[] = $name.' '.($row[self::KEYS[$name][0]] ?? '?').': tanggal tidak valid.';
                }
            }
        }
        $sales = array_column($data['sales_order']['records'] ?? [], null, 'no_order');
        foreach (['SO_belum_dikirim', 'SO_belum_difakturkan'] as $name) {
            foreach ($data[$name]['records'] ?? [] as $row) {
                if (! isset($sales[$row['no_order'] ?? ''])) {
                    $errors[] = $name.' '.($row['no_order'] ?? '?').': order penjualan tidak ditemukan.';
                }
            }
        }
        foreach (['sales_order_detail', 'purchase_order_detail', 'faktur_detail', 'tagihan_detail', 'SO_belum_dikirim', 'SO_belum_difakturkan'] as $name) {
            foreach ($data[$name]['records'] ?? [] as $row) {
                if (filled($row['produk_id'] ?? null) && ! isset($products[$row['produk_id']])) {
                    $errors[] = $name.' '.$row['produk_id'].': produk tidak ditemukan.';
                }
            }
        }
        $stock = BigDecimal::zero();
        foreach ($products as $row) {
            $stock = $stock->plus($this->amount($row['nilai_stok'] ?? null, 'produk_stok', $errors));
            $onHand = $this->amount($row['stok_di_tangan'] ?? null, 'produk_stok', $errors);
            $free = $this->amount($row['stok_bebas'] ?? null, 'produk_stok', $errors);
            $reserved = $this->amount($row['stok_dipesan'] ?? null, 'produk_stok', $errors);
            if (! $onHand->isEqualTo($free->plus($reserved))) {
                $warnings[] = 'produk_stok '.$row['produk_id'].': stok fisik tidak sama dengan stok bebas ditambah stok dipesan.';
            }
        }
        $totals['produk_stok'] = (string) $stock;
        $opening = $data['Saldo Awal 14-12-2026']['records'][0] ?? [];
        if (isset($opening['Persediaan']) && ! $stock->isEqualTo($this->amount($opening['Persediaan'], 'Saldo Awal', $errors))) {
            $warnings[] = 'Usulan saldo awal persediaan berbeda dari total nilai stok.';
        }
        $warnings[] = 'Tagihan berstatus dibayar belum rekonsiliasi belum membuktikan pembayaran bank. Impor tidak membuat pembayaran atau jurnal kas.';

        return compact('counts', 'warnings', 'errors', 'totals');
    }

    public function publish(string $path, int $actor): array
    {
        $preview = $this->inspect($path);
        if ($preview['errors'] !== []) {
            throw new RuntimeException(implode(' ', array_slice($preview['errors'], 0, 10)));
        }
        [$data] = $this->parse($path);
        $checksum = hash_file('sha256', $path);

        return DB::transaction(function () use ($data, $checksum, $actor, $preview): array {
            foreach ($data as $sheet => $source) {
                $dataset = 'migration.'.$sheet;
                $records = $this->records($source['records'], self::KEYS[$sheet] ?? ($sheet === 'Temuan & Catatan' ? [] : ['Tanggal']));
                [$batch] = $this->export->stageRecords($dataset, hash('sha256', $checksum.'|'.$dataset), $source['columns'], $records);
                DB::table('import_batches')->where('id', $batch)->update(['status' => 'published', 'updated_at' => now()]);
            }
            $batches = [];
            foreach ($this->normalized($data) as $dataset => $records) {
                [$batch] = $this->export->stageRecords($dataset, hash('sha256', $checksum.'|'.$dataset), array_keys($records[0]['data'] ?? []), $records);
                $batches[$batch] = false;
            }
            $result = $this->history->publish($batches);
            $this->audit->record($actor, 'import.workbook_published', 'import_batches', null,
                after: ['checksum' => $checksum, 'sheets' => $preview['counts'], 'warnings' => $preview['warnings']]);

            return ['counts' => $preview['counts'], 'new' => $result['new'], 'updated' => $result['updated'],
                'same' => $result['same'], 'kept' => $result['kept']];
        }, 5);
    }

    private function parse(string $path): array
    {
        $sheets = $this->export->workbookSheets($path);
        $errors = [];
        $data = [];
        foreach (self::REQUIRED as $name => $required) {
            if (! isset($sheets[$name])) {
                $errors[] = 'Sheet '.$name.' tidak ada.';

                continue;
            }
            $rows = $sheets[$name];
            $header = array_shift($rows);
            $columns = array_values($header ?? []);
            if (array_diff($required, $columns) !== [] || count($columns) !== count(array_unique($columns))) {
                $errors[] = 'Kolom sheet '.$name.' tidak sesuai.';

                continue;
            }
            $records = [];
            $seen = [];
            foreach ($rows as $number => $cells) {
                $record = [];
                foreach ($header as $letter => $column) {
                    $record[$column] = $cells[$letter] ?? null;
                }
                $keyParts = array_map(fn (string $column): string => trim((string) ($record[$column] ?? '')), self::KEYS[$name]);
                $key = implode('|', $keyParts);
                if (in_array('', $keyParts, true) || isset($seen[$key])) {
                    $errors[] = $name.' baris '.$number.': identitas kosong atau ganda.';
                }
                $seen[$key] = true;
                $records[] = $record;
            }
            $data[$name] = compact('columns', 'records');
        }
        if (! isset($sheets['Saldo Awal 14-12-2026'])) {
            $errors[] = 'Sheet Saldo Awal 14-12-2026 tidak ada.';
        } else {
            if (! str_starts_with($sheets['Saldo Awal 14-12-2026'][1]['A'] ?? '', 'Usulan Saldo Awal per 14 Desember 2026')) {
                $errors[] = 'Tanggal sheet saldo awal berbeda dari 14 Desember 2026.';
            }
            $values = ['Tanggal' => '2026-12-14'];
            foreach ($sheets['Saldo Awal 14-12-2026'] as $row) {
                if (in_array($row['A'] ?? '', ['Kas & Bank', 'Piutang usaha', 'Persediaan', 'Aset tetap', 'Utang usaha', 'Pasiva lain-lain'], true)) {
                    $values[$row['A']] = $row['C'] ?? null;
                }
            }
            if (count($values) !== 7) {
                $errors[] = 'Usulan saldo awal tidak lengkap.';
            }
            $data['Saldo Awal 14-12-2026'] = ['columns' => array_keys($values), 'records' => [$values]];
        }
        if (! isset($sheets['Temuan & Catatan'])) {
            $errors[] = 'Sheet Temuan & Catatan tidak ada.';
        } else {
            $rows = $sheets['Temuan & Catatan'];
            $header = array_shift($rows);
            $records = [];
            foreach ($rows as $cells) {
                $record = [];
                foreach ($header as $letter => $column) {
                    $record[$column] = $cells[$letter] ?? null;
                }
                $records[] = $record;
            }
            $data['Temuan & Catatan'] = ['columns' => array_values($header), 'records' => $records];
        }

        return [$data, $errors];
    }

    private function amount(?string $value, string $sheet, array &$errors): BigDecimal
    {
        $value = trim((string) $value);
        if ($value === '' || $value === '-') {
            return BigDecimal::zero();
        }
        if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/D', $value) !== 1) {
            $errors[] = $sheet.': nilai angka tidak valid.';

            return BigDecimal::zero();
        }

        return BigDecimal::of($value);
    }

    private function validDate(?string $value): bool
    {
        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?: (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)?$/D', $value, $parts) !== 1) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function records(array $rows, array $keys): array
    {
        return array_map(fn (array $row, int $index): array => ['key' => $keys === [] ? (string) ($index + 1) : implode('|', array_map(fn (string $key): string => (string) ($row[$key] ?? ''), $keys)), 'data' => $row], $rows, array_keys($rows));
    }

    private function normalized(array $data): array
    {
        $result = ['vendor.contacts' => [], 'contact.contacts' => [], 'product.product' => [], 'sale.order' => [],
            'purchase.legacy' => [], 'invoice.excluded' => [], 'opening.proposal' => []];
        foreach ($data['kontak']['records'] as $row) {
            $role = $row['peran'] ?? '';
            if (str_contains($role, 'pemasok')) {
                $result['vendor.contacts'][] = ['key' => $row['kontak_id'], 'data' => ['Kode Lama' => $row['kontak_id'], 'Nama' => $row['nama'],
                    'Email' => $row['email'] ?? null, 'Telepon' => $row['telepon'] ?? null]];
            }
            if ($role !== 'pemasok') {
                $result['contact.contacts'][] = ['key' => $row['kontak_id'], 'data' => ['Kode Lama' => $row['kontak_id'], 'Nama' => $row['nama'],
                    'Peran' => $role, 'Email' => $row['email'] ?? null, 'Telepon' => $row['telepon'] ?? null]];
            }
        }
        foreach ($data['produk_stok']['records'] as $row) {
            $result['product.product'][] = ['key' => $row['nama_produk'], 'data' => ['Nama Tampilan' => $row['nama_produk'],
                'Kuantitas Di Tangan' => $row['stok_di_tangan'] ?: '0', 'Free To Use Quantity' => $row['stok_bebas'] ?: '0',
                'Rata-Rata Ongkos' => $row['hpp_rata2'] ?: '0', 'Nilai Total' => $row['nilai_stok'] ?: '0',
                'Barang Masuk' => '0', 'Keluar' => '0']];
        }
        foreach ($data['sales_order']['records'] as $row) {
            $result['sale.order'][] = ['key' => $row['no_order'], 'data' => ['Referensi Order' => $row['no_order'],
                'Tanggal Pembuatan' => $row['tanggal'], 'Pelanggan' => $row['pelanggan'], 'Penjual' => $row['sales'] ?? null,
                'Total' => $row['total'], 'Status' => $row['status'] === 'order' ? 'Order Penjualan' : 'Penawaran']];
        }
        foreach ($data['purchase_order']['records'] as $row) {
            $result['purchase.legacy'][] = ['key' => $row['no_order'], 'data' => ['No Order' => $row['no_order'],
                'Tanggal' => $row['tanggal'], 'Kode Pemasok' => $row['kontak_id'], 'Pemasok' => $row['pemasok'],
                'Total' => $row['total'], 'Status' => 'Order']];
        }
        foreach ($data['faktur_penjualan']['records'] as $row) {
            if ($row['status'] === 'batal' || ($row['status'] === 'lunas' && (float) $row['total'] === 0.0)) {
                $result['invoice.excluded'][] = ['key' => $row['no_faktur'], 'data' => ['No Faktur' => $row['no_faktur'],
                    'Tanggal' => $row['tanggal'], 'Jatuh Tempo' => $row['jatuh_tempo'] ?? null,
                    'Pelanggan' => $row['pelanggan'], 'Total' => $row['total'], 'Status' => $row['status'],
                    'Alasan' => 'Faktur batal atau bernilai nol']];
            }
        }
        $opening = $data['Saldo Awal 14-12-2026']['records'][0];
        $result['opening.proposal'][] = ['key' => $opening['Tanggal'], 'data' => $opening];

        return $result;
    }
}
