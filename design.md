# Design System — ERP CONTOH PRODUKSI (v2, monokrom)

Acuan visual: dashboard "Salleist". Dunia visualnya monokrom hitam–abu, kartu putih membulat di atas kanvas abu dingin, dan satu kartu "hero" gelap per layar. Versi ini menggantikan sistem hijau/krem sebelumnya.

Implementasinya ada di `public/erp.css` (token di `:root` dan lapisan "Theme: monochrome workspace"), Inter self-hosted di `public/fonts/inter`, dan partial `erp.icon` (Lucide), `erp.avatar`, serta `erp.status`.

## 1. Prinsip

- **Warna dipakai untuk makna, bukan dekorasi.** Seluruh UI hitam/abu. Warna hanya muncul pada status (hijau, biru, kuning, merah) dan peringatan.
- **Satu titik gelap per layar.** Gradien gelap hanya untuk menu aktif, tombol utama, dan satu KPI hero. Jangan memakainya pada kartu lain.
- **Kartu tanpa border.** Pemisahan datang dari beda kanvas (#F4F4F5) dan kartu (#FFF), ditambah bayangan sangat tipis.
- **Data dulu.** Angka memakai `tabular-nums`, rata kanan untuk nilai uang.

## 2. Token warna

| Token | Nilai | Pakai |
|---|---|---|
| `--wash` | `#F4F4F5` | Kanvas halaman, tombol sekunder, ubin ikon |
| `--paper` | `#FFFFFF` | Kartu, input, topbar search |
| `--tint` | `#FAFAFA` | Hover baris tabel |
| `--line` | `#EFEFF1` | Garis baris tabel, pemisah list |
| `--line-strong` | `#E4E4E7` | Outline ubin ikon, tombol sekunder di header |
| `--ink` | `#111113` | Teks utama, aksen |
| `--muted` / `--subtle` | `#6B6B72` | Teks sekunder, header tabel (4.8:1 di kanvas) |
| `--surface-dark` | `linear-gradient(180deg,#323237,#111113)` | Menu aktif, tombol utama, KPI hero, panel login |
| `--success` | `#15803D` | Status selesai/aktif |
| `--info` | `#1D4ED8` | Status sedang berjalan (dikonfirmasi, pengerjaan, siap kirim, pengantaran) |
| `--warning` | `#B45309` | Status menunggu/sebagian |
| `--danger` | `#B91C1C` | Batal, gagal, aksi hapus, KPI lewat janji |
| `--neutral` | `#52525B` | Draft, nonaktif |

Semua warna teks lolos WCAG AA (≥4.5:1) di atas putih dan kanvas.

## 3. Tipografi

- Inter 400/500/600. Hindari 700.
- H1 1.625rem/500, tracking −0.02em. Sapaan dashboard: nama depan dibuat 600.
- H2 panel 1rem/500.
- Nilai KPI 1.75rem/500, tracking −0.02em (1.25rem di mobile).
- Header tabel 0.75rem/500, muted, tanpa latar.
- Tidak ada eyebrow/kicker di atas judul, dan tidak ada teks bergradien.

## 4. Bentuk dan kedalaman

- Radius kartu (`--radius-lg`) 14px. Kontrol (`--radius`) 10px. Ubin ikon 10–12px. Chip status di header dan user chip berbentuk pil.
- `--lift`: bayangan 1–2px untuk kartu.
- `--float`: untuk tooltip, popover filter, dan toast.

## 5. Komponen

- **Sidebar**: kartu putih lengket. Dashboard dan Laporan di atas tanpa label, lalu kelompok lipat `<details class="nav-group">` mengikuti alur kerja: Penjualan, Produksi & gudang, Keuangan, Data master, Pengaturan. Kelompok halaman aktif selalu terbuka; kelompok lain mengingat status buka/tutup di `localStorage` (default: Penjualan terbuka). Item aktif adalah pil gradien gelap dengan teks putih, dan setiap menu punya ikon sendiri. Tombol Keluar ada di dasar sidebar. Di ≤780px semua kelompok dibuka dan diratakan menjadi satu strip geser.
- **Topbar**: pencarian berbentuk pil putih (ikon search, placeholder "Cari order atau customer…", petunjuk `Ctrl K`/`⌘K` yang memfokuskan input). Hasilnya dikirim ke daftar order. Di kanan ada user chip (avatar, nama, email) yang menuju profil. Tidak ada lonceng, karena fitur notifikasi belum ada.
- **Tombol**: utama memakai gradien gelap. Sekunder abu `--wash`; di header halaman berupa putih dengan outline. Hapus memakai latar merah muda dengan teks merah. `.small` untuk aksi di dalam panel.
- **KPI**: label di kiri atas, ubin ikon di kanan atas, nilai besar di bawah. KPI pertama `hero` (gelap, ubin ikon putih). `is-alert` mewarnai nilai dan ubin ikon merah.
- **Status**: teks berwarna dengan titik, tanpa latar. Di header detail, status dibungkus pil putih ber-outline.
- **Tabel**: header polos dan muted, baris dipisah hairline. Kolom aksi memakai ikon `⋯` atau tempat sampah sebagai `.icon-button`.
- **Grafik tren**: area chart SVG inline, garis hitam 2px, isi gradien hitam 16%→0, grid putus-putus. Titik tertinggi diberi marker, titik putih, dan tooltip putih. Sumbu memakai format uang singkat (rb/jt/M).
- **Produk terlaris**: daftar dengan ubin ikon paket, nama + SKU · jumlah order, serta pcs dan nilai di kanan.
- **Cara pakai halaman** (`erp.page-guide`): tombol sekunder "Cara pakai" di deret tombol header halaman kerja (Order, Produksi, Surat jalan, Invoice, Produk & stok, Biaya Operasional). Membuka kartu "Cara pakai untuk <Peran>" berisi maksimal 3 langkah bernomor yang ditulis per peran (owner, admin, sales, produksi), juga di Dashboard, Prospek, dan Persediaan; tertutup saat klik di luar atau Escape. Dashboard tidak punya panduan.
- **Filter dashboard**: `<details>` "Filter" berupa popover; otomatis terbuka dengan badge jumlah bila ada filter aktif.
- **Progres order**: `order-progress` di atas detail order, berisi lima langkah (Konfirmasi, Produksi, Pengiriman, Tagihan, Lunas). Langkah selesai berupa titik hitam dengan centang, langkah saat ini bercincin hitam, dan langkah berikutnya abu. Di bawahnya kotak `next-step` (latar `--wash`, ikon di kiri, tanpa garis samping) menyebut satu tindakan berikutnya beserta tombol atau tautan ke bagiannya. Pola `next-step` yang sama dipakai untuk invoice draft.
- **Pilihan arah**: `.choice-row` berisi `.choice`, yaitu radio berbentuk tombol abu yang saat dipilih menjadi putih dengan outline hitam. Form pembayaran memakainya untuk "Uang masuk dari customer / Uang keluar ke vendor" dan menyembunyikan kolom pihak lain.
- **Kolom wajib**: `erp.js` menambahkan `*` merah (`.req`) ke label kolom ber-`required`, dan form besar mendapat keterangan "* wajib diisi". Istilah yang tidak umum diberi `<small>` penjelasan di bawah input.
- **Empty state**: ubin abu 44px dengan ikon inbox Lucide, lalu kalimat yang menjelaskan langkah berikutnya.
- **Notifikasi**: toast gelap di kanan bawah (ikon centang hijau, hilang otomatis setelah 6 detik). Error memakai alert merah di atas konten.
- **Login**: kartu gelap di kiri (44%, radius 20px) berisi logo putih, pernyataan besar "Operasional sablon cup CONTOH PRODUKSI, dari penawaran sampai tagihan.", stepper alur Penawaran → Order → Produksi → Pengiriman → Invoice, dan footer #ContohUntukmu. Simbol kubus menjadi watermark 4.5% yang terpotong di pojok kanan bawah. Form di kanan tanpa kartu: input 3rem dengan ikon, tombol lihat sandi, tombol Masuk dengan status memproses (spinner, dinonaktifkan), dan catatan lupa sandi. Di ≤900px panel kiri disembunyikan dan logo hitam tampil di atas form.

## 6. Logo

- Sumber: `Logo CONTOH v2-01.png` (simbol kubus "IMP" + "CONTOH PRODUKSI"). Aset turunan ada di `public/brand/`: `logo.png` (hitam, transparan), `logo-white.png` (untuk latar gelap), `mark.png` (simbol saja), `favicon.png`, dan `apple-touch-icon.png`.
- Logo dipakai utuh sebagai `<img class="logo" alt="CONTOH PRODUKSI">` di dalam `.wordmark`. Tinggi 2.75rem di sidebar (2.25rem di mobile), 3.25rem di panel login, dan 2.5rem di halaman error.
- Di latar terang pakai versi hitam; di gradien gelap (login) pakai versi putih. Jangan diberi warna lain, bayangan, atau bingkai, dan jangan memisahkan teksnya dari simbol.

## 7. Ikon

Lucide, stroke 1.5, ukuran 1.25rem (1rem di tombol kecil), melalui `@include('erp.icon', ['name' => ...])`. Tambah path baru ke `resources/views/erp/icon.blade.php`; jangan memakai emoji atau ikon buatan sendiri.

## 8. Responsif

- ≤1100px: grid insight dan dashboard menjadi satu kolom.
- ≤780px: sidebar menjadi strip navigasi horizontal (item aktif digulir ke tengah). Topbar menyisakan search dan avatar. KPI dua kolom dengan ikon di kiri label. Popover filter selebar layar. Tabel dapat digulir (min 38rem). Toast selebar layar di bawah.
- Print: sidebar, topbar, toast, dan kolom aksi disembunyikan.

## 9. Larangan

- Warna aksen selain hitam (misalnya kembali ke hijau brand) untuk elemen non-status.
- Lebih dari satu kartu gelap di satu layar.
- Border tebal atau kartu ber-outline sebagai pemisah utama.
- Label status dengan latar warna penuh.
