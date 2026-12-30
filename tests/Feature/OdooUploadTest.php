<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipArchive;

class OdooUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_upload_product_xlsx_and_reupload_is_idempotent(): void
    {
        $path = $this->productWorkbook();
        try {
            $sales = User::factory()->create(['role' => 'sales']);
            $this->actingAs($sales)->withSession(['erp_session_version' => 0]);
            $this->get(route('odoo-import.index'))->assertForbidden();
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertForbidden();

            $admin = User::factory()->create(['role' => 'owner']);
            $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
            $this->get(route('odoo-import.index'))->assertOk()->assertSee('Unggah dan impor');
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])
                ->assertRedirect(route('odoo-import.index'))->assertSessionHasNoErrors();

            $this->assertDatabaseCount('import_batches', 1);
            $this->assertDatabaseHas('import_batches', ['dataset' => 'product.product', 'status' => 'published', 'row_count' => 1]);
            $this->assertDatabaseHas('products', ['sku' => 'CUP-INJECT-PP-12-OZ-DATAR-HITAM', 'type' => 'raw', 'sale_price' => 0]);
            $this->get(route('master.index', 'products'))->assertOk()->assertSee('Cup Inject PP Datar Hitam 12 oz');
            $this->get(route('odoo-import.index'))->assertOk()->assertSee('Varian Produk')->assertSee('Diterbitkan');

            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])
                ->assertRedirect(route('odoo-import.index'))->assertSessionHasNoErrors();
            $this->assertDatabaseCount('import_batches', 1);
            $this->assertDatabaseCount('products', 1);
            $this->assertSame(1, DB::table('audit_logs')->where('action', 'import.product_auto_completed')->count());
        } finally {
            unlink($path);
        }
    }

    public function test_invalid_file_prevents_every_file_in_the_upload_from_being_published(): void
    {
        $good = $this->productWorkbook();
        $bad = tempnam(sys_get_temp_dir(), 'erp-invalid-');
        file_put_contents($bad, 'bukan workbook');
        try {
            $owner = User::factory()->create(['role' => 'owner']);
            $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($good), $this->upload($bad)]])
                ->assertSessionHasErrors('files.1');
            $this->assertDatabaseCount('import_batches', 0);
            $this->assertDatabaseCount('products', 0);
        } finally {
            unlink($good);
            unlink($bad);
        }
    }

    public function test_financial_workbook_requires_finance_access_and_owner_can_import_it(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'erp-journal-');
        $archive = new ZipArchive;
        $archive->open($path, ZipArchive::OVERWRITE);
        $archive->addFromString('xl/worksheets/sheet1.xml', <<<'XML'
            <worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>
                <row r="1">
                    <c r="A1" t="inlineStr"><is><t>ID</t></is></c>
                    <c r="B1" t="inlineStr"><is><t>Nama Jurnal</t></is></c>
                    <c r="C1" t="inlineStr"><is><t>Jenis</t></is></c>
                </row>
                <row r="2">
                    <c r="A2" t="inlineStr"><is><t>odoo.journal.1</t></is></c>
                    <c r="B2" t="inlineStr"><is><t>Jurnal penjualan</t></is></c>
                    <c r="C2" t="inlineStr"><is><t>Penjualan</t></is></c>
                </row>
            </sheetData></worksheet>
            XML);
        $archive->close();
        try {
            $admin = User::factory()->create(['role' => 'admin']);
            $this->actingAs($admin)->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertForbidden();
            $this->assertDatabaseCount('import_batches', 0);

            $owner = User::factory()->create(['role' => 'owner']);
            $this->actingAs($owner)->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])
                ->assertRedirect(route('odoo-import.index'))->assertSessionHasNoErrors();
            $this->assertDatabaseHas('import_batches', ['dataset' => 'account.journal', 'status' => 'published']);
        } finally {
            unlink($path);
        }
    }

    public function test_owner_can_upload_vendors_reupload_without_duplicates_and_keep_manual_changes(): void
    {
        $initial = $this->vendorWorkbook([
            ['Nama' => 'Humaira', 'Kode Lama' => 'C0063', 'Aktif' => 'Ya'],
            ['Nama' => 'Humaira', 'Kode Lama' => 'C0064', 'Aktif' => 'Ya'],
            ['Nama' => 'Vendor Satu', 'Kode Lama' => 'C0144', 'Email' => 'lama@example.com', 'Aktif' => 'Ya'],
        ]);
        $changed = $this->vendorWorkbook([
            ['Nama' => 'Humaira', 'Kode Lama' => 'C0063', 'Aktif' => 'Ya'],
            ['Nama' => 'Humaira', 'Kode Lama' => 'C0064', 'Aktif' => 'Ya'],
            ['Nama' => 'Vendor Satu', 'Kode Lama' => 'C0144', 'Email' => 'baru@example.com', 'Aktif' => 'Ya'],
        ]);
        $later = $this->vendorWorkbook([
            ['Nama' => 'Humaira', 'Kode Lama' => 'C0063', 'Aktif' => 'Ya'],
            ['Nama' => 'Humaira', 'Kode Lama' => 'C0064', 'Aktif' => 'Ya'],
            ['Nama' => 'Vendor Satu', 'Kode Lama' => 'C0144', 'Email' => 'odoo@example.com', 'Aktif' => 'Ya'],
        ]);
        try {
            $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
            $this->get(route('master.index', ['module' => 'vendors']))->assertOk()->assertSee('Unggah vendor XLSX');
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($initial)]])
                ->assertRedirect(route('odoo-import.index'))->assertSessionHasNoErrors();
            $this->assertDatabaseCount('vendors', 3);
            $this->assertSame(2, DB::table('vendors')->where('name', 'Humaira')->count());
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($initial)]])->assertSessionHasNoErrors();
            $this->assertDatabaseCount('vendors', 3);
            $this->assertDatabaseCount('import_batches', 1);

            $humaira = DB::table('odoo_history_records')->where('dataset', 'vendor.contacts')->where('reference', 'C0064')->value('vendor_id');
            $this->delete(route('master.destroy', ['module' => 'vendors', 'id' => $humaira]))
                ->assertRedirect(route('master.index', ['module' => 'vendors']));
            $this->assertDatabaseCount('vendors', 2);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($initial)]])->assertSessionHasNoErrors();
            $this->assertDatabaseCount('vendors', 3);

            $this->post(route('odoo-import.store'), ['files' => [$this->upload($changed)]])->assertSessionHasNoErrors();
            $ronny = DB::table('vendors')->where('name', 'Vendor Satu')->first();
            $this->assertSame('baru@example.com', $ronny->email);
            $this->put(route('master.update', ['module' => 'vendors', 'id' => $ronny->id]), [
                'name' => 'Vendor Satu', 'email' => 'manual@example.com', 'active' => 1,
            ])->assertRedirect(route('master.index', ['module' => 'vendors']))->assertSessionHasNoErrors();
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($later)]])
                ->assertRedirect(route('odoo-import.index'))->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'tidak ditimpa'));
            $this->assertSame('manual@example.com', DB::table('vendors')->where('id', $ronny->id)->value('email'));
            $this->assertDatabaseCount('vendors', 3);
        } finally {
            unlink($initial);
            unlink($changed);
            unlink($later);
        }
    }

    public function test_migration_workbook_imports_only_supplier_contacts_and_matches_existing_vendor(): void
    {
        $path = $this->contactsWorkbook();
        try {
            $existing = DB::table('vendors')->insertGetId(['name' => 'Vendor Satu', 'email' => 'manual@example.com', 'created_at' => now(), 'updated_at' => now()]);
            $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])
                ->assertRedirect(route('odoo-import.index'))->assertSessionHasNoErrors();

            $this->assertDatabaseCount('vendors', 2);
            $this->assertDatabaseMissing('vendors', ['name' => 'Hanya Pelanggan']);
            $this->assertDatabaseHas('vendors', ['id' => $existing, 'email' => 'manual@example.com']);
            $this->assertDatabaseHas('vendors', ['name' => 'Shopee']);
            $this->assertDatabaseHas('import_batches', ['dataset' => 'vendor.contacts', 'row_count' => 2]);
            $this->assertDatabaseHas('odoo_history_records', ['dataset' => 'vendor.contacts', 'vendor_id' => $existing, 'source_status' => 'existing']);
            $this->get(route('odoo-import.index'))->assertOk()->assertSee('Vendor');
        } finally {
            unlink($path);
        }
    }

    public function test_contacts_sheet_keeps_vendor_fields_that_are_absent_from_the_workbook(): void
    {
        $vendorFile = $this->vendorWorkbook([[
            'Nama' => 'Vendor Satu', 'Kode Lama' => 'C0144', 'Kontak' => 'Pak Vendor Satu',
            'Alamat' => 'Kota Contoh', 'Aktif' => 'Tidak', 'Email' => 'lama@example.com',
        ]]);
        $contactsFile = $this->contactsWorkbook();
        try {
            $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($vendorFile)]])->assertSessionHasNoErrors();
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($contactsFile)]])->assertSessionHasNoErrors();

            $this->assertDatabaseCount('vendors', 2);
            $this->assertDatabaseHas('vendors', [
                'name' => 'Vendor Satu', 'email' => 'odoo@example.com', 'contact' => 'Pak Vendor Satu',
                'address' => 'Kota Contoh', 'active' => false,
            ]);
        } finally {
            unlink($vendorFile);
            unlink($contactsFile);
        }
    }

    public function test_invalid_vendor_email_rolls_back_import_and_sales_cannot_upload(): void
    {
        $path = $this->vendorWorkbook([['Nama' => 'Pemasok', 'Kode Lama' => 'C0001', 'Email' => 'bukan-email', 'Aktif' => 'Ya']]);
        try {
            $this->actingAs(User::factory()->create(['role' => 'sales']))->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertForbidden();
            $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])->assertSessionHasErrors('files');
            $this->assertDatabaseCount('vendors', 0);
            $this->assertDatabaseCount('import_batches', 0);
        } finally {
            unlink($path);
        }
    }

    public function test_vendor_upload_explains_missing_migration_before_writing_data(): void
    {
        $path = $this->vendorWorkbook([['Nama' => 'Wesi Kusi', 'Kode Lama' => 'C0197', 'Aktif' => 'Ya']]);
        try {
            $this->actingAs(User::factory()->create(['role' => 'owner']))->withSession(['erp_session_version' => 0]);
            Schema::shouldReceive('hasColumn')->once()->with('odoo_history_records', 'vendor_id')->andReturn(false);

            $this->post(route('odoo-import.store'), ['files' => [$this->upload($path)]])
                ->assertSessionHasErrors('files');
            $this->assertDatabaseCount('vendors', 0);
            $this->assertDatabaseCount('import_batches', 0);
        } finally {
            unlink($path);
        }
    }

    private function upload(string $path): UploadedFile
    {
        return new UploadedFile($path, 'varian-produk.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function productWorkbook(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'erp-product-');
        $archive = new ZipArchive;
        $archive->open($path, ZipArchive::OVERWRITE);
        $archive->addFromString('xl/worksheets/sheet1.xml', <<<'XML'
            <worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>
                <row r="1">
                    <c r="A1" t="inlineStr"><is><t>Nama Tampilan</t></is></c>
                    <c r="B1" t="inlineStr"><is><t>Kuantitas Di Tangan</t></is></c>
                    <c r="C1" t="inlineStr"><is><t>Free To Use Quantity</t></is></c>
                    <c r="D1" t="inlineStr"><is><t>Rata-Rata Ongkos</t></is></c>
                    <c r="E1" t="inlineStr"><is><t>Nilai Total</t></is></c>
                    <c r="F1" t="inlineStr"><is><t>Barang Masuk</t></is></c>
                    <c r="G1" t="inlineStr"><is><t>Keluar</t></is></c>
                </row>
                <row r="2">
                    <c r="A2" t="inlineStr"><is><t>CUP INJECT PP 12 OZ DATAR HITAM</t></is></c>
                    <c r="B2"><v>1600</v></c><c r="C2"><v>1600</v></c>
                    <c r="D2"><v>530</v></c><c r="E2"><v>848000</v></c>
                    <c r="F2"><v>0</v></c><c r="G2"><v>0</v></c>
                </row>
            </sheetData></worksheet>
            XML);
        $archive->close();

        return $path;
    }

    private function vendorWorkbook(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'erp-vendor-');
        $archive = new ZipArchive;
        $archive->open($path, ZipArchive::OVERWRITE);
        $archive->addFromString('xl/worksheets/sheet1.xml', $this->sheetXml(
            ['Nama', 'Kontak', 'Email', 'Telepon', 'Alamat', 'Aktif', 'Kategori', 'Kode Lama'], $rows,
        ));
        $archive->close();

        return $path;
    }

    private function contactsWorkbook(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'erp-contacts-');
        $archive = new ZipArchive;
        $archive->open($path, ZipArchive::OVERWRITE);
        $archive->addFromString('xl/workbook.xml', <<<'XML'
            <workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Saldo Awal" sheetId="1" r:id="rId1"/><sheet name="kontak" sheetId="3" r:id="rId3"/></sheets></workbook>
            XML);
        $archive->addFromString('xl/_rels/workbook.xml.rels', <<<'XML'
            <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="/xl/worksheets/sheet1.xml"/><Relationship Id="rId3" Target="/xl/worksheets/sheet3.xml"/></Relationships>
            XML);
        $archive->addFromString('xl/worksheets/sheet1.xml', $this->sheetXml(['Lainnya'], []));
        $archive->addFromString('xl/worksheets/sheet3.xml', $this->sheetXml(
            ['kontak_id', 'nama', 'email', 'telepon', 'negara', 'peran', 'catatan'], [
                ['kontak_id' => 'C0001', 'nama' => 'Hanya Pelanggan', 'peran' => 'pelanggan'],
                ['kontak_id' => 'C0144', 'nama' => 'Vendor Satu', 'email' => 'odoo@example.com', 'peran' => 'pelanggan,pemasok'],
                ['kontak_id' => 'C0164', 'nama' => 'Shopee', 'peran' => 'pemasok'],
            ],
        ));
        $archive->close();

        return $path;
    }

    private function sheetXml(array $columns, array $records): string
    {
        $rows = [array_combine($columns, $columns), ...$records];
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $rowIndex => $row) {
            $number = $rowIndex + 1;
            $xml .= '<row r="'.$number.'">';
            foreach ($columns as $columnIndex => $column) {
                $value = (string) ($row[$column] ?? '');
                if ($value !== '') {
                    $cell = chr(65 + $columnIndex).$number;
                    $xml .= '<c r="'.$cell.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
                }
            }
            $xml .= '</row>';
        }

        return $xml.'</sheetData></worksheet>';
    }
}
