# SPK Prioritas Produksi

Sistem pendukung keputusan untuk menentukan prioritas penyelesaian produksi dengan metode SAW (Simple Additive Weighting). Studi kasus PT Weba International.

Spesifikasi lengkap ada di [PRD-SPK-Prioritas-Produksi-SAW.md](PRD-SPK-Prioritas-Produksi-SAW.md). Daftar pekerjaan dan kemajuannya ada di [TODO-Pembangunan-SPK.md](TODO-Pembangunan-SPK.md).

## Untuk kolaborator (developer dan AI)

Mulai dari [AGENTS.md](AGENTS.md). Berkas itu merangkum proyek, status, dan aturan kerja, dan menunjuk ke `docs/memori/` (peta kode, keputusan desain, jebakan teknis) sehingga tidak perlu memindai seluruh repo. Cara membangun ulang docx panduan dan PRD ada di [docs/alat-dokumen/README.md](docs/alat-dokumen/README.md).

## Teknologi

- PHP 8.3, Laravel 13, Filament 5, Livewire 4
- MariaDB 10.4 atau MySQL 8
- Pest 4 untuk pengujian, Pint untuk format kode

## Pemasangan di komputer lokal

### Yang perlu disiapkan

- PHP 8.3 atau lebih baru. Periksa dengan `php -v`. Di XAMPP, PHP bawaannya bisa lebih lama, jadi pakai PHP 8.3 terpisah dan panggil dengan jalur lengkapnya.
- Ekstensi PHP aktif di `php.ini`: bcmath, ctype, curl, dom, fileinfo, gd, intl, mbstring, openssl, pdo_mysql, tokenizer, xml, zip, exif. Periksa dengan `php -m`.
- Composer 2.
- MariaDB 10.4 atau MySQL 8 (XAMPP sudah menyertakannya).
- Git.
- Node.js tidak diperlukan untuk menjalankan aplikasi.

### Langkah

1. Ambil kode, lalu masuk ke foldernya.

   ```
   git clone https://github.com/Enjoy90/dss-weba.git
   cd dss-weba
   ```

2. Pasang pustaka PHP.

   ```
   composer install
   ```

3. Buat berkas pengaturan dan kunci aplikasi.

   ```
   cp .env.example .env
   php artisan key:generate
   ```

4. Buat basis data kosong dengan nama `dss` (utf8mb4), lewat phpMyAdmin atau perintah berikut. Untuk menjalankan tes, buat satu lagi bernama `dss_test`.

   ```
   mysql -u root -e "CREATE DATABASE dss CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   mysql -u root -e "CREATE DATABASE dss_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   ```

   Lalu buka `.env` dan sesuaikan `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD` dengan basis data Anda. Bawaannya `dss`, `root`, dan kata sandi kosong (cocok untuk XAMPP).

5. Buat tabel dan isi data demo.

   ```
   php artisan migrate:fresh --seed
   ```

   Perintah ini membuat semua tabel dan mengisi data demo lengkap: 4 akun, 5 pelanggan, 4 produk, 25 order, 7 kriteria, dan 57 penilaian. Perintah ini menghapus semua tabel lebih dulu, jadi jangan dijalankan pada basis data yang berisi data asli.

6. (Opsional) Isi riwayat evaluasi lima hari supaya dasbor dan laporan terisi seperti di panduan Bab 10. Jalankan hanya sekali, tepat setelah langkah 5.

   ```
   php artisan db:seed --class=DemoEvaluationSeeder
   ```

7. (Opsional) Supaya logo perusahaan yang diunggah di halaman Pengaturan tampil.

   ```
   php artisan storage:link
   ```

8. Jalankan aplikasi.

   ```
   php artisan serve --port=8001
   ```

   Buka `http://localhost:8001/admin`.

### Akun demo

Kata sandi semua akun `password`. Ganti sebelum aplikasi dipasang di server.

| Peran | Email |
|---|---|
| Admin | admin@spk.test |
| Manajer Produksi | manajer@spk.test |
| Supervisor Produksi | supervisor@spk.test |
| Pimpinan | pimpinan@spk.test |

### Pengujian dan format kode

```
php artisan test --compact
vendor/bin/pint --dirty
```

### Bila ada masalah

| Gejala | Penyebab dan jalan keluar |
|---|---|
| `could not find driver` | Ekstensi `pdo_mysql` belum aktif di `php.ini`. Aktifkan, lalu mulai ulang terminal. |
| `Class "Barryvdh\DomPDF..." not found` atau pustaka lain hilang | `composer install` belum dijalankan atau terhenti. Jalankan lagi. |
| `Access denied for user` atau `Unknown database` | Isi `DB_*` di `.env` tidak cocok, atau basis data `dss` belum dibuat. |
| `No application encryption key` | Langkah `php artisan key:generate` belum dijalankan. |
| Halaman masuk tidak bisa dibuka setelah ganti port | Samakan `APP_URL` di `.env` dengan alamat yang dipakai, lalu `php artisan config:clear`. |
| Tes gagal karena basis data | Basis data `dss_test` belum dibuat atau tidak kosong. |
| Masuk ditolak "Terlalu banyak permintaan" | Batas 5 percobaan masuk per menit. Tunggu sekitar satu menit. |

## Kebutuhan hosting

Hasil pemeriksaan untuk shared hosting cPanel (tanpa terminal).

- PHP 8.3 atau lebih baru.
- Ekstensi PHP: bcmath, ctype, curl, dom, fileinfo, gd, intl, json, mbstring, openssl, pdo_mysql, tokenizer, xml, zip, exif.
- Basis data MariaDB 10.4 atau MySQL 8. Jangan memakai fungsi yang tidak ada di MariaDB 10.4, misalnya `JSON_ARRAYAGG`.
- Document root diarahkan ke folder `public`. Bila tidak bisa, pakai `.htaccess` di akar yang meneruskan ke `public`.
- Berkas `.env` disimpan di luar folder publik, dengan izin 600.
- Migrasi dijalankan lewat Cron Job atau skrip terkunci karena tidak ada terminal.
- Penjadwal evaluasi memakai Cron Job cPanel yang memanggil `php artisan schedule:run` tiap menit.
- Fungsi yang sering dimatikan di hosting seperti `exec` dan `symlink` tidak dipakai. Tautan storage dibuat dengan menyalin folder, bukan `storage:link`.
