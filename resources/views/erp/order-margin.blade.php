{{-- What this order earns. Only for people allowed to see cost prices. --}}
@php
    $margin = app(\App\Domain\Erp\OrderMargin::class)->forOrder($document->id);
    $rupiah = fn (int $value): string => ($value < 0 ? '−' : '').'Rp'.number_format(abs($value), 0, ',', '.');
    $costFailed = old('description') !== null && old('amount') !== null;
@endphp
<section class="panel order-margin no-print" id="order-margin" aria-labelledby="order-margin-title">
    <div class="order-margin-head">
        <h2 id="order-margin-title">Margin</h2>
        <button type="button" class="secondary" data-toggle-panel="new-order-cost" aria-controls="new-order-cost" aria-expanded="{{ $costFailed ? 'true' : 'false' }}">@include('erp.icon', ['name' => 'plus'])Biaya langsung</button>
    </div>
    <dl class="margin-figures">
        <div><dt>Nilai jual</dt><dd>{{ $rupiah($margin['sales']) }}</dd></div>
        <div><dt>Modal barang</dt><dd>{{ $rupiah($margin['goods']) }}</dd><dd class="note">{{ $margin['actual'] ? 'Dari stok yang dikirim' : 'Perkiraan dari harga stok' }}</dd></div>
        <div><dt>Biaya langsung</dt><dd>{{ $rupiah($margin['direct']) }}</dd></div>
        <div class="margin-result">
            <dt>Margin</dt>
            @if($margin['margin'] === null)
                <dd>—</dd>
            @else
                <dd @class(['is-negative' => $margin['margin'] < 0])>{{ $rupiah($margin['margin']) }}</dd>
                @if($margin['percent'] !== null)<dd class="note">{{ number_format($margin['percent'], 1, ',', '.') }}% dari nilai jual</dd>@endif
            @endif
        </div>
    </dl>
    @if($margin['missing'] !== [])
        <p class="margin-missing">Modal belum ada untuk {{ implode(', ', $margin['missing']) }}. Catat pembelian barang ini di Biaya Operasional agar margin bisa dihitung.</p>
    @endif
    @if($margin['costs']->isNotEmpty())
        <ul class="margin-costs">
            @foreach($margin['costs'] as $cost)
                <li><span>{{ $cost->description }}</span><span class="tabular">{{ $rupiah((int) $cost->amount) }}</span>
                    <form method="post" action="{{ route('sales-orders.costs.destroy', [$document->id, $cost->id]) }}" data-confirm="Hapus biaya {{ $cost->description }}?">@csrf @method('DELETE')<button class="icon-button" aria-label="Hapus biaya {{ $cost->description }}">@include('erp.icon', ['name' => 'trash'])</button></form>
                </li>
            @endforeach
        </ul>
    @endif
    <form id="new-order-cost" class="form-grid margin-cost-form" method="post" action="{{ route('sales-orders.costs.store', $document->id) }}" @unless($costFailed) hidden @endunless>@csrf
        <label>Keterangan <input name="description" maxlength="120" required placeholder="Contoh: sablon, ongkir" value="{{ old('description') }}"></label>
        <label>Nominal (Rp) <input type="number" name="amount" min="1" required value="{{ old('amount') }}"></label>
        <div class="wide"><button>Simpan biaya</button> <small class="muted">Hanya untuk menghitung margin; tidak mencatat uang keluar.</small></div>
    </form>
</section>
