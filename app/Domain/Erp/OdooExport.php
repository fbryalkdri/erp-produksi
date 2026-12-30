<?php

namespace App\Domain\Erp;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use ZipArchive;

class OdooExport
{
    private const FORMATS = [
        'product.product' => ['Nama Tampilan', 'Kuantitas Di Tangan', 'Free To Use Quantity', 'Rata-Rata Ongkos', 'Nilai Total', 'Barang Masuk', 'Keluar'],
        'sale.order' => ['Referensi Order', 'Tanggal Pembuatan', 'Pelanggan', 'Penjual', 'Total', 'Status'],
        'account.journal' => ['ID', 'Nama Jurnal', 'Jenis'],
        'account.move' => ['Nomor', 'Rekanan', 'Tanggal Faktur/Tagihan', 'Batas Waktu', 'Total dalam Mata Uang yang Ditanda-Tangani', 'Jumlah Belum Bayar Ditandatangani'],
        'vendor.contacts' => ['Nama', 'Kode Lama', 'Kategori'],
        'contact.contacts' => ['Kode Lama', 'Nama', 'Peran'],
        'purchase.legacy' => ['No Order', 'Tanggal', 'Kode Pemasok', 'Pemasok', 'Total', 'Status'],
        'invoice.excluded' => ['No Faktur', 'Tanggal', 'Jatuh Tempo', 'Pelanggan', 'Total', 'Status', 'Alasan'],
        'opening.proposal' => ['Tanggal', 'Kas & Bank', 'Piutang usaha', 'Persediaan', 'Aset tetap', 'Utang usaha', 'Pasiva lain-lain'],
    ];

    /**
     * Column titles the system itself uses, read as the old export's titles.
     *
     * @var array<string, string>
     */
    private const ALIASES = ['Vendor' => 'Pemasok', 'Kode Vendor' => 'Kode Pemasok'];

    public function __construct(private Audit $audit) {}

    /** @return array<string, array<int, array<string, string>>> */
    public function workbookSheets(string $path): array
    {
        if (! is_file($path) || ! is_readable($path) || filesize($path) > 20_000_000) {
            throw new RuntimeException('File XLSX harus dapat dibaca dan berukuran paling besar 20 MB.');
        }
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('File bukan workbook XLSX yang dapat dibaca.');
        }
        try {
            $workbook = $this->xml($archive, 'xl/workbook.xml');
            $relations = $this->xml($archive, 'xl/_rels/workbook.xml.rels');
            $targets = [];
            foreach ($relations->query('/*[local-name()="Relationships"]/*[local-name()="Relationship"]') as $relation) {
                $target = ltrim($relation->getAttribute('Target'), '/');
                if (! str_starts_with($target, 'xl/')) {
                    $target = 'xl/'.$target;
                }
                if (preg_match('~^xl/worksheets/[A-Za-z0-9._-]+\.xml$~D', $target) === 1) {
                    $targets[$relation->getAttribute('Id')] = $target;
                }
            }
            $sheets = [];
            foreach ($workbook->query('/x:workbook/x:sheets/x:sheet') as $sheet) {
                $name = $sheet->getAttribute('name');
                $relation = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                if (isset($sheets[$name]) || ! isset($targets[$relation])) {
                    throw new RuntimeException('Nama atau referensi sheet XLSX tidak valid.');
                }
                $sheets[$name] = $this->readWorkbook($archive, $targets[$relation]);
            }

            return $sheets;
        } finally {
            $archive->close();
        }
    }

    /** @param array<int, array{key: string, data: array<string, string|null>}> $records */
    public function stageRecords(string $dataset, string $checksum, array $columns, array $records): array
    {
        return $this->stage($dataset, $checksum, $columns, $records);
    }

    public function inspect(string $path, bool $stage): array
    {
        if (! is_file($path) || ! is_readable($path) || filesize($path) > 20_000_000) {
            throw new RuntimeException('File XLSX harus dapat dibaca dan berukuran paling besar 20 MB.');
        }
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('File bukan workbook XLSX yang dapat dibaca.');
        }
        try {
            if ($archive->locateName('xl/workbook.xml') !== false) {
                $workbook = $this->xml($archive, 'xl/workbook.xml');
                $sheetNames = [];
                foreach ($workbook->query('/x:workbook/x:sheets/x:sheet') as $sheet) {
                    $sheetNames[] = $sheet->getAttribute('name');
                }
                if (in_array('purchase_order_detail', $sheetNames, true) && in_array('tagihan_detail', $sheetNames, true)) {
                    throw new RuntimeException('Workbook lengkap harus diunggah melalui formulir Workbook migrasi lengkap agar 14 sheet diperiksa.');
                }
            }
            $rows = $this->readWorkbook($archive, $this->contactsSheetPath($archive) ?? 'xl/worksheets/sheet1.xml');
            $date1904 = false;
            if ($archive->locateName('xl/workbook.xml') !== false) {
                $workbook = $this->xml($archive, 'xl/workbook.xml');
                $date1904 = in_array($workbook->evaluate('string(/x:workbook/x:workbookPr/@date1904)'), ['1', 'true'], true);
            }
        } finally {
            $archive->close();
        }

        if (str_starts_with(trim($rows[array_key_first($rows)]['A'] ?? ''), 'Saldo Awal per ')) {
            $rows = $this->openingRows($rows);
        }

        $columns = $rows[array_key_first($rows)] ?? [];
        if ($rows !== []) {
            unset($rows[array_key_first($rows)]);
        }
        foreach (self::ALIASES as $alias => $column) {
            $position = array_search($alias, $columns, true);
            if ($position !== false && ! in_array($column, $columns, true)) {
                $columns[$position] = $column;
            }
        }
        if (! $columns || count($columns) !== count(array_unique($columns, SORT_STRING))) {
            throw new RuntimeException('Judul kolom kosong atau duplikat.');
        }
        $migrationContacts = array_diff(['kontak_id', 'nama', 'peran'], $columns) === [];
        $dataset = $migrationContacts ? ['kontak_id', 'nama', 'peran'] : collect(self::FORMATS)->first(fn (array $required): bool => array_diff($required, $columns) === []);
        $datasetName = $migrationContacts ? 'vendor.contacts' : ($dataset ? array_search($dataset, self::FORMATS, true) : false);
        if ($datasetName === false) {
            throw new RuntimeException('Kolom file tidak cocok dengan format impor yang didukung.');
        }

        $keys = [];
        $records = [];
        $errors = [];
        $keyColumn = array_search($datasetName === 'vendor.contacts' && ! $migrationContacts ? 'Kode Lama' : $dataset[0], $columns, true);
        foreach ($rows as $rowNumber => $cells) {
            $fields = array_combine(array_values($columns), array_map(fn (string $column): ?string => $cells[$column] ?? null, array_keys($columns)));
            if ($migrationContacts) {
                if (! in_array('pemasok', array_map('trim', explode(',', mb_strtolower($fields['peran'] ?? ''))), true)) {
                    continue;
                }
                $fields = [
                    'Kode Lama' => $fields['kontak_id'], 'Nama' => $fields['nama'],
                    'Email' => $fields['email'] ?? null, 'Telepon' => $fields['telepon'] ?? null,
                ];
            }
            $sourceKey = trim((string) ($cells[$keyColumn] ?? ''));
            if ($sourceKey === '') {
                $errors[] = 'Baris '.$rowNumber.': identitas sumber kosong.';

                continue;
            }
            if (isset($keys[$sourceKey])) {
                $errors[] = 'Baris '.$rowNumber.': identitas sama dengan baris '.$keys[$sourceKey].'.';

                continue;
            }
            $keys[$sourceKey] = $rowNumber;
            $records[$rowNumber] = [
                'key' => $sourceKey,
                'data' => $fields,
            ];
        }

        $checksum = hash_file('sha256', $path);
        $result = ['dataset' => $datasetName, 'rows' => count($records), 'checksum' => $checksum, 'errors' => $errors, 'batch' => null, 'existing' => false, 'date1904' => $date1904];
        if ($stage && $errors === []) {
            [$result['batch'], $result['existing']] = $this->stage($datasetName, $checksum, array_values($columns), $records);
        }

        return $result;
    }

    private function openingRows(array $rows): array
    {
        if (($rows[4]['A'] ?? null) !== 'Akun' || ($rows[4]['B'] ?? null) !== 'Usulan saldo awal (Rp)') {
            throw new RuntimeException('Judul kolom saldo awal tidak sesuai.');
        }
        $title = trim($rows[1]['A'] ?? '');
        if (preg_match('/^Saldo Awal per (\d{1,2}) ([A-Za-z]+) (\d{4}) - /', $title, $parts) !== 1) {
            throw new RuntimeException('Tanggal saldo awal tidak dapat dibaca.');
        }
        $months = ['Januari' => 1, 'Februari' => 2, 'Maret' => 3, 'April' => 4, 'Mei' => 5, 'Juni' => 6,
            'Juli' => 7, 'Agustus' => 8, 'September' => 9, 'Oktober' => 10, 'November' => 11, 'Desember' => 12];
        $month = $months[$parts[2]] ?? null;
        if ($month === null || ! checkdate($month, (int) $parts[1], (int) $parts[3])) {
            throw new RuntimeException('Tanggal saldo awal tidak valid.');
        }
        $columns = self::FORMATS['opening.proposal'];
        $values = ['Tanggal' => sprintf('%04d-%02d-%02d', (int) $parts[3], $month, (int) $parts[1])];
        foreach (array_slice($columns, 1) as $account) {
            $matches = array_filter($rows, fn (array $row): bool => ($row['A'] ?? null) === $account);
            if (count($matches) !== 1 || ! array_key_exists('B', reset($matches))) {
                throw new RuntimeException('Nilai usulan '.$account.' belum tersedia.');
            }
            $values[$account] = reset($matches)['B'];
        }
        $letters = range('A', 'G');

        return [1 => array_combine($letters, $columns), 2 => array_combine($letters, array_values($values))];
    }

    private function readWorkbook(ZipArchive $archive, string $sheetPath): array
    {
        $sheet = $this->xml($archive, $sheetPath);
        $shared = [];
        if ($archive->locateName('xl/sharedStrings.xml') !== false) {
            $strings = $this->xml($archive, 'xl/sharedStrings.xml');
            foreach ($strings->query('/x:sst/x:si') as $node) {
                $shared[] = $this->stringText($strings, './/x:t', $node);
            }
        }

        $rows = [];
        foreach ($sheet->query('/x:worksheet/x:sheetData/x:row') as $node) {
            $cells = [];
            foreach ($sheet->query('x:c', $node) as $cell) {
                $address = $cell->getAttribute('r');
                if (! preg_match('/^([A-Z]+)[0-9]+$/', $address, $matches)) {
                    throw new RuntimeException('Referensi sel XLSX tidak valid.');
                }
                $raw = $sheet->evaluate('string(x:v)', $cell);
                $value = match ($cell->getAttribute('t')) {
                    'inlineStr' => $this->stringText($sheet, 'x:is//x:t', $cell),
                    's' => $shared[$raw] ?? throw new RuntimeException('Referensi teks XLSX tidak valid.'),
                    default => $raw,
                };
                if ($value !== '') {
                    $cells[$matches[1]] = $value;
                }
            }
            if ($cells !== []) {
                $rows[(int) $node->getAttribute('r')] = $cells;
            }
        }

        return $rows;
    }

    private function contactsSheetPath(ZipArchive $archive): ?string
    {
        if ($archive->locateName('xl/workbook.xml') === false || $archive->locateName('xl/_rels/workbook.xml.rels') === false) {
            return null;
        }
        $workbook = $this->xml($archive, 'xl/workbook.xml');
        $relationId = null;
        foreach ($workbook->query('/x:workbook/x:sheets/x:sheet') as $sheet) {
            if (mb_strtolower($sheet->getAttribute('name')) === 'kontak') {
                $relationId = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');

                break;
            }
        }
        if ($relationId === null) {
            return null;
        }
        $relations = $this->xml($archive, 'xl/_rels/workbook.xml.rels');
        foreach ($relations->query('/*[local-name()="Relationships"]/*[local-name()="Relationship"]') as $relation) {
            if ($relation->getAttribute('Id') !== $relationId) {
                continue;
            }
            $target = ltrim($relation->getAttribute('Target'), '/');
            if (! str_starts_with($target, 'xl/')) {
                $target = 'xl/'.$target;
            }
            if (preg_match('~^xl/worksheets/[A-Za-z0-9._-]+\.xml$~D', $target) !== 1) {
                throw new RuntimeException('Referensi lembar kontak XLSX tidak valid.');
            }

            return $target;
        }

        throw new RuntimeException('Lembar kontak XLSX tidak ditemukan.');
    }

    private function xml(ZipArchive $archive, string $name): DOMXPath
    {
        $entry = $archive->statName($name);
        if (! $entry || $entry['size'] > 24_000_000) {
            throw new RuntimeException('Lembar XLSX hilang atau melebihi batas ukuran.');
        }
        $content = $archive->getFromName($name);
        $document = new DOMDocument;
        if ($content === false || str_contains($content, '<!DOCTYPE') || ! @$document->loadXML($content, LIBXML_NONET)) {
            throw new RuntimeException('Isi XML workbook tidak valid.');
        }
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return $xpath;
    }

    private function stringText(DOMXPath $xpath, string $query, DOMElement $node): string
    {
        $value = '';
        foreach ($xpath->query($query, $node) as $text) {
            $value .= $text->textContent;
        }

        return $value;
    }

    private function stage(string $dataset, string $checksum, array $columns, array $records): array
    {
        return DB::transaction(function () use ($dataset, $checksum, $columns, $records): array {
            $now = now();
            $inserted = DB::table('import_batches')->insertOrIgnore([
                'source' => 'odoo', 'dataset' => $dataset, 'checksum' => $checksum, 'row_count' => count($records),
                'columns' => json_encode($columns, JSON_THROW_ON_ERROR), 'status' => 'staged', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $batch = DB::table('import_batches')->where('checksum', $checksum)->value('id');
            if (! $inserted) {
                return [$batch, true];
            }

            foreach (array_chunk($records, 50, true) as $chunk) {
                $data = [];
                foreach ($chunk as $row => $record) {
                    $data[] = [
                        'import_batch_id' => $batch, 'row_number' => $row,
                        'source_key_hash' => hash_hmac('sha256', $dataset.'|'.$record['key'], config('app.key')),
                        'encrypted_payload' => Crypt::encryptString(json_encode($record['data'], JSON_THROW_ON_ERROR)),
                    ];
                }
                DB::table('import_rows')->insert($data);
            }
            $this->audit->record(null, 'import.staged', 'import_batches', $batch, after: ['dataset' => $dataset, 'rows' => count($records)]);

            return [$batch, false];
        }, 5);
    }
}
