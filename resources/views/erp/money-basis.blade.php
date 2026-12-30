@php($money = fn (int $value): string => ($value < 0 ? '−' : '').'Rp'.number_format(abs($value), 0, ',', '.'))
<details class="more-fields summary-basis"><summary>Dasar perhitungan</summary>
    <ul>
        <li><strong>Pemasukan</strong> dihitung menurut tanggal uang diterima dari customer, dikurangi refund.@if($summary['old_income'] > 0) Termasuk {{ $money($summary['old_income']) }} dari invoice sistem lama, dihitung menurut tanggal invoice.@endif</li>
        <li><strong>HPP / modal</strong> adalah belanja cup dan lid di Biaya Operasional menurut tanggal vendor dibayar. Belanja yang belum dibayar belum dihitung; belanja dari sistem lama memakai tanggal pembelian.</li>
        <li><strong>Pengeluaran</strong> adalah tagihan dan biaya lain menurut tanggal transaksi.</li>
        <li><strong>Laba kotor</strong> {{ $money($summary['gross']) }} = pemasukan − HPP. <strong>Laba bersih</strong> = laba kotor − pengeluaran.</li>
    </ul>
</details>
