@extends('erp.layout')
@section('title', 'Impor data | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><h1>Impor data</h1><p class="muted">Unggah file XLSX migrasi dan tinjau data migrasi manual.</p></div></header>
<section class="panel">
    <h2>Workbook migrasi lengkap (14 sheet)</h2>
    <p class="muted">Unggah workbook sekali untuk melihat jumlah baris, kecocokan total dokumen dan rincian, serta relasi kontak dan produk sebelum diterbitkan. Tagihan dan faktur lama tetap diberi status historis; pembayaran bank tidak dibuat otomatis.</p>
    <form method="post" action="{{ route('odoo-import.workbook.upload') }}" enctype="multipart/form-data">@csrf
        <label>Workbook XLSX <input type="file" name="workbook" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></label>
        <div class="form-actions"><button type="submit">Periksa 14 sheet</button></div>
    </form>
</section>
<section class="panel" id="unggah-vendor">
    <h2>Unggah file XLSX</h2>
    <p class="muted">Untuk file terpisah: ekspor Produk, Order Penjualan, Jurnal, Tagihan, serta enam file <strong>B_input-manual</strong>. Gunakan formulir di atas untuk workbook lengkap agar semua sheet diperiksa. Maksimal 10 file terpisah, masing-masing 20 MB.</p>
    <form method="post" action="{{ route('odoo-import.store') }}" enctype="multipart/form-data">@csrf
        <div class="form-grid"><label>Pilih file XLSX
            <input type="file" name="files[]" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" multiple required>
        </label></div>
        <div class="form-actions"><button type="submit">Unggah dan impor</button></div>
    </form>
    <details class="more-fields"><summary>Cara data diproses</summary>
        <p class="muted form-hint">Produk baru masuk katalog sebagai bahan baku dengan harga awal Rp0. Stok dari file produk perlu divalidasi di <a href="{{ route('inventory.index') }}">Persediaan</a> sebelum digunakan dalam transaksi.</p>
        <p class="muted form-hint">Vendor dicocokkan dengan Kode Lama. Nama yang ditandai ganda atau mirip dalam file perlu diperiksa di <a href="{{ route('master.index', ['module' => 'vendors']) }}">daftar Vendor</a> setelah impor.</p>
        <p class="muted form-hint">PO lama otomatis masuk ke Biaya Operasional dengan tahap Selesai (tanpa rincian barang, tidak menambah stok lagi). Faktur batal atau bernilai nol hanya tercatat sebagai pengecualian. Usulan saldo awal diposting setelah nilai persediaan aktif dan jurnal sebelumnya lolos pemeriksaan.</p>
    </details>
</section>
<section class="panel flush">
    <div class="panel-heading"><h2>Riwayat impor</h2></div>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Riwayat impor"><table>
        <thead><tr><th scope="col">Batch</th><th scope="col">Jenis data</th><th scope="col" class="num">Baris</th><th scope="col">Status</th><th scope="col">Waktu</th></tr></thead>
        <tbody>@forelse($batches as $batch)
            <tr><td>#{{ $batch->id }}</td><td>{{ match($batch->dataset) {'product.product' => 'Varian Produk', 'vendor.contacts' => 'Vendor', 'contact.contacts' => 'Kontak pelanggan / belum transaksi', 'purchase.legacy' => 'PO lama', 'invoice.excluded' => 'Faktur dikecualikan', 'opening.proposal' => 'Usulan saldo awal', 'sale.order' => 'Order Penjualan', 'account.journal' => 'Jurnal', 'account.move' => 'Tagihan', default => $batch->dataset} }}</td>
                <td class="num">{{ number_format($batch->row_count, 0, ',', '.') }}</td><td><span class="status {{ $batch->status === 'published' ? '' : 'warn' }}">{{ $batch->status === 'published' ? 'Diterbitkan' : 'Menunggu' }}</span></td>
                <td>{{ \Carbon\CarbonImmutable::parse($batch->created_at)->locale('id')->translatedFormat('d M Y, H:i') }}</td></tr>
        @empty<tr><td colspan="5">Belum ada file yang diimpor.</td></tr>@endforelse</tbody>
    </table></div>
</section>
@if($legacyPurchases->isNotEmpty())
<details class="panel"><summary><strong>PO lama: {{ $legacyPurchases->where('activated', true)->count() }} sudah di Biaya Operasional</strong></summary>
    <p class="muted">{{ $hasPurchaseDetails ? 'Rincian dari workbook sudah tersedia untuk diisi otomatis pada formulir PO.' : 'File PO terpisah tidak memuat rincian produk. Unggah workbook lengkap atau lengkapi item satu per satu.' }} Pastikan total cocok sebelum mengaktifkan. Penerimaan barang lama yang sudah tercatat tidak boleh dibuat ulang.</p>
    <div class="table-scroll" tabindex="0" role="region" aria-label="PO lama"><table><thead><tr><th>Nomor lama</th><th>Vendor</th><th>Tanggal</th><th class="money">Total</th><th>Status</th></tr></thead><tbody>
        @foreach($legacyPurchases as $po)<tr><td>{{ $po->reference }}</td><td>{{ $po->name }}</td><td>{{ substr($po->recorded_at, 0, 10) }}</td><td class="money">Rp{{ number_format($po->total, 0, ',', '.') }}</td><td>{{ $po->activated ? 'Sudah aktif' : 'Perlu validasi' }} @unless($po->activated)<a href="{{ route('odoo-import.purchase.create', $po->id) }}">Periksa PO</a>@endunless</td></tr>@endforeach
    </tbody></table></div>
</details>
@endif
@if($unassignedContacts->isNotEmpty())
<details class="panel"><summary><strong>{{ $unassignedContacts->count() }} kontak tanpa transaksi perlu diklasifikasi</strong></summary>
    <p class="muted">Kontak ini belum otomatis menjadi pelanggan atau vendor. Periksa namanya sebelum memilih peran.</p>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Kontak tanpa transaksi"><table><thead><tr><th>Kode Lama</th><th>Nama</th><th>Aksi</th></tr></thead><tbody>@foreach($unassignedContacts as $contact)<tr><td>{{ $contact->reference }}</td><td>{{ $contact->name }}</td><td><form method="post" action="{{ route('odoo-import.contact.classify', $contact->id) }}" data-confirm="Jadikan {{ $contact->name }} sebagai pelanggan?">@csrf<input type="hidden" name="role" value="customer"><button type="submit" class="secondary">Jadikan pelanggan</button></form> <form method="post" action="{{ route('odoo-import.contact.classify', $contact->id) }}" data-confirm="Jadikan {{ $contact->name }} sebagai vendor?">@csrf<input type="hidden" name="role" value="vendor"><button type="submit" class="secondary">Jadikan vendor</button></form></td></tr>@endforeach</tbody></table></div>
</details>
@endif
@if($excludedInvoices->isNotEmpty())
<details class="panel"><summary><strong>{{ $excludedInvoices->count() }} faktur dikecualikan</strong></summary>
    <p class="muted">Faktur batal dan faktur bernilai nol tidak dibuat sebagai invoice aktif dan tidak menambah piutang.</p>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Faktur dikecualikan"><table><thead><tr><th>Nomor</th><th>Pelanggan</th><th class="money">Total</th><th>Status</th><th>Alasan</th></tr></thead><tbody>@foreach($excludedInvoices as $invoice)<tr><td>{{ $invoice->reference }}</td><td>{{ $invoice->name }}</td><td class="money">Rp{{ number_format($invoice->total, 0, ',', '.') }}</td><td>{{ $invoice->source_status }}</td><td>{{ $invoice->reason }}</td></tr>@endforeach</tbody></table></div>
</details>
@endif
@if($openingProposal)
<section class="panel"><h2>Usulan saldo awal {{ $openingProposal->reference }}</h2>
    <p class="muted">Angka diambil dari XLSX. Nilai persediaan harus cocok dengan stok awal yang sudah aktif; jurnal lain pada atau sebelum tanggal ini menghalangi posting otomatis.</p>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Usulan saldo awal"><table><thead><tr><th>Akun</th><th class="money">Usulan</th></tr></thead><tbody>
        @foreach(['Kas & Bank', 'Piutang usaha', 'Persediaan', 'Aset tetap', 'Utang usaha', 'Pasiva lain-lain'] as $account)<tr><td>{{ $account }}</td><td class="money">Rp{{ number_format((int) $openingProposal->values[$account], 0, ',', '.') }}</td></tr>@endforeach
    </tbody></table></div>
    @if($openingProposal->activated)<p>Saldo awal sudah diposting.</p>
    @else @if(\Illuminate\Support\Facades\Gate::check(['finance.post', 'finance.view_ledger', 'finance.view_cost']))<form method="post" action="{{ route('odoo-import.opening.activate', $openingProposal->id) }}">@csrf<button type="submit">Validasi dan posting saldo awal</button></form>@endif
    @endif
</section>
@endif
@endsection
