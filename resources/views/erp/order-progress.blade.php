@php
    $status = $document->status;
    $stage = $summary->stage ?? 'dibuat';
    if (in_array($stage, ['dibuat', 'produksi'], true) && $status !== 'draft' && ($fulfillment['delivered'] ?? false)) {
        $stage = ($summary->payment_status ?? null) === 'lunas' ? 'selesai' : 'pengantaran';
    }
    $paid = (int) ($billing->paid ?? 0);
    $total = (int) $document->total;
    $outstanding = max(0, $total - $paid);
    $dueOn = \App\Domain\Erp\Sales::paymentDueOn($summary->shipped_on ?? null);
    $stages = array_keys(\App\Domain\Erp\Sales::ORDER_STAGES);
    $currentIndex = array_search($stage, $stages, true);
    $canBill = auth()->user()->can('invoice.draft');
    $next = match ($stage) {
        'dibuat' => $status === 'draft'
            ? ['text' => 'Periksa item, tanggal, dan alamat. Jika sudah benar, konfirmasi order supaya bisa diproduksi.', 'confirm' => true]
            : ($jobs->isEmpty()
                ? ['text' => 'Order sudah dikonfirmasi. Buat work order agar tim produksi mulai mengerjakan.', 'link' => ['#order-production', 'Ke bagian produksi']]
                : ['text' => 'Order sudah masuk ke Produksi. Setelah tim produksi menekan Selesai, isi Selesaikan produksi di halaman work order.', 'link' => ['#order-production', 'Lihat work order']]),
        'produksi' => $status === 'siap_kirim'
            ? ['text' => 'Barang jadi sudah tersedia. Buat surat jalan untuk mengantar. Invoice bisa dibuat nanti.', 'link' => ['#order-delivery', 'Ke bagian surat jalan']]
            : ($jobs->isEmpty()
                ? ['text' => 'Order ditandai sedang diproduksi. Buat work order bila produksi ingin dicatat di sistem, atau klik Pengantaran saat barang dikirim.', 'link' => ['#order-production', 'Ke bagian produksi']]
                : ['text' => 'Produksi sedang berjalan. Pantau progres dan hasil QC di work order.', 'link' => ['#order-production', 'Lihat work order']]),
        'pengantaran' => $status === 'pengantaran' && ! ($fulfillment['delivered'] ?? false)
            ? ['text' => 'Barang sedang diantar. Konfirmasi penerimaan di surat jalan setelah customer menerima barang.'.($dueOn ? ' Termin bayar '.\App\Domain\Erp\Sales::PAYMENT_TERM_DAYS.' hari, jatuh tempo '.\Carbon\CarbonImmutable::parse($dueOn)->format('d/m/Y').'.' : ''), 'link' => ['#order-delivery', 'Lihat surat jalan']]
            : ['text' => (($summary->billing_status ?? null) === 'belum_invoice' ? 'Barang sudah diterima. Buat invoice, lalu tunggu pembayaran.' : 'Barang sudah diterima. Menunggu pembayaran sisa Rp'.number_format($outstanding, 0, ',', '.').'.').($dueOn ? ' Jatuh tempo '.\Carbon\CarbonImmutable::parse($dueOn)->format('d/m/Y').'.' : ''), 'link' => $canBill ? ['#order-invoice', ($summary->billing_status ?? null) === 'belum_invoice' ? 'Buat invoice' : 'Lihat invoice'] : null],
        'selesai' => ($summary->payment_status ?? null) === 'lunas' ? null
            : ['text' => 'Order ditandai selesai, tetapi pembayaran belum lunas. Sisa Rp'.number_format($outstanding, 0, ',', '.').'.', 'link' => $canBill ? ['#order-invoice', 'Lihat invoice'] : null],
        default => null,
    };
    $canChangeStage = auth()->user()->can('sales.manage') && \App\Domain\Erp\Documents::supportsOrderFlags();
    $systemIndex = array_search($summary->system_stage ?? 'dibuat', $stages, true);
@endphp
@if($status === 'cancelled')
    <section class="panel next-step is-muted no-print" aria-label="Status order">
        @include('erp.icon', ['name' => 'info'])
        <div><strong>Order ditolak.</strong> Order ini disimpan sebagai riwayat. Alasannya ada di Riwayat di bawah.</div>
    </section>
@else
    <section class="panel order-progress no-print" aria-labelledby="order-progress-title">
        <h2 id="order-progress-title" class="sr-only">Progres order</h2>
        <ol class="progress-steps">
            @foreach(\App\Domain\Erp\Sales::ORDER_STAGES as $key => $label)
                @php($done = $loop->index < $currentIndex || $stage === 'selesai')
                @php($stepContent = view('erp.order-step', ['done' => $done, 'key' => $key, 'label' => $label, 'number' => $loop->iteration, 'current' => $key === $stage])->render())
                <li class="{{ $done ? 'is-done' : ($key === $stage ? 'is-current' : '') }}" @if($key === $stage) aria-current="step" @endif>
                    @if($canChangeStage && $key !== $stage && $loop->index >= $systemIndex)
                        <form method="post" action="{{ route('sales-orders.stage', $document->id) }}" data-confirm="Ubah tahap order ke {{ $label }}?{{ $status === 'draft' && $key !== 'dibuat' ? ' Order draft akan dikonfirmasi.' : '' }}">@csrf
                            <input type="hidden" name="stage" value="{{ $key }}">
                            <button type="submit" class="step-button" title="Ubah tahap ke {{ $label }}">{!! $stepContent !!}</button>
                        </form>
                    @else
                        {!! $stepContent !!}
                    @endif
                </li>
            @endforeach
        </ol>
        @if($canChangeStage)<p class="muted small-text progress-hint">Klik tahap untuk mengubahnya. Tahap tidak bisa mundur melewati dokumen yang sudah ada.</p>@endif
        <div class="next-step">
            @include('erp.icon', ['name' => $next ? 'arrow-right' : 'circle-check'])
            <div>
                @if($next)
                    <strong>Langkah berikutnya</strong>
                    <p>{{ $next['text'] }}</p>
                @else
                    <strong>Order selesai dan lunas.</strong>
                    <p>Semua langkah sudah tuntas. Anda bisa membuat repeat order bila customer memesan lagi.</p>
                @endif
            </div>
        </div>
    </section>
@endif
