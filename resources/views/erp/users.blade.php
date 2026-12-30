@extends('erp.layout')
@section('title', 'Pengguna | CONTOH PRODUKSI')
@section('content')
    <header class="page-head"><h1>Pengguna</h1></header>
    <section class="panel">
        <h2>Tambah pengguna</h2>
        <form method="post" action="{{ route('settings.users.store') }}">
            @csrf
            <div class="form-grid">
                <label>Nama <input name="name" value="{{ old('name') }}" required></label>
                <label>Email <input type="email" name="email" value="{{ old('email') }}" required></label>
                <label>Kata sandi awal <input type="password" name="password" minlength="12" autocomplete="new-password" required></label>
                <label>Role <select name="role"><option value="sales">Sales</option><option value="production">Produksi</option>@if($isOwner)<option value="admin">Admin</option>@endif</select></label>
            </div>
            <div class="form-actions"><button>Tambah pengguna</button></div>
        </form>
    </section>
    <section class="panel">
        <h2>Daftar pengguna</h2>
        @include('erp.list-search', ['label' => 'Cari nama atau email pengguna', 'flat' => true])
        <div data-live-search-results="{{ $users->total() }}">
        @php($roleNames = ['owner' => 'Owner', 'admin' => 'Admin', 'sales' => 'Sales', 'production' => 'Produksi'])
        <ul class="record-list user-list">
            @foreach($users as $user)
                @php($editable = $user->role !== 'owner' && ($isOwner || $user->role !== 'admin') && $user->id !== auth()->id())
                <li>
                    <div class="user-row">
                        @include('erp.avatar', ['name' => $user->name])
                        <div class="user-who"><strong>{{ $user->name }}</strong><span class="muted">{{ $user->email }}</span></div>
                        <span class="user-role">{{ $roleNames[$user->role] ?? $user->role }}</span>
                        @include('erp.status', ['status' => $user->active ? 'active' : 'inactive'])
                    </div>
                    @if($editable)
                        <details class="user-edit">
                            <summary>Ubah akun</summary>
                            <form method="post" action="{{ route('settings.users.update', $user) }}">
                                @csrf @method('PUT')
                                <div class="form-grid user-fields">
                                    <label>Nama <input name="name" value="{{ $user->name }}" required></label>
                                    <label>Email <input name="email" type="email" value="{{ $user->email }}" required></label>
                                    <label>Role <select name="role" aria-label="Role {{ $user->name }}">@foreach($isOwner ? ['sales'=>'Sales','production'=>'Produksi','admin'=>'Admin'] : ['sales'=>'Sales','production'=>'Produksi'] as $id=>$label)<option value="{{ $id }}" @selected($user->role === $id)>{{ $label }}</option>@endforeach</select></label>
                                    <label>Status akun <select name="active"><option value="1" @selected($user->active)>Aktif</option><option value="0" @selected(!$user->active)>Nonaktif</option></select></label>
                                    <label class="wide">Reset kata sandi <input name="password" type="password" minlength="12" autocomplete="new-password" placeholder="Kosongkan jika tidak diganti"></label>
                                </div>
                                @if($isOwner && $user->role === 'admin')
                                    <fieldset class="user-grants">
                                        <legend>Izin tambahan admin</legend>
                                        @foreach([
                                            ['view_cost', 'Akses harga modal', 'Melihat harga modal produk.', $costAdmins],
                                            ['view_ledger', 'Akses arus kas &amp; jurnal', 'Laporan arus kas, saldo kas, dan daftar jurnal.', $ledgerAdmins],
                                            ['post_finance', 'Posting keuangan', 'Mencatat pembayaran customer, biaya, transfer antar rekening, dan posting tagihan vendor.', $postingAdmins],
                                            ['manage_accounts', 'Kelola rekening &amp; periode', 'Menambah atau mengubah rekening kas/bank dan membuka atau mengunci periode fiskal.', $accountAdmins],
                                        ] as [$field, $title, $hint, $granted])
                                            <label class="grant"><input type="hidden" name="{{ $field }}" value="0"><input type="checkbox" name="{{ $field }}" value="1" @checked($granted->has($user->id))><span><strong>{!! $title !!}</strong><small>{{ $hint }}</small></span></label>
                                        @endforeach
                                    </fieldset>
                                @endif
                                <div class="form-actions user-actions">
                                    <button>Simpan dan cabut sesi</button>
                                    @if($isOwner)<button type="submit" class="danger" form="delete-user-{{ $user->id }}">Hapus pengguna</button>@endif
                                </div>
                            </form>
                            @if($isOwner)<form id="delete-user-{{ $user->id }}" method="post" action="{{ route('settings.users.destroy', $user) }}" data-confirm="Hapus akun {{ $user->name }}? Akun yang sudah punya riwayat tidak bisa dihapus; pilih Nonaktif jika demikian." hidden>@csrf @method('DELETE')</form>@endif
                        </details>
                    @endif
                </li>
            @endforeach
        </ul>
        {{ $users->links() }}
        </div>
    </section>
@endsection
