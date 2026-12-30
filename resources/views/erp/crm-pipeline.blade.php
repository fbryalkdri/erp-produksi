@extends('erp.layout')
@section('title', 'Prospek | CONTOH PRODUKSI')
@section('content')
    @php
        $stages = \App\Domain\Erp\Crm::STAGES;
        $keys = array_keys($stages);
        $rupiah = fn (int $value): string => 'Rp'.number_format($value, 0, ',', '.');
        $date = fn (string $value): string => \Carbon\CarbonImmutable::parse($value)->locale('id')->translatedFormat('d M');
        $lostReasons = \App\Domain\Erp\Crm::LOST_REASONS;
    @endphp
    <header class="page-head">
        <div>
            <h1>Prospek</h1>
            <p class="muted">{{ $lostView ? 'Prospek yang gagal beserta alasannya.' : 'Tekan tombol di kartu untuk maju ke tahap berikutnya.' }}</p>
        </div>
        <div class="page-actions">
            @include('erp.page-guide', ['page' => 'prospects'])
            <a class="button" href="{{ route('master.create', 'leads') }}">@include('erp.icon', ['name' => 'plus'])Tambah prospek</a>
        </div>
    </header>

    <form data-auto-submit data-auto-submit-delay="700" class="panel filters crm-filters" method="get">
        <label>Cari <input type="search" name="q" maxlength="120" value="{{ $filters['q'] ?? '' }}" placeholder="Nama, PIC, atau telepon"></label>
        <label>Ditangani oleh
            <select name="pic"><option value="">Semua</option>@foreach($picOptions as $id => $name)<option value="{{ $id }}" @selected((string) $id === (string) ($filters['pic'] ?? ''))>{{ $name }}</option>@endforeach</select>
        </label>
        @if($lostView)<input type="hidden" name="gagal" value="1">@endif
        <a class="button secondary crm-lost-toggle" href="{{ route('crm.pipeline', array_filter(['q' => $filters['q'] ?? null, 'pic' => $filters['pic'] ?? null, 'gagal' => $lostView ? null : 1])) }}">{{ $lostView ? 'Kembali ke pipeline' : 'Lihat yang gagal' }}</a>
    </form>

    @if(! $lostView && ($followUps->isNotEmpty() || $reminders->isNotEmpty()))
        <section class="panel crm-today" aria-labelledby="crm-today-title">
            <h2 id="crm-today-title">Perlu dihubungi hari ini</h2>
            <ul class="crm-calls">
                @foreach($followUps as $call)
                    <li>
                        <div class="crm-call-body">
                            <a href="{{ route('master.edit', ['leads', $call->lead_id]) }}"><strong>{{ $call->name }}</strong></a>
                            <span class="muted">Follow-up: {{ $call->description }}</span>
                            <span class="crm-call-meta"><span @class(['crm-when', 'is-late' => $call->follow_up_on < $today])>{{ $call->follow_up_on < $today ? 'Terlambat sejak '.$date($call->follow_up_on) : 'Hari ini' }}</span>@if($call->phone)<span class="crm-when">{{ $call->phone }}</span>@endif</span>
                        </div>
                        <form class="crm-call-actions" method="post" action="{{ route('crm.follow-up.done', [$call->lead_id, $call->id]) }}">@csrf
                            <label class="crm-next">Jadwal berikutnya <input type="date" name="next_on" min="{{ $today }}"></label>
                            <button class="secondary">@include('erp.icon', ['name' => 'check'])Selesai</button>
                        </form>
                    </li>
                @endforeach
                @foreach($reminders as $reminder)
                    <li>
                        <div class="crm-call-body">
                            <a href="{{ route('master.edit', ['customers', $reminder->customer_id]) }}"><strong>{{ $reminder->name }}</strong></a>
                            <span class="muted">Repeat order: sudah {{ $reminder->interval_days }} hari sejak order terakhir</span>
                            @if($reminder->phone)<span class="crm-when">{{ $reminder->phone }}</span>@endif
                        </div>
                        <div class="crm-call-actions">
                            @can('sales.manage')<form method="post" action="{{ route('sales-orders.duplicate', $reminder->order_id) }}">@csrf<button class="secondary">@include('erp.icon', ['name' => 'repeat'])Buat order repeat</button></form>@endcan
                            @if($supported)<form method="post" action="{{ route('crm.reminder.contacted', $reminder->id) }}">@csrf<button class="secondary">@include('erp.icon', ['name' => 'check'])Sudah dihubungi</button></form>@endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($lostView)
        <section class="panel flush">
            @if($leads->isEmpty())
                <p class="empty">Belum ada prospek yang gagal.</p>
            @else
                <ul class="crm-lost">
                    @foreach($leads as $lead)
                        <li>
                            <div><a href="{{ route('master.edit', ['leads', $lead->id]) }}"><strong>{{ $lead->name }}</strong></a>
                                <span class="muted">{{ $lostReasons[$lead->lost_category ?? ''] ?? 'Gagal' }}@if($lead->lost_reason): {{ $lead->lost_reason }}@endif</span></div>
                            <form method="post" action="{{ route('crm.move', [$lead->id, 'contact']) }}">@csrf<button class="secondary small">Aktifkan lagi</button></form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @else
        <div class="crm-board" role="list" aria-label="Pipeline prospek">
            @foreach($stages as $stage => $label)
                @php($cards = $columns->get($stage, collect()))
                <section class="crm-column" role="listitem" aria-labelledby="stage-{{ $stage }}">
                    <header class="crm-column-head">
                        <h2 id="stage-{{ $stage }}">{{ $label }} <span class="count-pill">{{ $cards->count() }}</span></h2>
                        <span class="muted tabular">{{ $rupiah((int) $cards->sum('estimated_value')) }}</span>
                    </header>
                    @forelse($cards as $lead)
                        @php($next = $keys[array_search($stage, $keys, true) + 1] ?? null)
                        @php($offered = $lead->sales_order_id ?? null)
                        <article class="crm-card">
                            <div class="crm-card-top">
                                <a class="crm-card-name" href="{{ route('master.edit', ['leads', $lead->id]) }}">{{ $lead->name }}</a>
                                @if($stage !== 'won')
                                    <details class="row-menu">
                                        <summary class="icon-button neutral" aria-label="Pilihan lain untuk {{ $lead->name }}">@include('erp.icon', ['name' => 'more'])</summary>
                                        <div class="row-menu-panel" role="menu">
                                            @foreach($stages as $other => $otherLabel)
                                                @continue($other === $stage || $other === $next)
                                                <form method="post" action="{{ route('crm.move', [$lead->id, $other]) }}">@csrf<button role="menuitem">Pindah ke {{ $otherLabel }}</button></form>
                                            @endforeach
                                            <button type="button" role="menuitem" class="is-danger" data-toggle-panel="lose-{{ $lead->id }}" aria-controls="lose-{{ $lead->id }}" aria-expanded="false">@include('erp.icon', ['name' => 'x'])Tandai gagal</button>
                                        </div>
                                    </details>
                                @endif
                            </div>
                            <p class="crm-card-meta">
                                @if($lead->contact)<span>PIC {{ $lead->contact }}</span>@endif
                                @if($lead->phone)<span>{{ $lead->phone }}</span>@endif
                            </p>
                            <p class="crm-card-meta muted">
                                @if($lead->estimated_value > 0)<span class="tabular">{{ $rupiah((int) $lead->estimated_value) }}</span>@endif
                                @if($lead->pic_name)<span>{{ $lead->pic_name }}</span>@endif
                                @if($lead->source)<span>{{ $lead->source }}</span>@endif
                            </p>
                            @if($lead->next_on && $stage !== 'won')<p @class(['crm-when', 'is-late' => $lead->next_on < $today])>Follow-up {{ $lead->next_on === $today ? 'hari ini' : $date($lead->next_on) }}</p>@endif
                            <div class="crm-card-actions">
                                @if($offered)
                                    <a class="button secondary small" href="{{ route('sales-orders.show', $offered) }}">{{ $stage === 'won' ? 'Lihat order' : 'Lihat penawaran' }}</a>
                                @endif
                                @if($stage === 'interested' && ! $offered)
                                    @can('sales.manage')<form method="post" action="{{ route('crm.offer', $lead->id) }}">@csrf<button class="small">Buat penawaran</button></form>@endcan
                                @elseif($next)
                                    <form method="post" action="{{ route('crm.move', [$lead->id, $next]) }}">@csrf<button class="small">{{ $next === 'won' ? 'Deal' : 'Lanjut ke '.$stages[$next] }}</button></form>
                                @endif
                            </div>
                            @if($stage !== 'won')
                                <form id="lose-{{ $lead->id }}" class="crm-lose" method="post" action="{{ route('crm.lose', $lead->id) }}" hidden>@csrf
                                    <label>Alasan gagal <select name="lost_category" required><option value="">Pilih alasan</option>@foreach($lostReasons as $key => $reason)<option value="{{ $key }}">{{ $reason }}</option>@endforeach</select></label>
                                    <label>Catatan (opsional) <input name="lost_note" maxlength="2000"></label>
                                    <button class="danger small">Simpan</button>
                                </form>
                            @endif
                        </article>
                    @empty
                        <p class="crm-empty muted">Kosong</p>
                    @endforelse
                </section>
            @endforeach
        </div>
    @endif
@endsection
