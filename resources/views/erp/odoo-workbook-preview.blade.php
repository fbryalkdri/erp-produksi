@extends('erp.layout')
@section('title', 'Pratinjau workbook | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><a class="breadcrumb" href="{{ route('odoo-import.index') }}">← Impor data</a><h1>Pratinjau workbook migrasi</h1><p class="muted">Periksa isi dan catatan sebelum menerbitkan data ke ERP.</p></div></header>
<section class="panel flush">
    <div class="panel-heading"><h2>Isi 14 sheet</h2></div>
    <div class="table-scroll" tabindex="0" role="region" aria-label="Jumlah baris workbook"><table><thead><tr><th>Sheet</th><th class="num">Baris</th><th class="money">Total terkait (Rp)</th></tr></thead><tbody>
        @foreach($preview['counts'] as $sheet => $count)
        <tr><td>{{ $sheet }}</td><td class="num">{{ number_format($count, 0, ',', '.') }}</td><td class="money">{{ isset($preview['totals'][$sheet]) ? number_format((float) $preview['totals'][$sheet], str_contains($preview['totals'][$sheet], '.') ? 2 : 0, ',', '.') : '—' }}</td></tr>
        @endforeach
    </tbody></table></div>
</section>
<section class="panel"><h2>Catatan validasi</h2>
    @if($preview['warnings'] === [])<p>Tidak ada selisih yang ditemukan.</p>
    @else <ul>@foreach($preview['warnings'] as $warning)<li>{{ $warning }}</li>@endforeach</ul>@endif
    <p class="muted">Produk, kontak, order penjualan, PO, pengecualian faktur, dan usulan saldo awal dicatat melalui alur migrasi. Seluruh 14 sheet disimpan sebagai arsip sumber. Tagihan historis ditampilkan di Pembelian untuk pencocokan; belum menjadi pembayaran atau jurnal kas. PO perlu pemeriksaan sebelum diaktifkan.</p>
    <form method="post" action="{{ route('odoo-import.workbook.confirm') }}">@csrf
        <label><input type="checkbox" name="reviewed" value="1" required> Saya sudah meninjau selisih dan memahami bahwa status pembayaran di workbook belum membuktikan mutasi bank.</label>
        <div class="form-actions"><button type="submit">Terbitkan data terverifikasi</button></div>
    </form>
</section>
@endsection
