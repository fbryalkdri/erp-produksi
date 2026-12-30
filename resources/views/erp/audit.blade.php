@extends('erp.layout')
@section('title', 'Audit | CONTOH PRODUKSI')
@section('content')
    <header class="page-head">
        <div>
            <h1>Audit aktivitas</h1>
            <p class="muted">Siapa mengubah apa dan kapan. Catatan ini tidak bisa diubah atau dihapus.</p>
        </div>
    </header>
    <form data-auto-submit class="panel filters" method="get">
        <label>Cari <input type="search" name="q" maxlength="120" value="{{ $filters['q'] ?? '' }}" placeholder="Nomor, nama, atau isi perubahan" autocomplete="off"></label>
        <label>Jenis <select name="jenis"><option value="">Semua jenis</option>
            @foreach(\App\Domain\Erp\Audit::CATEGORIES as $key => [$label])<option value="{{ $key }}" @selected(($filters['jenis'] ?? null) === $key)>{{ $label }}</option>@endforeach
        </select></label>
        <label>Pengguna <select name="pengguna"><option value="">Semua pengguna</option>
            @foreach($users as $id => $name)<option value="{{ $id }}" @selected((int) ($filters['pengguna'] ?? 0) === $id)>{{ $name }}</option>@endforeach
        </select></label>
        @include('erp.month-filter', ['from' => $filters['from'] ?? null, 'monthLabel' => 'Bulan'])
    </form>
    <section class="panel flush">
        <div class="table-scroll" role="region" aria-label="Audit aktivitas" tabindex="0">
            <table class="audit-table"><thead><tr><th scope="col">Waktu</th><th scope="col">Pengguna</th><th scope="col">Aktivitas</th></tr></thead>
            <tbody>@forelse($records as $record)<tr>
                <td class="audit-time">{{ $record->at->format('d/m/Y H:i') }}</td>
                <td class="audit-actor">{{ $record->actor ?? ($record->action === 'login.failed' ? 'Tidak dikenal' : 'Sistem') }}</td>
                <td class="audit-what">
                    @if($record->url)<a href="{{ $record->url }}">{{ $record->activity }}</a>@else{{ $record->activity }}@endif
                    @include('erp.audit-changes')
                </td></tr>
            @empty<tr><td colspan="3">Tidak ada aktivitas yang cocok.</td></tr>@endforelse</tbody></table>
        </div>
        {{ $records->links() }}
    </section>
@endsection
