@extends('erp.layout')
@section('title', 'Kas & bank | CONTOH PRODUKSI')
@section('content')
@php
    $expenseFailed = old('category') !== null || old('description') !== null;
    $transferFailed = old('from_account_id') !== null || old('to_account_id') !== null;
@endphp
@section('book-actions')
    <button type="button" class="secondary" data-toggle-panel="new-expense" aria-controls="new-expense" aria-expanded="{{ $expenseFailed ? 'true' : 'false' }}">@include('erp.icon', ['name' => 'plus'])Catat biaya lain</button>
    <button type="button" class="secondary" data-toggle-panel="new-transfer" aria-controls="new-transfer" aria-expanded="{{ $transferFailed ? 'true' : 'false' }}">@include('erp.icon', ['name' => 'repeat'])Pindah dana</button>
@endsection
@include('erp.books-head', ['active' => 'bank'])
<div class="books-forms">
    <section class="panel" id="new-expense" @unless($expenseFailed) hidden @endunless><h2>Catat biaya atau pengeluaran lain</h2>
        <p class="muted panel-lead">Pilih akun yang sesuai untuk beban, prive, atau aset tetap. Simpan sebagai draft, lalu posting di Daftar biaya. Tagihan vendor dan belanja stok dicatat di menu Tagihan atau Biaya Operasional.</p>
        <form class="form-grid" method="post" enctype="multipart/form-data" action="{{ route('expenses.store') }}">@csrf
            <label>Kategori <input name="category" required></label><label>Keterangan <input name="description" required></label>
            <label>Akun jurnal <select name="expense_account_id"><option value="">Otomatis dari kategori</option>@foreach($expenseAccounts as $account)<option value="{{ $account->id }}" @selected((string)old('expense_account_id') === (string)$account->id)>{{ $account->code }} · {{ $account->name }}</option>@endforeach</select><small>Prive masuk ekuitas; aset tetap masuk aset. Barang stok melalui PO dan penerimaan.</small></label>
            <label>Vendor <select name="vendor_id"><option value="">Opsional</option>@foreach($vendors as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
            <label>Tanggal biaya <input type="date" name="expense_on" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
            <label>Nominal (Rp) <input type="number" min="1" name="amount" required></label>
            <label>Bukti biaya (opsional) <input type="file" name="proof" accept="application/pdf,image/png,image/jpeg"><small>Nota, invoice pemasok, atau bukti transfer. JPG, PNG, atau PDF; maksimal 8 MB.</small></label>
            <div class="wide"><button>Simpan draft biaya</button></div>
        </form>
    </section>
    <section class="panel" id="new-transfer" @unless($transferFailed) hidden @endunless><h2>Pindah dana antar-rekening</h2>
        <p class="muted panel-lead">Misalnya setor kas tunai ke bank atau pindah saldo antar-bank. Langsung tercatat di pembukuan.</p>
        <form class="form-grid" method="post" action="{{ route('accounting.transfer') }}" data-confirm="Posting transfer internal ini?">@csrf
            <input type="hidden" name="request_key" value="{{ old('request_key', $key) }}">
            <label>Dari <select name="from_account_id" required><option value="">Rekening asal</option>@foreach($accounts as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
            <label>Ke <select name="to_account_id" required><option value="">Rekening tujuan</option>@foreach($accounts as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
            <label>Tanggal transfer <input type="date" name="transfer_on" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
            <label>Nominal (Rp) <input type="number" min="1" name="amount" required></label>
            <div class="wide"><button>Posting transfer</button></div>
        </form>
    </section>
</div>
<section class="panel">
    <h2>Transfer terakhir</h2>
    <ul class="record-list">
        @forelse($transfers as $transfer)
            <li>{{ $transfer->number }} · {{ $transfer->transfer_on }} · Rp{{ number_format($transfer->amount, 0, ',', '.') }} @include('erp.status', ['status'=>$transfer->status])
                @can('finance.reverse') @if($transfer->status === 'posted')
                    <form method="post" class="inline-form form-actions" action="{{ route('journal-entries.reverse', $transfer->id) }}" data-confirm="Posting reversal transfer internal ini?">@csrf
                        <label>Tanggal reversal <input type="date" name="date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                        <label>Alasan <input name="reason" required></label><button class="secondary">Balik transfer</button>
                    </form>
                @endif @endcan
            </li>
        @empty<li class="muted">Belum ada transfer internal.</li>@endforelse
    </ul>
</section>
<section class="panel" id="daftar-biaya">
    <h2>Daftar biaya</h2>
    @include('erp.list-search', ['label' => 'Cari nama, jenis, atau nomor biaya', 'flat' => true])
    <div data-live-search-results="{{ $expenses->total() }}">
    <ul class="record-list">@forelse($expenses as $expense)
        <li>
            <strong>{{ $expense->number }}</strong> · {{ $expense->description }}@if($expense->category) · {{ $expense->category }}@endif @if($expense->spent_by) · oleh {{ $expense->spent_by }}@endif · Rp{{ number_format($expense->amount, 0, ',', '.') }} @include('erp.status', ['status'=>$expense->status])
            @if($expense->proof_path)<a href="{{ route('expenses.proof', $expense->id) }}">Unduh bukti</a>@endif
            <form method="post" enctype="multipart/form-data" action="{{ route('expenses.proof.store', $expense->id) }}" class="inline-form form-actions">@csrf
                <label>{{ $expense->proof_path ? 'Ganti lampiran' : 'Tambahkan lampiran' }} <input type="file" name="proof" accept=".jpg,.jpeg,.png,.pdf" required></label><button type="submit">Simpan bukti</button>
            </form>
            @if($expense->status === 'draft')
                <details class="form-actions"><summary>Ubah draft biaya</summary>
                    <form method="post" class="form-grid form-actions" action="{{ route('expenses.update', $expense->id) }}">@csrf @method('PUT')
                        <label>Kategori <input name="category" value="{{ $expense->category }}" required maxlength="100"></label>
                        <label>Keterangan <input name="description" value="{{ $expense->description }}" required maxlength="255"></label>
                        <label>Dilakukan oleh <input name="spent_by" value="{{ $expense->spent_by }}" maxlength="120"></label>
                        <label>Akun jurnal <select name="expense_account_id"><option value="">Otomatis dari kategori</option>@foreach($expenseAccounts as $account)<option value="{{ $account->id }}" @selected((string)old('expense_account_id', $expense->expense_account_id) === (string)$account->id)>{{ $account->code }} · {{ $account->name }}</option>@endforeach</select></label>
                        <label>Vendor <select name="vendor_id"><option value="">Opsional</option>@foreach($vendors as $id => $name)<option value="{{ $id }}" @selected($expense->vendor_id === $id)>{{ $name }}</option>@endforeach</select></label>
                        <label>Tanggal biaya <input name="expense_on" type="date" value="{{ $expense->expense_on }}" required></label>
                        <label>Nominal (Rp) <input name="amount" type="number" min="1" value="{{ $expense->amount }}" required></label>
                        <div class="wide"><button>Simpan perubahan</button></div>
                    </form>
                </details>
                <form method="post" class="form-actions" action="{{ route('expenses.approve', $expense->id) }}" data-confirm="Setujui dan posting biaya sebagai utang?">@csrf<button>Posting biaya</button></form>
                <form method="post" class="form-actions" action="{{ route('expenses.destroy', $expense->id) }}" data-confirm="Hapus draft biaya {{ $expense->number }} secara permanen?">@csrf @method('DELETE')<button class="danger">Hapus draft</button></form>
            @elseif($expense->status === 'payable')
                <form method="post" class="inline-form form-actions" action="{{ route('expenses.pay', $expense->id) }}" data-confirm="Posting pembayaran biaya ini?">@csrf
                    <label>Rekening bayar <select name="account_id" required>@foreach($accounts as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
                    <label>Tanggal bayar <input type="date" name="paid_on" value="{{ \App\Domain\Erp\Documents::today() }}" required></label><button>Posting pembayaran biaya</button>
                </form>
            @endif
        </li>
    @empty<li class="muted">{{ request('q') ? 'Tidak ada biaya yang cocok dengan pencarian.' : 'Belum ada biaya operasional.' }}</li>@endforelse</ul>{{ $expenses->links() }}
    </div>
</section>
<section class="panel">
    <h2>Cocokkan mutasi bank</h2>
    <p class="muted panel-lead">Impor atau catat mutasi dari rekening koran. Pembayaran transfer dengan akun perantara baru memengaruhi saldo bank saat dicocokkan di sini.</p>
    <details><summary>Impor statement CSV</summary>
        <p class="muted form-actions">Kolom CSV: external_reference, statement_on, description, amount. Gunakan tanggal YYYY-MM-DD dan nominal bertanda tanpa pemisah ribuan.</p>
        <form class="inline-form" method="post" enctype="multipart/form-data" action="{{ route('bank-statements.import') }}">@csrf
            <label>Rekening <select name="account_id" required>@foreach($accounts as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
            <label>Statement CSV <input type="file" name="statement" accept=".csv,text/csv" required></label><button>Impor mutasi</button>
        </form>
    </details>
    <details><summary>Catat mutasi statement</summary>
        <form method="post" class="form-grid form-actions" action="{{ route('bank-statements.store') }}">@csrf
            <label>Rekening <select name="account_id" required>@foreach($accounts as $id=>$name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></label>
            <label>Tanggal mutasi <input type="date" name="statement_on" required></label>
            <label>Referensi statement <input name="external_reference" required></label><label>Keterangan <input name="description" required></label>
            <label>Nominal bertanda (Rp) <input type="number" name="amount" required><small>Positif untuk masuk, negatif untuk keluar.</small></label>
            <div class="wide"><button>Simpan mutasi statement</button></div>
        </form>
    </details>
    <ul class="record-list form-actions">@forelse($statements as $statement)
        @php($remaining = abs($statement->amount) - ($statement->matched ?? 0))
        <li><strong>{{ $statement->external_reference }}</strong> · {{ $statement->account }} · {{ $statement->statement_on }} · Rp{{ number_format($statement->amount, 0, ',', '.') }}
            <span class="status">{{ $remaining === 0 ? 'Cocok' : 'Sisa Rp'.number_format($remaining, 0, ',', '.') }}</span>
            @if($remaining > 0)
                @php($candidates = $outstandingPayments->filter(fn ($payment) => $payment->account_id === $statement->account_id && (bool)$payment->customer_id === ($statement->amount > 0) && $payment->actual_paid_on <= $statement->statement_on))
                @if($candidates->isNotEmpty())
                    <form class="inline-form form-actions" method="post" action="{{ route('bank-statements.match-payment', $statement->id) }}">@csrf
                        <label>Pembayaran menunggu bank <select name="payment_id" required><option value="">Pilih pembayaran</option>@foreach($candidates as $payment)<option value="{{ $payment->id }}">{{ $payment->number }} · sisa Rp{{ number_format($payment->amount - ($payment->matched ?? 0), 0, ',', '.') }}</option>@endforeach</select></label>
                        <label>Nominal cocok (Rp) <input name="amount" type="number" min="1" max="{{ $remaining }}" required></label><button>Cocokkan pembayaran</button>
                    </form>
                @endif
                <form class="inline-form form-actions" method="post" action="{{ route('bank-statements.match', $statement->id) }}">@csrf
                    <label>Baris jurnal kas yang sudah dicatat <select name="journal_line_id" required><option value="">Pilih baris kas/bank</option>@foreach($cashLines as $line)<option value="{{ $line->id }}">{{ $line->number }} · {{ $line->account }} · Rp{{ number_format($line->debit - $line->credit, 0, ',', '.') }}</option>@endforeach</select></label>
                    <label>Nominal cocok (Rp) <input name="amount" type="number" min="1" max="{{ $remaining }}" required></label><button>Cocokkan</button>
                </form>
            @endif
            @foreach($paymentMatches->where('bank_statement_line_id', $statement->id) as $match)
                <div class="form-actions">{{ $match->number }} · cocok Rp{{ number_format($match->amount, 0, ',', '.') }}
                    @can('finance.reverse')<form class="inline-form form-actions" method="post" action="{{ route('bank-payment-matches.reverse', $match->id) }}" data-confirm="Balik rekonsiliasi pembayaran ini?">@csrf
                        <label>Tanggal pembatalan <input type="date" name="date" value="{{ \App\Domain\Erp\Documents::today() }}" required></label>
                        <label>Alasan <input name="reason" required></label><button class="secondary">Batalkan kecocokan</button>
                    </form>@endcan
                </div>
            @endforeach
            @if((int) ($statement->matched ?? 0) === 0)
                <details class="form-actions"><summary>Ubah mutasi</summary>
                    <form method="post" class="form-grid form-actions" action="{{ route('bank-statements.update', $statement->id) }}">@csrf @method('PUT')
                        <label>Rekening <select name="account_id" required>@foreach($accounts as $id=>$name)<option value="{{ $id }}" @selected($statement->account_id === $id)>{{ $name }}</option>@endforeach</select></label>
                        <label>Tanggal mutasi <input type="date" name="statement_on" value="{{ $statement->statement_on }}" required></label>
                        <label>Referensi statement <input name="external_reference" value="{{ $statement->external_reference }}" required></label>
                        <label>Keterangan <input name="description" value="{{ $statement->description }}" required></label>
                        <label>Nominal bertanda (Rp) <input type="number" name="amount" value="{{ $statement->amount }}" required></label>
                        <div class="wide"><button>Simpan perubahan</button></div>
                    </form>
                </details>
                <form method="post" class="form-actions" action="{{ route('bank-statements.destroy', $statement->id) }}" data-confirm="Hapus mutasi {{ $statement->external_reference }} yang belum dicocokkan?">@csrf @method('DELETE')<button class="danger">Hapus mutasi</button></form>
            @endif
        </li>
    @empty<li class="muted">Belum ada mutasi statement.</li>@endforelse</ul>{{ $statements->links() }}
</section>
@endsection
