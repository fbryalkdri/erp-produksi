<span class="step-dot">@if($done)@include('erp.icon', ['name' => 'check'])@else{{ $number }}@endif</span>
<span class="step-label">{{ $label }}@if($key === 'pengantaran')<small class="muted"> · termin {{ \App\Domain\Erp\Sales::PAYMENT_TERM_DAYS }} hari</small>@endif<span class="sr-only">{{ $done ? ' (selesai)' : ($current ? ' (tahap saat ini)' : '') }}</span></span>
