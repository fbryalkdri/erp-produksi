{{-- Two-tap stage for the production team. Each tap marks this work order only; tapping a checked step undoes it. --}}
@php($perWork = \App\Domain\Erp\WorkStage::supported())
@php($ranks = array_flip(array_keys(\App\Domain\Erp\Sales::ORDER_STAGES)))
@php($current = $perWork ? \App\Domain\Erp\WorkStage::of($work) : $orderStage['stage'])
@php($orderRejected = \Illuminate\Support\Facades\DB::table('sales_order_items as item')->join('sales_orders as orders', 'orders.id', '=', 'item.sales_order_id')->where('item.id', $work->sales_order_item_id ?? 0)->value('orders.status') === 'cancelled')
@php($canStage = ! $orderRejected && ($perWork || \App\Domain\Erp\Documents::supportsOrderFlags()) && ($work->status ?? null) !== 'cancelled' && auth()->user()->canAny(['sales.manage', 'production.manage', 'production.assigned']))
<section class="panel work-stage no-print" aria-labelledby="work-stage-title">
    <h2 id="work-stage-title">Tahapan</h2>
    <div class="work-stage-steps">
        @foreach(\App\Http\Controllers\FulfillmentController::WORK_STAGES as $key => $label)
            @php($reached = $ranks[$current] >= $ranks[$key])
            @php($locked = ! $perWork && $ranks[$orderStage['system']] > $ranks[$key])
            <form method="post" action="{{ route('work-orders.stage', $work->id) }}" data-confirm="{{ $reached ? 'Batalkan tanda '.$label.'?' : 'Tandai work order ini '.$label.'?' }}">@csrf @include('erp.order-return')
                <input type="hidden" name="stage" value="{{ $key }}">
                <button type="submit" @class(['work-step', 'is-done' => $reached]) @disabled(! $canStage || $locked || (! $perWork && $reached)) aria-pressed="{{ $reached ? 'true' : 'false' }}">
                    <span class="work-step-mark" aria-hidden="true">@if($reached)@include('erp.icon', ['name' => 'check'])@else{{ $loop->iteration }}@endif</span>
                    <span>{{ $label }}</span>
                </button>
            </form>
        @endforeach
    </div>
    <p class="muted small-text">@if($perWork)Tekan lagi tahap yang dicentang untuk membatalkannya. Order pindah ke Pengantaran setelah semua work order Selesai.@else Tahap order saat ini: {{ \App\Domain\Erp\Sales::ORDER_STAGES[$orderStage['stage']] ?? $orderStage['stage'] }}.@endif @if($orderRejected) Order ini sudah ditolak, jadi tidak perlu dikerjakan.@elseif(! $canStage && ($work->status ?? null) !== 'cancelled') Tahap diubah oleh tim produksi, admin, atau owner.@endif</p>
</section>
