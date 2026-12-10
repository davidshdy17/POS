# Harga fleksibel, grade, dan pembelian borongan

## Menggunakan fitur

1. **Produk & stok → Edit → Grade dan harga jual.** Tambahkan grade, misalnya Besar (Rp18.000/kg), Sedang (Rp15.000/kg), dan Kecil (Rp12.000/kg). Gunakan harga jual produk untuk penjualan tanpa grade. Jika diisi, batas harga meminta alasan minimal 5 karakter ketika pemilik memakai harga custom di bawah batas tersebut.
2. **Pembelian.** Pilih Mangga, isi 85 kg, pilih pembelian borongan, dan isi total biaya Rp850.000. HPP lot yang ditampilkan adalah Rp10.000/kg. Masukkan ongkir yang menjadi biaya perolehan ke total borongan dan jangan catat lagi sebagai biaya operasional. Harga beli satuan tetap tersedia untuk pembelian biasa.
3. **Kasir.** Pilih grade dan berat, lalu tambahkan ke keranjang. Boleh menjual 2 kg grade Besar dan 1,5 kg grade Kecil dalam satu transaksi. Aktifkan harga custom bila perlu. Nilai jual contoh ini Rp54.000, HPP Rp35.000, laba kotor Rp19.000, dan sisa stok 81,5 kg jika stok awal nol.
4. **Mutasi & buah rusak.** Gunakan **Stock opname** untuk memasukkan jumlah fisik dan alasan. Di bagian **Catat stok keluar**, pilih **Penyusutan** atau **Buah rusak** untuk mencatat kehilangan yang sebabnya diketahui. Jika saldo berubah sejak halaman dibuka, muat ulang sebelum menyimpan opname. Untuk toko yang memakai Flutter, sinkronkan antrean penjualan HP sebelum menghitung stok.
5. **Laporan.** Lihat penjualan menurut nama grade yang tersimpan di transaksi, serta kerugian buah rusak, penyusutan, dan selisih nilai opname. Rincian grade menampilkan nilai sebelum diskon transaksi. Selisih stok tidak mengubah arus kas. CSV tetap menggunakan kolom lama dan menambahkan baris penyusutan/opname.

## Cara kerja

- Stok tetap satu saldo per produk; tidak ada saldo grade. Nama grade dan harga aktual dibekukan pada baris transaksi. Grade lama bisa dinonaktifkan tanpa mengubah struk.
- HPP menggunakan rata-rata bergerak yang sudah ada, `nilai persediaan / jumlah stok`. Pembelian menambah nilai dengan biaya yang benar-benar dicatat; harga rata-rata lot yang ditampilkan boleh dibulatkan. Beberapa grade dalam satu transaksi memakai dasar HPP produk yang sama, dan total HPP tetap sama dengan penjualan berat gabungannya.
- Stock opname menggunakan rata-rata saat pencatatan untuk perubahan nilai; penambahan ketika stok sebelumnya nol tidak memiliki dasar HPP sehingga nilainya nol. Jika ada nota perolehan, catat sebagai pembelian. Pembatalan pembelian tetap tersedia selama belum ada mutasi berikutnya yang memakai HPP terkait.
- API v1 lama tetap bisa mengirim harga default dan mengulang transaksi yang sudah diterima. Katalog menambahkan grade dan batas harga. Klien baru dapat mengirim grade dan harga custom sesuai [kontrak API](MOBILE-API.md); harga custom mobile hanya untuk token pemilik, dan server memvalidasi harga dan stok saat sinkron. Aplikasi Flutter yang terpasang belum menampilkan menu grade/custom. Stok tetap mengikuti perubahan web saat sinkron.
- Backup Laravel mencakup katalog grade serta histori harga dan pembelian. Backup lama tetap dapat dibaca; memulihkan backup akan mengembalikan data ke isi backup itu.

## Migration dan file

Migration `2026_11_07_121714_add_product_grades_and_flexible_pricing.php` menambah tabel `product_grades`, batas harga opsional di `products`, serta kolom opsional grade/harga custom/biaya borongan pada `transaction_items`. Data transaksi lama tidak dihitung ulang. Pada 7 November 2026, data `db_poskasir` dari XAMPP dipulihkan ke MySQL Laragon. Migration fitur ini sudah dijalankan pada database Laragon setelah backup dan pemeriksaan kesesuaian data. Untuk instalasi lain, gunakan langkah berikut sebelum mengaktifkan fitur:

```powershell
php artisan migrate:status --env=mobile --no-interaction
php artisan pos:backup --env=mobile --no-interaction
php artisan migrate --env=mobile --path=database/migrations/2026_11_07_121714_add_product_grades_and_flexible_pricing.php --no-interaction
```

Untuk profil SQLite port 8000, hilangkan `--env=mobile`. Pastikan semua migration yang lebih lama sudah berjalan. Hindari `migrate:fresh` karena perintah itu menghapus tabel.

- `InventoryService` menjaga harga, perubahan stok, HPP, dan biaya akuisisi dalam satu transaksi database. `ReportService` menghitung dampaknya pada laba dan arus kas. `BackupService` menyimpan dan memulihkan data baru.
- `PosController`, `routes/web.php`, layar produk/kasir/pembelian/stok/struk/laporan, CSS, dan JavaScript menangani alur web. `MobileSaleRequest`, `MobileSyncService`, `ProductResource`, dan `SyncController` menangani kontrak mobile.
- `FlexiblePricingTest`, `PricingBackupTest`, dan perluasan `MobileApiTest` menguji alur baru. Suite lama tetap mencakup pembatalan pembelian, backup, dan transaksi standar.

## Hasil verifikasi

- PHPUnit: **62 tes, 445 asersi lulus** pada SQLite dalam memori dan pada MariaDB 10.4.32 terpisah. Pengujian tidak memakai database toko.
- Pint dan pemeriksaan sintaks JavaScript lulus. Simulasi JavaScript menjalankan input keranjang, pratinjau HPP dan stock opname. Tes Laravel memeriksa halaman dan alur HTTP; versi Android yang terpasang tidak dibangun ulang atau diuji pada perangkat.
