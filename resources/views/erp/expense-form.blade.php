@extends('erp.layout')
@section('title', 'Catat pengeluaran | CONTOH PRODUKSI')
@section('content')
<header class="page-head"><div><a class="breadcrumb" href="{{ route('purchase-orders.index') }}">← Pembelian</a><h1>Catat pengeluaran</h1><p class="muted">Untuk pengeluaran rutin tanpa vendor, misalnya tagihan listrik, internet, gaji, atau bensin. Pembelian bahan stok tetap memakai PO dan penerimaan.</p></div></header>
<form method="post" action="{{ route('expenses.record') }}" data-expense-form>
    @csrf
    <section class="panel form-grid">
        <label>Tanggal pengeluaran <input type="date" name="expense_on" value="{{ old('expense_on', \App\Domain\Erp\Documents::today()) }}" max="{{ \App\Domain\Erp\Documents::today() }}" required></label>
        <label>Nama pengeluaran <input name="description" maxlength="255" value="{{ old('description') }}" placeholder="Contoh: Tagihan listrik Desember" required></label>
        <label>Jenis pengeluaran <select name="category" required><option value="">Pilih jenis</option>
            @foreach($types as $type)<option value="{{ $type }}" @selected(old('category') === $type)>{{ $type }}</option>@endforeach
        </select></label>
        <label>Dilakukan oleh <input name="spent_by" maxlength="120" list="expense-people" value="{{ old('spent_by', $spender) }}" required>
            <datalist id="expense-people">@foreach($people as $name)<option value="{{ $name }}">@endforeach</datalist>
            <small>Orang yang mengeluarkan atau membayar uangnya.</small></label>
        <label>Status <select name="status" required data-expense-status>
            @foreach($statuses as $value => $label)<option value="{{ $value }}" @selected(old('status', 'paid') === $value)>{{ $label }}</option>@endforeach
        </select><small>Draft belum masuk pembukuan. Belum dibayar dicatat sebagai utang. Lunas langsung mengurangi kas atau bank.</small></label>
        <label>Nilai (Rp) <input type="number" name="amount" min="1" step="1" inputmode="numeric" value="{{ old('amount') }}" required></label>
        <label data-expense-paid-from>Dibayar dari <select name="paid_from"><option value="">Pilih kas atau bank</option>
            @foreach($accounts as $id => $name)<option value="{{ $id }}" @selected((string)old('paid_from') === (string)$id)>{{ $name }}</option>@endforeach
        </select></label>
    </section>
    <div class="form-actions"><button type="submit">Simpan pengeluaran</button></div>
</form>
@endsection
