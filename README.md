# Contoh ERP Produksi

ERP untuk usaha sablon kemasan (cup, paper cup, lunch box), dari prospek sampai laporan keuangan.

> Repo portofolio. Nama usaha "Contoh" dan logonya fiktif. Pelanggan, kontak, rekening, dan transaksi di dalamnya fiktif.

![Dashboard](docs/images/dashboard.png)

## Fitur

- Prospek, penawaran, dan order penjualan
- Work order otomatis saat order dikonfirmasi, persetujuan desain, dan QC
- Stok per lokasi, reservasi, pembelian, dan penerimaan barang
- Surat jalan, invoice, pembayaran, dan piutang
- Jurnal berpasangan yang terbentuk dari setiap transaksi
- Hak akses owner, admin, sales, dan produksi, serta log audit
- Dokumen PDF, ekspor Excel, dan backup terenkripsi

## Teknologi

PHP 8.4, Laravel 13, Blade, JavaScript, SQLite atau MySQL/MariaDB, PHPUnit, Playwright.

## Menjalankan

```sh
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed --seeder=DemoSeeder
php artisan serve
```

Akun demo: `admin@example.com`, `sales@example.com`, dan `production@example.com`, kata sandi `demo-portofolio`. Kata sandi owner dibuat acak dan hanya tampil di terminal saat seeding.

## Pengujian

```sh
php vendor/bin/phpunit
```
