@extends('erp.layout')
@section('title', $entry->reference.' | CONTOH PRODUKSI')
@section('content')
    <header class="page-head">
        <div>
            <a class="breadcrumb" href="{{ route('accounting.journals') }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Jurnal</span></a>
            <h1>{{ $entry->reference }}</h1>
        </div>
    </header>
    @if($canEdit)
        <form class="panel" method="post" action="{{ route('accounting.journals.entry.update', $entry->id) }}">
            @csrf @method('PUT')
            <h2>Data entri jurnal</h2>
            <p class="muted">Perubahan tercatat di audit. Nominal tagihan pemasok bertanda negatif.</p>
            <div class="form-grid">
                <label>Nomor <input name="number" value="{{ old('number', $entry->reference) }}" required maxlength="120"></label>
                <label>Rekanan <input name="partner" value="{{ old('partner', $entry->name) }}" required maxlength="255"></label>
                <label>Tanggal faktur/tagihan <input name="document_date" type="date" value="{{ old('document_date', substr($entry->recorded_at, 0, 10)) }}" required></label>
                <label>Batas waktu <input name="due_on" type="date" value="{{ old('due_on', $entry->due_on) }}"></label>
                <label>Pengingat terakhir <input name="reminder_on" type="date" value="{{ old('reminder_on', $reminderOn) }}"></label>
                <label>Referensi <input name="reference" value="{{ old('reference', $reference) }}" maxlength="255"></label>
                <label>Jumlah sebelum pajak (Rp) <input name="untaxed" type="number" step="any" value="{{ old('untaxed', $amounts['untaxed']) }}"></label>
                <label>Total (Rp) <input name="total" type="number" step="any" value="{{ old('total', $amounts['total']) }}" required></label>
                <label>Jumlah belum dibayar (Rp) <input name="outstanding" type="number" step="any" value="{{ old('outstanding', $amounts['outstanding']) }}"></label>
                <label>Status pembayaran <select name="status"><option value="">—</option>@foreach($statuses as $status => $label)<option value="{{ $status }}" @selected(old('status', $entry->source_status) === $status)>{{ $label }}</option>@endforeach</select></label>
            </div>
            <div class="form-actions"><button>Simpan perubahan</button></div>
        </form>
    @else
        <section class="panel">
            <dl class="facts">
                <div><dt>Rekanan</dt><dd>{{ $entry->name }}</dd></div>
                <div><dt>Tanggal faktur/tagihan</dt><dd>{{ \Carbon\CarbonImmutable::parse($entry->recorded_at)->format('d/m/Y') }}</dd></div>
                <div><dt>Batas waktu</dt><dd>{{ $entry->due_on ? \Carbon\CarbonImmutable::parse($entry->due_on)->format('d/m/Y') : '—' }}</dd></div>
                <div><dt>Pengingat terakhir</dt><dd>{{ $reminderOn ? \Carbon\CarbonImmutable::parse($reminderOn)->format('d/m/Y') : '—' }}</dd></div>
                <div><dt>Referensi</dt><dd>{{ $reference ?: '—' }}</dd></div>
                <div><dt>Jumlah sebelum pajak</dt><dd>{{ $display($amounts['untaxed']) }}</dd></div>
                <div><dt>Total</dt><dd>{{ $display($amounts['total']) }}</dd></div>
                <div><dt>Jumlah belum dibayar</dt><dd>{{ $display($amounts['outstanding']) }}</dd></div>
                <div><dt>Status pembayaran</dt><dd>{{ $statuses[$entry->source_status] ?? ($entry->source_status ?: '—') }}</dd></div>
            </dl>
        </section>
    @endif
@endsection
