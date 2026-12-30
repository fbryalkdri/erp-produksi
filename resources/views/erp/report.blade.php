@extends('erp.layout')
@section('title', $title.' | CONTOH PRODUKSI')
@section('content')
@php
    $current = $report === 'ar';
    $balanceOnly = in_array($report, ['trial', 'balance', 'ap'], true);
    $inBooks = in_array($report, \App\Domain\Erp\Books::REPORTS, true);
    $notes = [
        'orders' => 'Order yang dikonfirmasi pada bulan ini, menurut tanggal order.',
        'ar' => 'Invoice yang belum lunas saat ini. Yang paling dulu jatuh tempo ada di atas.',
        'spending' => 'Belanja stok, tagihan, dan biaya lain pada bulan ini.',
        'income' => 'Laba menurut pembukuan: dihitung saat invoice dan tagihan terbit, bukan saat dibayar.',
        'trial' => 'Saldo semua akun. Total debit selalu sama dengan total kredit.',
    ];
    /* The figure each tab is about, and figures that need attention. */
    $keyMetric = ['orders' => 'Nilai order', 'ar' => 'Total piutang', 'spending' => 'Total pengeluaran', 'income' => 'Laba bersih periode'][$report] ?? null;
    $alertMetric = fn (string $label, int|float $value): bool => $value > 0 && in_array($label, ['Lewat jatuh tempo', 'Belum dibayar'], true)
        || ($label === 'Laba bersih periode' && $value < 0);
@endphp
@if($inBooks)
    @section('book-actions')
        <form method="post" action="{{ route('reports.export', $report) }}">@csrf
            @foreach($filters as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
            <button class="secondary" name="format" value="xlsx">Unduh Excel</button>
        </form>
    @endsection
    @include('erp.books-head', ['active' => $report === 'trial' ? 'balance' : $report])
    @if(in_array($report, ['balance', 'trial'], true))
        <nav class="segmented books-switch" aria-label="Jenis neraca">
            <a href="{{ route('reports.show', ['report' => 'balance', ...$filters]) }}" @if($report === 'balance') aria-current="page" @endif>Neraca</a>
            <a href="{{ route('reports.show', ['report' => 'trial', ...$filters]) }}" @if($report === 'trial') aria-current="page" @endif>Neraca saldo</a>
        </nav>
    @endif
@else
<header class="page-head">
    <div>
        <h1>Laporan</h1>
        <p class="muted report-note">{{ $notes[$report] ?? '' }}
            @if($report === 'income' && auth()->user()->can('finance.dashboard'))Uang yang benar-benar masuk dan keluar ada di <a href="{{ route('finance.dashboard', ['bulan' => substr($filters['from'] ?? '', 0, 7)]) }}">Keuangan</a>.@endif
        </p>
    </div>
    <div class="page-actions no-print">
        <form method="post" action="{{ route('reports.export', $report) }}">@csrf
            @foreach($filters as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
            <button class="secondary" name="format" value="xlsx">Unduh Excel</button>
        </form>
    </div>
</header>
<nav class="tabs" aria-label="Pilih laporan">@foreach($links as $slug => $label)<a @if($report === $slug) aria-current="page" @endif class="tab" href="{{ route('reports.show', ['report' => $slug, ...($slug === 'ar' ? [] : $filters)]) }}">{{ $label }}</a>@endforeach</nav>
@endif
@unless($current)
    <form data-auto-submit class="panel filters" method="get">
        @include('erp.month-filter', ['from' => $filters['to'], 'all' => false, 'monthLabel' => $balanceOnly ? 'Posisi akhir bulan' : 'Bulan'])
        <p class="muted period-note">{{ $balanceOnly ? 'Posisi per' : 'Periode' }} {{ $balanceOnly ? \Carbon\CarbonImmutable::parse($filters['to'])->locale('id')->translatedFormat('j F Y') : \Carbon\CarbonImmutable::parse($filters['from'])->format('j').'–'.\Carbon\CarbonImmutable::parse($filters['to'])->locale('id')->translatedFormat('j F Y') }}</p>
    </form>
@endunless
<div data-live-refresh aria-live="polite">
    @if($inBooks && isset($notes[$report]))<p class="muted">{{ $notes[$report] }}</p>@endif
    @if($metrics)
        <dl class="report-figures">
            @foreach($metrics as $label => $value)
                @php($isCount = in_array($label, \App\Http\Controllers\ReportsController::COUNT_METRICS, true))
                <div @class(['is-key' => $label === $keyMetric, 'is-alert' => $label !== $keyMetric && $alertMetric($label, $value)])>
                    <dt>{{ $label }}</dt>
                    <dd class="tabular">{{ $isCount ? number_format($value, 0, ',', '.') : ($value < 0 ? '−' : '').'Rp'.number_format(abs($value), 0, ',', '.') }}</dd>
                </div>
            @endforeach
        </dl>
    @endif
    <section class="panel flush">
        <div class="table-scroll" role="region" aria-label="{{ $title }}" tabindex="0" data-stack><table>
            <thead><tr>@foreach($headers as $column)<th scope="col" class="{{ str_ends_with($column, '(Rp)') ? 'money' : '' }}">{{ $column }}</th>@endforeach</tr></thead>
            <tbody>@forelse($rows as $row)<tr>
                @foreach($row as $index => $value)
                    @php($column = $headers[$index])
                    <td class="{{ str_ends_with($column, '(Rp)') ? 'money' : '' }}">
                        @if(str_ends_with($column, '(Rp)')){{ $value === null ? '—' : ($value < 0 ? '−' : '').'Rp'.number_format(abs($value), 0, ',', '.') }}
                        @elseif($column === 'Tahap' || ($column === 'Status' && $report === 'spending'))
                            @if($value === null)<span class="muted">Order lama</span>@else @include('erp.status', ['status' => $column === 'Tahap' && $value === 'cancelled' ? 'ditolak' : $value])@endif
                        @elseif(in_array($column, ['Tanggal', 'Jatuh tempo'], true) && $value){{ \Carbon\CarbonImmutable::parse($value)->format('d/m/Y') }}
                        @else{{ $value ?? '—' }}@endif
                    </td>
                @endforeach
            </tr>@empty<tr><td colspan="{{ count($headers) }}">{{ $current ? 'Semua invoice sudah lunas.' : 'Tidak ada data pada periode ini.' }}</td></tr>@endforelse</tbody>
        </table></div>{{ $rows->links() }}
    </section>
</div>
@endsection
