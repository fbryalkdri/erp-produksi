@if($orderContext ?? null)
    <a class="breadcrumb no-print" href="{{ route('sales-orders.show', $orderContext->id) }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>Order {{ $orderContext->number }}</span></a>
@else
    <a class="breadcrumb no-print" href="{{ $fallback }}">@include('erp.icon', ['name' => 'arrow-left'])<span><span class="sr-only">Kembali ke </span>{{ $label }}</span></a>
@endif
