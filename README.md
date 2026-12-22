# Mam Express Laundry

Aplikasi pengelolaan laundry (Laravel 13) untuk empat peran: Owner/Admin, Kasir, Petugas Processing, dan Supplier. Panduan ini untuk menjalankan di komputer lokal dengan SQLite.

## Kebutuhan

- PHP 8.4 atau lebih baru, dengan ekstensi `pdo_sqlite`, `mbstring`, dan `dom`
- Composer
- Koneksi internet (ikon, font, dan grafik dimuat dari CDN)

Node.js tidak diperlukan untuk menjalankan halaman aplikasi.

## Cara menjalankan

> **Penting:** pakai `.env` baru dari `.env.example`. Jika `.env` lama masih menunjuk ke basis data Supabase, perintah `migrate:fresh` akan **menghapus seluruh data di sana**. Ganti nama `.env` lama terlebih dahulu.

```bash
git clone https://github.com/PratamaAngga/mam-express-laundry-app.git
cd mam-express-laundry-app
composer install
cp .env.example .env
php artisan key:generate
php -r "touch('database/database.sqlite');"
php artisan migrate:fresh --seed
php artisan serve
```

Di Command Prompt Windows, ganti `cp` dengan `copy`.

Buka http://localhost:8000/login.

## Akun uji

Kata sandi semua akun: `password123` (hanya untuk data uji lokal).

| Peran | Email |
|---|---|
| Owner/Admin | owner@mamexpress.test |
| Kasir | kartiko@gmail.com |
| Kasir | rizky@mamexpress.test |
| Kasir (nonaktif, untuk uji penolakan login) | lia@mamexpress.test |
| Supplier (PT Aroma Bersih) | aroma@mamexpress.test |
| Supplier (CV Kemasan Jaya) | kemasan@mamexpress.test |

### Petugas Processing

Data awal belum menyediakan akun petugas, jadi buat sekali:

1. Buka `/register`, pilih **Processing Staff**, lalu isi data (contoh email `processing@mamexpress.test`, kata sandi `password123`).
2. Login sebagai Owner, buka halaman **Employee**, klik **Activate** pada akun tersebut.
3. Logout, lalu login dengan akun petugas.

## Notifikasi WhatsApp

Bawaannya `WHATSAPP_DRIVER=log`: pesan hanya dicatat dan **tidak dikirim**. Untuk memproses antrean pesan, jalankan di terminal kedua:

```bash
php artisan queue:work
```

Pengiriman sungguhan memakai `WHATSAPP_DRIVER=fonnte` dan `FONNTE_TOKEN` di `.env`. Jangan commit berkas `.env`.

## Pengujian otomatis

```bash
php artisan test
```