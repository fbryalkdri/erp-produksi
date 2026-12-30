@extends('erp.layout')
@section('title', $work->number.' | CONTOH PRODUKSI')
@section('content')
@php($requiresDesign = (bool) ($work->requires_design ?? true))
@php($designCleared = !$requiresDesign || $designs->first()?->status === 'approved')
<header class="page-head"><div>@include('erp.back-link', ['fallback' => route('work-orders.index'), 'label' => 'Produksi'])<h1>{{ $work->number }}</h1><p>{{ $item->sku }} · {{ $item->name }}</p></div><div class="page-actions">@include('erp.status', ['status' => \App\Domain\Erp\WorkStage::status($work)])</div></header>
@include('erp.work-stage')
<section class="panel">
    <dl class="facts"><div><dt>Target</dt><dd>{{ $work->target_quantity }} pcs</dd></div><div><dt>Masuk WIP</dt><dd>{{ $work->issued }} pcs</dd></div>
        <div><dt>Hasil baik</dt><dd>{{ $work->good }} pcs</dd></div><div><dt>Reject</dt><dd>{{ $work->rejected }} pcs</dd></div>
        <div><dt>Target selesai</dt><dd>{{ $work->target_on ?? '—' }}</dd></div>
        <div><dt>Desain produksi</dt><dd>{{ $requiresDesign ? 'Perlu desain' : 'Tanpa desain' }}</dd></div>
    </dl>
    @if($work->notes)<p class="form-actions">{{ $work->notes }}</p>@endif
    @if($work->qc_notes)<p class="form-actions">{{ $work->qc_notes }}</p>@endif
    @if($work->status === 'ready' && $work->good > 0 && Gate::any(['delivery.manage', 'delivery.view']))
        <div class="form-actions"><a class="button secondary" href="{{ route('deliveries.index', ['order' => $item->sales_order_id]) }}">Lanjut ke Pengiriman</a></div>
    @endif
</section>
@can('production.manage')
    @if(in_array($work->status, ['waiting_design', 'queued'], true) && !$work->started_at)
        <details class="panel"><summary>Ubah work order</summary>
            <form class="form-grid form-actions" method="post" action="{{ route('work-orders.update', $work->id) }}">@csrf @method('PUT') @include('erp.order-return')
                <label>Target (pcs) <input name="target_quantity" type="number" min="1" value="{{ $work->target_quantity }}" required></label>
                <label>Penanggung jawab <select name="assigned_to" required>@foreach($assignees as $id=>$name)<option value="{{ $id }}" @selected($work->assigned_to === $id)>{{ $name }}</option>@endforeach</select></label>
                <label>Target selesai <input name="target_on" type="date" value="{{ $work->target_on }}"></label>
                @if(property_exists($work, 'requires_design'))
                    <label>Desain produksi
                        <select name="requires_design">
                            <option value="1" @selected($requiresDesign)>Perlu desain</option>
                            <option value="0" @selected(!$requiresDesign)>Tanpa desain</option>
                        </select>
                    </label>
                @endif
                <label class="wide">Catatan <textarea name="notes">{{ $work->notes }}</textarea></label>
                <div class="wide"><button>Simpan perubahan</button></div>
            </form>
        </details>
        <form class="panel" method="post" action="{{ route('work-orders.destroy', $work->id) }}" data-confirm="Hapus work order {{ $work->number }} yang belum dimulai beserta versi desainnya?">@csrf @method('DELETE') @include('erp.order-return')<button class="danger">Hapus work order</button></form>
    @endif
@endcan
@if($requiresDesign || $designs->isNotEmpty())
<section class="panel">
    <h2>Versi desain</h2>
    <ul class="record-list">@forelse($designs as $design)
        <li><a href="{{ route('work-orders.designs.show', [$work->id, $design->id]) }}">Unduh versi {{ $design->version }}</a>
            @include('erp.status', ['status'=>$design->status])
            @if($design->review_evidence)<p>{{ $design->review_evidence }}</p>@endif
            @can('production.manage') @if($requiresDesign && $loop->first && $design->status === 'pending' && $work->status !== 'ready')
                <form class="inline-form form-actions" method="post" action="{{ route('work-orders.designs.review', [$work->id, $design->id]) }}">@csrf
                    <label>Keputusan <select name="status"><option value="approved">Setujui desain</option><option value="revision">Minta revisi</option><option value="rejected">Tolak desain</option></select></label>
                    <label>Bukti atau alasan <input name="evidence" required></label><button>Simpan keputusan</button>
                </form>
            @endif @endcan
        </li>
    @empty<li class="muted">Belum ada desain yang diunggah.</li>@endforelse</ul>
    @if($requiresDesign && $work->status !== 'ready')
        <form class="inline-form form-actions" method="post" enctype="multipart/form-data" action="{{ route('work-orders.designs.store', $work->id) }}">@csrf
            <label>File desain <input type="file" name="design" accept="application/pdf,image/png,image/jpeg" required></label><button>Unggah versi baru</button>
        </form>
    @endif
</section>
@endif
<section class="panel"><h2>BOM produksi</h2>
    <ul class="record-list">
        <li>{{ $item->sku }} · {{ $item->name }} · {{ $work->target_quantity }} pcs target</li>
        @foreach($materials as $material)
            <li>{{ $material->sku }} · {{ $material->name }} · Rencana {{ $material->planned }} pcs · WIP {{ $material->issued - $material->returned }} pcs</li>
        @endforeach
    </ul>
    @can('production.manage') @unless($work->status === 'ready')
        <form class="inline-form form-actions" method="post" action="{{ route('work-orders.materials', $work->id) }}">@csrf
            <label>Bahan tambahan <select name="product_id" required><option value="">Pilih SKU</option>@foreach($selectMaterials->where('id', '!=', $item->product_id) as $product)<option value="{{ $product->id }}">{{ $product->sku }} · {{ $product->name }}</option>@endforeach</select></label>
            <label>Kebutuhan (pcs) <input name="planned" type="number" min="1" required></label><button class="secondary">Simpan kebutuhan</button>
        </form>
    @endunless @endcan
</section>
@if(in_array($work->status, ['queued', 'in_progress'], true) && $designCleared)
    @php($suggestedGood = $work->issued > 0 ? min($work->issued, $work->target_quantity) : $work->target_quantity)
    <section class="panel" id="hasil-qc">
        <h2>Selesaikan produksi</h2>
        <p class="muted">Isi hasil yang sudah dicek QC. Bahan utama diambil dari stok sejumlah hasil baik + reject, dan hasil baik siap dikirim.</p>
        <form class="form-grid" method="post" action="{{ route('work-orders.finish', $work->id) }}" data-confirm="Simpan hasil produksi? Bahan diambil dari stok dan hasil baik siap dikirim.">@csrf
            <label>Hasil baik (pcs) <input type="number" name="good" min="0" max="{{ $work->target_quantity }}" required value="{{ old('good', $suggestedGood) }}"></label>
            <label>Reject (pcs) <input type="number" name="rejected" min="0" required value="{{ old('rejected', $work->issued > $suggestedGood ? $work->issued - $suggestedGood : 0) }}"></label>
            <label>Tanggal selesai <input type="date" name="completed_on" value="{{ old('completed_on', \App\Domain\Erp\Documents::today()) }}" max="{{ \App\Domain\Erp\Documents::today() }}" required></label>
            <label class="wide">Alasan reject (wajib bila ada reject) <input name="qc_notes" maxlength="2000" value="{{ old('qc_notes') }}"></label>
            @if($work->issued > 0)<p class="wide muted small-text">Bahan yang sudah diambil: {{ number_format($work->issued, 0, ',', '.') }} pcs. Hasil baik + reject minimal sejumlah itu.</p>@endif
            <div class="wide actions">
                @if(Gate::any(['delivery.manage', 'delivery.view']))
                    <button type="submit" name="continue_to_delivery" value="1">Simpan dan buat surat jalan</button>
                    <button type="submit" class="secondary">Simpan hasil saja</button>
                @else
                    <button type="submit">Simpan hasil</button>
                @endif
            </div>
        </form>
    </section>
    <details class="panel">
        <summary>Langkah rinci (ambil bahan sebagian, bahan tambahan, biaya)</summary>
        @if($work->status === 'queued')
            <p class="muted">Pakai bila produksi berjalan bertahap.</p>
            <form method="post" action="{{ route('work-orders.start', $work->id) }}">@csrf<button class="secondary">Mulai produksi saja</button></form>
        @endif
@if($work->status === 'in_progress' && $designCleared)
    <section class="panel"><h2>Issue bahan</h2>
        <form class="inline-form" method="post" action="{{ route('work-orders.issue', $work->id) }}">@csrf
            <input type="hidden" name="request_key" value="{{ old('request_key', $key) }}">
            <label>Bahan <select name="product_id"><option value="{{ $item->product_id }}">{{ $item->sku }} · Bahan utama</option>@foreach($materials as $material)<option value="{{ $material->product_id }}">{{ $material->sku }} · {{ $material->name }}</option>@endforeach</select></label>
            <label>Jumlah masuk WIP (pcs) <input type="number" name="quantity" min="1" required></label>
            <label>Tanggal issue <input type="date" name="issue_date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
            <button>Posting issue</button>
        </form>
    </section>
    @if($materials->where(fn($material)=>$material->issued > $material->returned)->isNotEmpty())
        <section class="panel"><h2>Kembalikan sisa bahan tambahan</h2>
            <form class="inline-form" method="post" action="{{ route('work-orders.return-material', $work->id) }}">@csrf
                <input type="hidden" name="request_key" value="{{ old('request_key', $operationKeys['return']) }}">
                <label>Bahan <select name="work_material_id" required>@foreach($materials as $material) @if($material->issued > $material->returned)<option value="{{ $material->id }}">{{ $material->sku }} · {{ $material->issued - $material->returned }} pcs dalam WIP</option>@endif @endforeach</select></label>
                <label>Jumlah kembali (pcs) <input type="number" name="quantity" min="1" required></label>
                <label>Tanggal kembali <input type="date" name="returned_on" value="{{ \App\Domain\Erp\Documents::today() }}" required></label><button class="secondary">Kembalikan sisa</button>
            </form>
        </section>
    @endif
    @if($expenses->isNotEmpty())
        <section class="panel"><h2>Alokasi biaya dari expense terposting</h2>
            <form class="form-grid" method="post" action="{{ route('work-orders.allocate-expense', $work->id) }}" data-confirm="Pindahkan biaya terposting ke WIP order ini?">@csrf
                <input type="hidden" name="request_key" value="{{ old('request_key', $operationKeys['expense']) }}">
                <label>Expense <select name="expense_id" required>@foreach($expenses as $expense)<option value="{{ $expense->id }}">{{ $expense->number }} · {{ $expense->description }}</option>@endforeach</select></label>
                <label>Kategori <select name="category"><option value="direct_labor">Tenaga kerja langsung</option><option value="overhead">Overhead</option></select></label>
                <label>Nominal (Rp) <input type="number" name="amount" min="1" required></label>
                <label>Tanggal alokasi <input type="date" name="allocated_on" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                <label class="wide">Dasar alokasi <input name="reason" required></label><div class="wide"><button>Alokasikan ke WIP</button></div>
            </form>
        </section>
    @endif
    @if($work->issued > 0)
        <section class="panel">
            <h2>Hasil QC</h2>
            <form class="form-grid" method="post" action="{{ route('work-orders.complete', $work->id) }}" data-confirm="Posting hasil baik ke barang jadi dan catat reject?">@csrf
                <label>Hasil baik (pcs) <input type="number" name="good" min="0" required></label>
                <label>Reject total (pcs) <input type="number" name="rejected" value="0" min="0" required></label>
                <label>Reject abnormal (pcs) <input type="number" name="abnormal_rejected" value="0" min="0" required></label>
                <label>Tanggal QC <input type="date" name="completed_on" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                <label class="wide">Catatan QC atau alasan reject <input name="qc_notes"></label>
                <label class="wide check"><input type="checkbox" name="qc_approved" value="1" required> QC telah memeriksa hasil produksi</label>
                <div class="wide actions">
                    <button type="submit">Posting hasil QC</button>
                    @if(Gate::any(['delivery.manage', 'delivery.view']))
                        <button type="submit" name="continue_to_delivery" value="1" class="secondary">Posting hasil QC dan lanjut ke Pengiriman</button>
                    @endif
                </div>
            </form>
        </section>
    @endif
@endif
    </details>
@elseif(in_array($work->status, ['waiting_design', 'queued', 'in_progress'], true))
    <section class="panel" id="hasil-qc">
        <h2>Selesaikan produksi</h2>
        <p class="muted">Hasil produksi bisa diisi setelah desain terbaru disetujui. Bila order ini tidak memakai desain, buka "Ubah work order" lalu pilih Tanpa desain.</p>
    </section>
@endif
@endsection
