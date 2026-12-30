@php($stageKeys = array_keys(\App\Domain\Erp\Sales::ORDER_STAGES))
@php($currentStage = $summary->stage ?? 'dibuat')
@php($systemStageIndex = array_search($summary->system_stage ?? 'dibuat', $stageKeys, true))
<details class="filter-menu action-menu stage-menu no-print">
    <summary class="button secondary stage-trigger" title="Ubah tahap order"><span class="stage-trigger-label">Tahap</span>@include('erp.status', ['status' => $currentStage])<svg class="stage-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
    <div class="panel">
        <p class="small-text muted">Ubah tahap order</p>
        @if(\App\Domain\Erp\Documents::supportsOrderFlags())
            @foreach(\App\Domain\Erp\Sales::ORDER_STAGES as $key => $label)
                @php($locked = $loop->index < $systemStageIndex)
                <form method="post" action="{{ route('sales-orders.stage', $document->id) }}" @unless($key === $currentStage || $locked) data-confirm="Ubah tahap order ke {{ $label }}?{{ $document->status === 'draft' && $key !== 'dibuat' ? ' Order draft akan dikonfirmasi.' : '' }}" @endunless>@csrf
                    <input type="hidden" name="stage" value="{{ $key }}">
                    <button type="submit" @class(['stage-option', 'is-current' => $key === $currentStage]) @disabled($key === $currentStage || $locked) @if($locked) title="Dokumen order sudah melewati tahap ini" @endif>
                        <span>{{ $label }}@if($key === 'pengantaran') · termin {{ \App\Domain\Erp\Sales::PAYMENT_TERM_DAYS }} hari @endif</span>
                        @if($key === $currentStage)@include('erp.icon', ['name' => 'check'])@endif
                    </button>
                </form>
            @endforeach
        @else
            <p class="small-text">Ubah tahap aktif setelah pembaruan database rilis penjualan dijalankan (cron migrasi penjualan).</p>
        @endif
    </div>
</details>
