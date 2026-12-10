# BuahPOS

Aplikasi web Laravel untuk kasir dan pengelolaan toko buah. Proyek tersedia di `C:\0ASP\CODING\LARAVEL\AplikasiPOS\POS` dengan Laravel 13, PHP 8.3, dan database SQLite. Tampilan putih-biru responsif, berbahasa Indonesia, dengan zona waktu Asia/Jakarta.

Untuk instalasi yang sudah terhubung ke Flutter, jalankan MySQL Laragon dan **JALANKAN-MOBILE-API.bat**. Buka `http://localhost:8001`. Langkah pemindahan dan pengaturan database ada di [panduan Laragon dan Flutter](docs/MOBILE-SETUP.md#pindah-dari-xampp-ke-laragon). Panduan port 8000 di bawah berlaku untuk profil SQLite.

## Mulai menggunakan

1. Klik dua kali **JALANKAN-POS.bat** di folder proyek. Biarkan jendelanya terbuka selama toko memakai aplikasi.
2. Buka **http://localhost:8000** di browser komputer toko.
3. Pada kunjungan pertama, buat nama toko, nama pemilik, email, dan kata sandi. Tidak ada akun atau kata sandi bawaan. Gunakan minimal 10 karakter dengan huruf dan angka.
4. Buka **Produk & stok** untuk membuat katalog. Harga jual dimasukkan per kg atau pcs.
5. Buka **Pembelian** untuk mencatat barang yang masuk beserta harga beli per kg/pcs. Stok produk baru mulai dari nol dan bertambah melalui pembelian.
6. Buka **Kasir** untuk berjualan. Pilih produk, isi berat/jumlah, diskon jika ada, dan pembayaran. Pembayaran tunai memerlukan uang diterima; aplikasi menghitung kembalian. QRIS dan transfer hanya mencatat metode pembayaran, tidak memproses atau memverifikasi pembayaran bank.

Untuk menghentikan aplikasi, tekan Ctrl+C pada jendela server, lalu tutup jendelanya. Data tetap tersimpan di komputer. Internet tidak diperlukan untuk penggunaan sehari-hari; unggahan Google Drive membutuhkan internet.

## Akses dari smartphone

- Komputer toko dan smartphone harus berada pada Wi-Fi/jaringan lokal yang sama.
- Jalankan **JALANKAN-POS.bat** pada komputer toko.
- Lihat alamat IPv4 komputer dari pengaturan Wi-Fi Windows atau perintah `ipconfig`.
- Pada smartphone buka `http://ALAMAT-IP-KOMPUTER:8000`, misalnya `http://192.168.1.10:8000` (contoh, ganti dengan alamat komputer Anda).
- Jika Windows meminta akses jaringan untuk PHP, izinkan pada jaringan pribadi yang Anda gunakan. Jika tidak bisa tersambung, periksa bahwa kedua perangkat berada di jaringan yang sama dan port 8000 diizinkan oleh firewall untuk jaringan pribadi.
- Komputer harus tetap menyala dan server tetap berjalan. Ini adalah server lokal untuk toko; belum dipasang pada hosting publik. Data yang diakses smartphone berasal dari database yang sama pada komputer, bukan database terpisah di setiap perangkat.

## Fitur

- Login dengan sesi, batas percobaan login, pembuatan akun pemilik pertama, dan penggantian kata sandi.
- Ringkasan penjualan, laba bersih harian, pembelian, nilai persediaan, grafik tujuh hari, daftar restock, dan transaksi terbaru.
- Produk berkategori, kode unik, satuan kg atau pcs, harga jual, stok minimum, pencarian, dan status aktif/nonaktif.
- Kasir dengan keranjang, pencarian produk, berat hingga tiga angka desimal, diskon transaksi, tunai/QRIS/transfer, kembalian, serta struk yang dapat dicetak melalui browser.
- Pembelian banyak barang dari pemasok dan penambahan stok otomatis.
- Riwayat mutasi persediaan dan pencatatan buah busuk/rusak/susut dengan alasan serta nilai kerugiannya.
- Biaya operasional menurut kategori, keterangan, dan tanggal.
- Laporan sesuai rentang tanggal: penjualan bersih, HPP, laba kotor, biaya, kerugian buah rusak, laba bersih, pembelian, arus kas operasional, penerimaan tunai/non-tunai, rekap harian, serta produk terlaris.
- Ekspor CSV untuk transaksi, biaya, dan buah rusak. File dapat dibuka di Excel. Baris buah rusak berisi nilai kerugian pada kolom HPP/kerugian, bukan pembayaran keluar.
- Identitas toko pada struk, backup lokal, unduhan backup, pemulihan lewat perintah, dan integrasi Google Drive melalui OAuth.

## Cara angka dihitung

Jumlah stok disimpan dalam bilangan bulat per 1/1000 unit (1 kg = 1000). Satuan pcs harus bulat. Uang disimpan dalam Rupiah bulat; perkalian berat dan harga dibulatkan ke Rupiah terdekat per baris transaksi.

Harga pokok menggunakan **rata-rata bergerak**: nilai persediaan bertambah sebesar nilai pembelian. Ketika barang terjual atau rusak, nilai persediaan dikeluarkan secara proporsional terhadap jumlah stok pada waktu pencatatan. Sisa nilai yang kecil akibat pembulatan ikut dikeluarkan saat stok terakhir habis. HPP transaksi yang sudah tersimpan tidak berubah ketika harga beli/harga jual berikutnya berubah.

- Penjualan bersih = subtotal penjualan − diskon.
- Laba kotor = penjualan bersih − HPP barang terjual.
- Laba bersih = laba kotor − biaya operasional − harga pokok buah rusak.
- Arus kas operasional = penjualan bersih − pembayaran pembelian − biaya operasional.
- Nilai persediaan di ringkasan adalah nilai stok **saat ini**, termasuk barang yang telah dinonaktifkan tetapi masih memiliki stok.

Pembelian bukan langsung pengurang laba karena menjadi persediaan dahulu. Buah rusak memengaruhi laba dan stok tetapi tidak dihitung sebagai pembayaran uang baru.

Tanggal transaksi menentukan periode laporan. Harga pokok memakai kondisi persediaan pada urutan input, termasuk jika tanggal transaksi dimundurkan. Masukkan transaksi berurutan sesuai kejadian agar riwayat paling mudah direkonsiliasi.

## Backup lokal dan pemulihan

1. Buka **Pengaturan & backup** → **Buat backup lokal**.
2. Klik **Unduh** pada salinan yang dibuat. Simpan juga di media atau tempat pribadi lain.

File disimpan di `storage/app/private/backups/` dalam format `.json.gz`. Isinya meliputi akun (hash kata sandi), katalog, transaksi dan rinciannya, mutasi, biaya, serta identitas toko. Token Google, Client Secret, sesi login, dan file `.env` tidak disertakan. Backup data ini tidak mengenkripsi isi file; simpan secara pribadi. File memiliki checksum untuk mendeteksi kerusakan, bukan untuk menjamin identitas pembuat file.

Untuk backup dari terminal, buka terminal di folder proyek:

```powershell
php artisan pos:backup
```

Untuk memulihkan backup, hentikan server toko dan penjadwal lebih dahulu, lalu jalankan:

```powershell
php artisan pos:restore "C:\lokasi\pos-20261029-210000-abcdef.json.gz"
```

Perintah meminta konfirmasi karena seluruh data toko akan diganti. Salinan pengaman dibuat otomatis sebelum proses pemulihan. Jika data/struktur file tidak valid, pemulihan dibatalkan. Batas file: 50 MB terkompresi dan 100 MB setelah dekompresi. Gunakan file backup yang Anda buat sendiri. Setelah selesai, jalankan server dan login dengan akun yang ada di backup. Jika berpindah komputer, sambungkan Google Drive kembali. Simpan `.env` secara terpisah jika ingin mempertahankan seluruh konfigurasi instalasi; jangan bagikan isinya.

Untuk backup lokal setiap hari pukul **21.00 WIB**, klik dua kali **JALANKAN-BACKUP.bat**. Komputer harus menyala dan jendela penjadwal tetap aktif. Jadwal tidak berjalan otomatis hanya karena aplikasi pernah dibuka; belum dibuatkan tugas Windows yang aktif saat startup. Tidak ada penghapusan otomatis file backup.

## Menghubungkan Google Drive

Integrasinya sudah tersedia, tetapi belum aktif sebelum Anda memasukkan kredensial proyek Google dan mengizinkan akun Google Anda. Tidak ada akun Google yang otomatis dihubungkan.

1. Dari komputer toko, buka aplikasi melalui `http://localhost:8000` agar alamat sambungan tetap konsisten.
2. Di [Google Cloud Console](https://console.cloud.google.com/), buat proyek dan aktifkan **Google Drive API**.
3. Konfigurasikan layar persetujuan OAuth. Jika proyek berstatus Testing, tambahkan akun Google Anda sebagai pengguna pengujian.
4. Buat OAuth Client ID untuk **Web application**. Tambahkan Authorized redirect URI berikut secara persis:

   `http://localhost:8000/backup/google/callback`

5. Masuk ke **Pengaturan & backup** → **Konfigurasi sambungan Google**. Masukkan Client ID, Client Secret, dan kata sandi akun toko. Simpan.
6. Klik **Hubungkan Google Drive** dan selesaikan izin di Google menggunakan browser biasa. Jika Google menolak browser tertanam, buka aplikasi di Chrome atau Edge.
7. Setelah status Terhubung, klik **Backup ke Drive**. Aplikasi membuat backup lokal terlebih dahulu, lalu mengunggahnya ke Drive. Jika unggahan gagal, salinan lokal tetap tersedia.

Scope yang digunakan adalah `drive.file`, sehingga akses dibatasi pada file yang dibuat/dibuka melalui aplikasi ini. File backup dibuat di Drive akun yang terhubung. Secret dan refresh token disimpan terenkripsi pada instalasi lokal.

Untuk unggahan melalui terminal setelah terhubung:

```powershell
php artisan pos:backup --cloud
```

Tombol cloud dan perintah `--cloud` mengunggah saat dijalankan. Jadwal bawaan pukul 21.00 membuat backup **lokal**. Jika ingin setiap backup harian ikut ke Drive, ubah jadwal di `routes/console.php` menjadi `Schedule::command('pos:backup --cloud')->dailyAt('21:00')->withoutOverlapping();`, lalu jalankan penjadwal. Akses Google dengan proyek berstatus Testing dapat kedaluwarsa setelah tujuh hari dan perlu dihubungkan ulang; periksa [ketentuan masa berlaku token Google](https://developers.google.com/identity/protocols/oauth2#expiration).

Referensi integrasi: [OAuth aplikasi web Google](https://developers.google.com/identity/protocols/oauth2/web-server), [unggahan Google Drive](https://developers.google.com/workspace/drive/api/guides/manage-uploads), dan [Laravel Scheduler](https://laravel.com/docs/13.x/scheduling).

## Batas versi ini

Aplikasi ditujukan untuk operasional satu toko dengan satu akun pemilik. Semua transaksi dicatat lunas. Belum ada multi-cabang, peran kasir terpisah, utang/piutang, pajak otomatis, setoran/penarikan pemilik, neraca, retur, pembatalan transaksi, atau integrasi timbangan/printer khusus. Cetak menggunakan dialog browser; sesuaikan ukuran kertas dengan printer Anda. Satuan produk tidak dapat diubah setelah dibuat, agar jumlah stok dan histori tidak berubah makna. Transaksi dan biaya tersimpan sebagai catatan tetap; periksa sebelum menyimpan.

## Pengembangan dan pengujian

Tidak ada kebutuhan menjalankan Vite/npm untuk UI ini: CSS, JavaScript, dan ikon SVG disediakan lokal sehingga halaman tidak tergantung CDN.

```powershell
composer install
php artisan migrate
php artisan test --compact
```

Pengujian menggunakan database SQLite terpisah di memori. Database operasional adalah `database/database.sqlite`. Jangan menghapusnya atau menjalankan `migrate:fresh` pada instalasi toko yang sudah berisi data. Pengujian integrasi Drive menggunakan respons Google tiruan; verifikasi akun Google sebenarnya dilakukan setelah Anda menghubungkannya.


## Integrasi Flutter offline-first

Panduan aktivasi MySQL dan aplikasi mobile: [MOBILE-SETUP.md](docs/MOBILE-SETUP.md). Audit, kontrak API, hasil tes dan daftar perubahan tersedia pada folder docs. Database SQLite lama tidak otomatis diganti.
