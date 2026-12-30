{{-- Vendor goods that arrived but are not in the total stock until someone confirms them. --}}
@if(($pendingReceipts ?? collect())->isNotEmpty())
    <section class="panel pending-receipts" aria-labelledby="pending-receipts-title">
        <h2 id="pending-receipts-title">Barang vendor menunggu konfirmasi</h2>
        <p class="muted">Cek jumlahnya. Setelah dikonfirmasi, barang masuk ke stok keseluruhan dan bisa dipakai.</p>
        <ul>
            @foreach($pendingReceipts as $receiptId => $lines)
                @php($first = $lines->first())
                <li>
                    <div>
                        <strong>{{ $first->vendor ?: 'Vendor' }}</strong> · <a href="{{ route('purchase-orders.show', $first->purchase_id) }}">{{ $first->purchase_number }}</a>
                        · datang {{ \Carbon\CarbonImmutable::parse($first->receipt_date)->format('d/m/Y') }}
                        <div class="muted small-text">@foreach($lines as $line){{ $line->product }}: {{ number_format($line->quantity, 0, ',', '.') }} pcs{{ $loop->last ? '' : ', ' }}@endforeach</div>
                    </div>
                    <form method="post" action="{{ route('stock.receipt.confirm', $receiptId) }}" data-confirm="Masukkan barang ini ke stok?">@csrf<button>Konfirmasi masuk stok</button></form>
                </li>
            @endforeach
        </ul>
    </section>
@endif
