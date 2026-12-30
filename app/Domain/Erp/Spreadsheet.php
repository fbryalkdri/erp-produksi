<?php

namespace App\Domain\Erp;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use XMLWriter;
use ZipArchive;

class Spreadsheet
{
    public function report(array $headers, iterable $rows): string
    {
        $directory = storage_path('app/private/.export-'.Str::uuid());
        if (! mkdir($directory, 0700, true)) {
            throw new RuntimeException('Folder ekspor tidak dapat dibuat.');
        }
        $sheet = $directory.'/sheet.xml';
        $archive = $directory.'/report.xlsx';
        try {
            $xml = new XMLWriter;
            $xml->openUri($sheet);
            $xml->startDocument('1.0', 'UTF-8');
            $xml->startElementNS(null, 'worksheet', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $xml->startElement('sheetData');
            $this->row($xml, $headers, []);
            $numeric = array_map(fn (string $header): bool => str_ends_with($header, '(Rp)'), $headers);
            foreach ($rows as $row) {
                $this->row($xml, array_values((array) $row), $numeric);
            }
            $xml->endElement();
            $xml->endElement();
            $xml->endDocument();
            $xml->flush();

            $zip = new ZipArchive;
            if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('File XLSX tidak dapat dibuat.');
            }
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Laporan" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
            $zip->addFile($sheet, 'xl/worksheets/sheet1.xml');
            if (! $zip->close()) {
                throw new RuntimeException('File XLSX gagal diselesaikan.');
            }
            $output = tempnam(storage_path('app/private'), 'report-');
            if ($output === false || ! rename($archive, $output)) {
                throw new RuntimeException('File XLSX tidak dapat disimpan untuk unduhan.');
            }

            return $output;
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function row(XMLWriter $xml, array $values, array $numeric): void
    {
        $xml->startElement('row');
        foreach ($values as $index => $value) {
            $xml->startElement('c');
            if (($numeric[$index] ?? false) && preg_match('/^-?\d{1,15}$/', (string) $value)) {
                $xml->writeElement('v', (string) $value);
            } else {
                $xml->writeAttribute('t', 'inlineStr');
                $xml->startElement('is');
                $value = preg_replace('/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value);
                $xml->writeElement('t', $value);
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endElement();
    }
}
