<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

class OdooStagingTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_and_repeated_stage_never_post_ledger_transactions(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'erp-odoo-');
        try {
            $workbook = new ZipArchive;
            $workbook->open($file, ZipArchive::OVERWRITE);
            $workbook->addFromString('xl/worksheets/sheet1.xml', <<<'XML'
                <worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>
                    <row r="1">
                        <c r="A1" t="inlineStr"><is><t>Referensi Order</t></is></c>
                        <c r="B1" t="inlineStr"><is><t>Tanggal Pembuatan</t></is></c>
                        <c r="C1" t="inlineStr"><is><t>Pelanggan</t></is></c>
                        <c r="D1" t="inlineStr"><is><t>Penjual</t></is></c>
                        <c r="E1" t="inlineStr"><is><t>Total</t></is></c>
                        <c r="F1" t="inlineStr"><is><t>Status</t></is></c>
                    </row>
                    <row r="8"><c r="A8" t="inlineStr"><is><t>SO-UJI</t></is></c><c r="C8" t="inlineStr"><is><t>Customer sintetis</t></is></c><c r="E8"><v>1000000</v></c></row>
                </sheetData></worksheet>
                XML);
            $workbook->close();

            $this->artisan('erp:odoo', ['files' => [$file]])->assertSuccessful();
            $this->assertDatabaseCount('import_batches', 0);
            $this->artisan('erp:odoo', ['files' => [$file], '--stage' => true])->assertSuccessful();
            $this->artisan('erp:odoo', ['files' => [$file], '--stage' => true])->assertSuccessful();
            $this->assertDatabaseCount('import_batches', 1);
            $this->assertDatabaseHas('import_rows', ['row_number' => 8]);
            $this->assertDatabaseCount('import_rows', 1);
            $encrypted = DB::table('import_rows')->value('encrypted_payload');
            $this->assertStringNotContainsString('Customer sintetis', $encrypted);
            $this->assertSame('1000000', json_decode(Crypt::decryptString($encrypted), true)['Total']);
            $this->assertDatabaseCount('journal_entries', 0);
            $this->assertDatabaseCount('sales_orders', 0);
        } finally {
            unlink($file);
        }
    }
}
