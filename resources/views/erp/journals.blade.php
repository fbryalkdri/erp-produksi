@extends('erp.layout')
@section('title', 'Jurnal | CONTOH PRODUKSI')
@section('content')
@include('erp.books-head', ['active' => 'jurnal'])


@if($entries !== null)
    <form data-live-search class="panel filters" method="get">
        <label>Cari nomor atau rekanan <input type="search" maxlength="120" name="q" value="{{ $filters['q'] ?? '' }}"></label>
        @include('erp.month-filter', ['from' => $filters['from'] ?? ''])
    </form>

    <section class="panel flush" data-live-search-results="{{ $entries->total() }}">
        <div class="panel-heading"><h2>Entri jurnal</h2><span class="muted">{{ $entries->total() }} entri</span></div>
        <div class="table-scroll" role="region" aria-label="Entri jurnal" tabindex="0">
            <table>
                <thead><tr>
                    <th scope="col">Nomor</th><th scope="col">Tanggal dokumen</th><th scope="col">Rekanan</th><th scope="col">Jatuh tempo</th><th scope="col">Status</th>
                    @if($canReadAmounts)<th scope="col" class="money">Total dokumen</th><th scope="col" class="money">Saldo dokumen</th>@endif
                </tr></thead>
                <tbody>
                    @forelse($entries as $entry)
                        <tr>
                            <td>@if($entry->imported)<a href="{{ route('accounting.journals.entry', $entry->id) }}">{{ $entry->number }}</a>@else{{ $entry->number }}@endif</td>
                            <td>{{ \Carbon\CarbonImmutable::parse($entry->entry_date)->format('d/m/Y') }}</td>
                            <td>{{ $entry->partner ?? '—' }}</td>
                            <td>{{ $entry->due_on ? \Carbon\CarbonImmutable::parse($entry->due_on)->format('d/m/Y') : '—' }}</td>
                            <td>@include('erp.status', ['status' => $entry->status])</td>
                            @if($canReadAmounts)<td class="money">{{ $entry->document_total }}</td><td class="money">{{ $entry->outstanding }}</td>@endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $canReadAmounts ? 7 : 5 }}">Tidak ada entri jurnal untuk filter ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $entries->links() }}
    </section>
@endif
<details class="panel flush books-journal-types">
    <summary class="panel-heading"><h2>Jenis jurnal</h2></summary>
    <div class="table-scroll" role="region" aria-label="Daftar jurnal" tabindex="0">
        <table>
            <thead><tr><th scope="col">Nama</th><th scope="col">Jenis</th></tr></thead>
            <tbody>
                @forelse($journals as $journal)
                    <tr><td>{{ $journal->name }}</td><td>{{ $journal->source_status }}</td></tr>
                @empty
                    <tr><td colspan="2">Belum ada definisi jurnal.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</details>
@endsection
