{{-- "Cara pakai": a header button that opens up to three short steps for this page, written for the account's role (owner, admin, sales, production). --}}
@php
    $user = auth()->user();
    $role = $user->role;
    $roleLabel = ['owner' => 'Owner', 'admin' => 'Admin', 'sales' => 'Sales', 'production' => 'Produksi'][$role] ?? null;
    $payment = $user->can('finance.post') ? 'Catat pembayaran dari halaman order: Terima pembayaran.' : 'Pembayaran dicatat oleh akun yang punya izin keuangan.';
    $guides = [
        'dashboard' => [
            'owner' => [
                'Kartu di atas merangkum penjualan dan uang bulan ini. Klik kartu untuk melihat rinciannya.',
                'Laporan laba rugi dan arus kas ada di menu Keuangan.',
                'Setiap halaman kerja punya tombol Cara pakai sendiri.',
            ],
            'admin' => [
                'Alur harian: order dikonfirmasi lalu langsung masuk ke Produksi. Setelah work order Selesai, kirim dengan surat jalan.',
                'Lanjutkan order dari tabel Order terbaru.',
                'Setiap halaman kerja punya tombol Cara pakai sendiri.',
            ],
            'sales' => [
                'Hubungi customer yang muncul di Perlu dihubungi.',
                'Tekan Buat order saat customer siap memesan.',
                'Order yang dikonfirmasi langsung masuk ke Produksi. Unggah desainnya di work order.',
            ],
            'production' => [
                'Kerjakan dari atas tabel Yang perlu dikerjakan: targetnya paling dekat.',
                'Buka work order untuk melihat detail order dan desainnya.',
                'Tekan Dikerjakan saat mulai, lalu Selesai setelah barangnya jadi.',
            ],
        ],
        'orders' => [
            'owner|admin' => [
                'Tekan Buat order, lalu isi customer, produk, dan jumlah.',
                'Setelah customer setuju, tekan Konfirmasi. Work order dibuat otomatis untuk Produksi.',
                'Ikuti kotak "Langkah berikutnya" di halaman order sampai selesai.',
            ],
            'sales' => [
                'Tekan Buat order, lalu isi customer, produk, dan jumlah.',
                'Setelah customer setuju, tekan Konfirmasi. Order langsung masuk ke Produksi.',
                'Unggah desain di work order, lalu pantau tahapnya di halaman order.',
            ],
            'production' => [
                'Order yang sudah dikonfirmasi otomatis muncul di sini.',
                'Buka order untuk melihat produk, jumlah, target selesai, dan desainnya.',
                'Data order hanya bisa dilihat. Perubahan dilakukan admin atau sales.',
            ],
        ],
        'production' => [
            'owner|admin' => [
                'Work order dibuat otomatis saat order dikonfirmasi.',
                'Setelah Produksi menekan Selesai, buka work order lalu isi Selesaikan produksi.',
                'Hasil baik langsung bisa dikirim lewat surat jalan.',
            ],
            'sales' => [
                'Work order muncul otomatis setelah order dikonfirmasi.',
                'Buka work order untuk mengunggah desain dari customer.',
                'Tahap Dikerjakan dan Selesai diisi tim produksi.',
            ],
            'production' => [
                'Daftar ini berisi semua pekerjaan dari order yang dikonfirmasi.',
                'Tekan Dikerjakan saat mulai bekerja.',
                'Tekan Selesai setelah barangnya jadi.',
            ],
        ],
        'work' => [
            'sales' => [
                'Unggah desain dari customer di bagian Desain.',
                'Tahap Dikerjakan dan Selesai diisi tim produksi.',
            ],
            'production' => [
                'Baca detail order dan buka desainnya sebelum mulai.',
                'Tekan Dikerjakan saat mulai, lalu Selesai setelah barangnya jadi.',
                'Ada yang kurang jelas? Tanyakan ke admin atau sales.',
            ],
        ],
        'deliveries' => [
            'owner|admin' => [
                'Buat surat jalan dari halaman order.',
                'Tekan Berangkatkan barang saat barang dikirim.',
                'Setelah sampai, tekan Konfirmasi diterima. Invoice terbit otomatis.',
            ],
        ],
        'invoices' => [
            'owner|admin' => [
                'Invoice terbit otomatis setelah barang diterima customer.',
                $payment,
                'Invoice salah atau ditolak customer? Buka lalu tekan Tolak invoice.',
            ],
        ],
        'products' => [
            'owner|admin' => [
                'Tambah produk beserta harga jualnya.',
                'Ubah stok keseluruhan dan stok bisa dipakai di detail produk.',
                'Barang dari vendor masuk stok setelah Konfirmasi masuk stok.',
            ],
            'sales' => [
                'Cek harga jual dan stok bisa dipakai sebelum membuat order.',
                'Stok di halaman ini hanya bisa dilihat. Perubahan dilakukan admin.',
                'Harga di order tetap bisa disesuaikan dengan kesepakatan customer.',
            ],
        ],
        'purchases' => [
            'owner|admin' => [
                'Catat barang yang dipesan ke vendor.',
                'Tandai Dikirim saat vendor mengirim barang.',
                'Saat barang datang tekan Selesai, lalu konfirmasi di Produk & stok.',
            ],
        ],
        'prospects' => [
            'owner|admin|sales' => [
                'Tekan Tambah prospek, lalu isi nama dan kontaknya.',
                'Tekan tombol di kartu untuk maju ke tahap berikutnya.',
                'Prospek siap memesan? Tekan Buat penawaran.',
            ],
        ],
        'stock' => [
            'production' => [
                'Daftar ini berisi bahan untuk pekerjaan produksi yang sedang berjalan.',
                'Bahan kurang? Kabari admin agar dipesankan ke vendor.',
            ],
        ],
    ];
    $steps = collect($guides[$page] ?? [])->first(fn (array $list, string $roles): bool => in_array($role, explode('|', $roles), true)) ?? [];
@endphp
@if($steps)
    <details class="filter-menu action-menu page-guide no-print">
        <summary class="button secondary menu-trigger">@include('erp.icon', ['name' => 'info'])<span class="page-guide-label">Cara pakai</span><svg class="stage-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
        <div class="panel">
            <p class="page-guide-title">Cara pakai{{ $roleLabel ? ' untuk '.$roleLabel : '' }}</p>
            <ol>@foreach($steps as $step)<li>{{ $step }}</li>@endforeach</ol>
        </div>
    </details>
@endif
