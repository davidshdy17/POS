# Menjalankan Laravel Web + Flutter Android

## Status instalasi

Kode web lama dipertahankan. Database usaha SQLite dan `.env` aktif tidak diganti. Integrasi baru memakai profil terpisah `.env.mobile` dengan koneksi MySQL. Jangan menggunakan SQLite lama dan MySQL baru sebagai dua pusat transaksi sekaligus.

Audit dan alasan perubahan ada di [MOBILE-AUDIT.md](MOBILE-AUDIT.md). Kontrak API ada di [MOBILE-API.md](MOBILE-API.md). Hasil pengujian dan batas yang belum diuji ada di [MOBILE-TESTS.md](MOBILE-TESTS.md).

## Prasyarat

- PHP 8.3+, Composer, ekstensi BCMath, PDO SQLite dan PDO MySQL.
- MySQL Laragon dengan driver `mysql` pada `.env.mobile`. Di komputer ini, PHP Laragon 8.3.30 dan MySQL 9.1.0 telah diuji. Jika memakai MariaDB, gunakan driver `mariadb`.
- Flutter/Dart dan Android SDK. Versi saat implementasi: Flutter 3.47.9 dan Dart 3.13.7.
- Android fisik atau emulator. Untuk jaringan berbeda gunakan HTTPS, misalnya ngrok yang diarahkan ke port API.

## Menyiapkan pusat MySQL tanpa mengganti SQLite lama

Lakukan sebelum mulai mengoperasikan HP sebagai kasir. Hentikan penjualan selama menyalin data agar angka tidak berubah di tengah proses. Tahap ini belum dijalankan pada database usaha oleh implementasi.

1. Di proyek Laravel, buat backup data SQLite saat ini:

   ```powershell
   cd C:\0ASP\CODING\LARAVEL\AplikasiPOS\POS
   php artisan pos:backup
   ```

   Simpan lokasi file yang ditampilkan dan salinan file `.env` di tempat pribadi.

2. Jalankan MySQL dari Laragon. Buat database **baru yang kosong**, misalnya `pos_central`, di Database Manager Laragon. Langkah ini untuk instalasi baru atau perpindahan dari SQLite. Untuk perpindahan dari XAMPP, gunakan bagian **Pindah dari XAMPP ke Laragon** di bawah.

3. Buat profil baru (tidak mengubah `.env` lama):

   ```powershell
   powershell -ExecutionPolicy Bypass -File .\PREPARE-MOBILE.ps1 -Database pos_central -Port 3306 -Username root
   ```

   Periksa `.env.mobile`: DB_DATABASE harus benar-benar menunjuk database baru; sesuaikan DB_USERNAME dan DB_PASSWORD. APP_KEY disalin dari instalasi yang ada. Jangan membagikan file ini. Profil tidak ditimpa jika sudah ada. POS_STORE_ID tidak boleh diganti setelah HP terhubung.

4. Pasang dependensi dan buat tabel **pada database baru**:

   ```powershell
   composer install
   php artisan config:clear
   php artisan config:show database.default --env=mobile
   php artisan db:show --env=mobile
   php artisan migrate --env=mobile
   ```

   Migration lama tetap ada, migration baru menambah Sanctum, peran mobile, perangkat utama dan receipt. Tidak ada `migrate:fresh` pada panduan ini.

   Sebelum migration, pastikan tampilan koneksi menyebut **mysql** dan database baru yang Anda pilih. Membersihkan cache konfigurasi diperlukan ketika berpindah profil agar konfigurasi SQLite lama yang pernah di-cache tidak terpakai.

5. Untuk membawa data lama, pulihkan backup SQLite ke database MySQL baru yang masih kosong:

   ```powershell
   php artisan pos:restore "C:\lokasi\backup-lama.json.gz" --env=mobile
   ```

   Konfirmasi hanya setelah memastikan tujuan adalah database baru. Perintah restore memang mengganti data pada **tujuan**. Backup versi lama mendapat peran owner secara otomatis; backup versi baru membawa receipt idempotency. Backup lama tanpa receipt ditolak jika tujuan sudah memiliki transaksi mobile. Rekonsiliasi jumlah pengguna, produk, transaksi, stok dan total laporan dengan sumber sebelum berjualan.

   Jika ingin mulai dengan data kosong, lewati restore dan buat akun pemilik pada halaman awal Laravel profil mobile.

   Sambungkan ulang Google Drive web jika sebelumnya dipakai: backup terstruktur tidak membawa Client Secret/token Google. Alamat callback OAuth mengikuti port/domain profil baru.

6. Jalankan **JALANKAN-MOBILE-API.bat**. Web administrasi dan API menggunakan profil MySQL yang sama di port 8001. Buka `http://localhost:8001` pada laptop. `JALANKAN-POS.bat` lama masih menunjuk profil SQLite/port 8000; jangan menggunakannya untuk mencatat transaksi setelah pusat MySQL diaktifkan.

7. Untuk mengakses dari HP pada Wi-Fi sama, gunakan `http://IP-LAPTOP:8001`. Pada emulator Android di laptop yang sama gunakan `http://10.0.2.2:8001`. Untuk ngrok jalankan `ngrok http 8001` dan gunakan alamat HTTPS-nya. Konfigurasi trusted proxy lokal yang sudah ada dipertahankan.

## Pindah dari XAMPP ke Laragon

Perpindahan di komputer ini selesai pada 7 November 2026. MySQL Laragon memuat 57 transaksi, 16 produk dan 8 struk sinkronisasi dari hasil pemulihan salinan XAMPP. Saldo stok cocok dengan mutasinya dan migration grade sudah aktif. Versi PHP 8.3.30 dan MySQL 9.1.0 lulus 62 tes dengan 445 asersi.

Kode POS tetap berada di `C:\0ASP\CODING\LARAVEL\AplikasiPOS\POS`. Jalankan MySQL Laragon di port **3306**. Web dan API tetap memakai **8001** melalui **JALANKAN-MOBILE-API.bat**. Jika ingin memakai terminal bawaan Laragon untuk perintah `php`, pilih **Menu → PHP → Version → PHP 8.3.30**. Peluncur POS memilih PHP Laragon secara langsung.

- Profil `.env.mobile` memakai `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, dan `DB_DATABASE=db_poskasir`. Gunakan akun MySQL lokal yang sesuai. Pertahankan `APP_KEY` dan `POS_STORE_ID` agar pengaturan terenkripsi dan identitas server untuk Flutter tetap sama.
- Pindahkan data melalui ekspor dan impor SQL ke database kosong pada Laragon. Salinan SQL lengkap membawa ID akun, ID perangkat, struk sinkronisasi, dan token. Salin secara logis dari sumber yang masih dapat dibaca. Direktori data MariaDB XAMPP dan MySQL Laragon memakai format berbeda.
- Setelah impor berhasil, periksa riwayat dan stok. Dari folder proyek, pakai `POS-PHP.cmd` untuk menjalankan perintah Artisan dengan PHP Laragon. Jalankan migration biasa jika ada migration tertunda dan cadangkan database terlebih dahulu.

  ```powershell
  .\POS-PHP.cmd artisan migrate:status --env=mobile --no-interaction
  .\POS-PHP.cmd artisan pos:backup --env=mobile --no-interaction
  .\POS-PHP.cmd artisan migrate --env=mobile --no-interaction
  ```

  Untuk penjadwal backup harian profil Laragon, jalankan `.\POS-PHP.cmd artisan schedule:work --env=mobile` dan biarkan jendelanya aktif. `JALANKAN-BACKUP.bat` lama memakai profil SQLite.

- Buka `http://localhost:8001`. Di Flutter, gunakan URL yang sama seperti sebelumnya selama alamat IP atau alamat ngrok tetap. Jika alamat berubah, ubah URL di **Pengaturan** lalu pilih **Login & unduh katalog** dengan akun yang sama. Cadangkan antrean penjualan di HP sebelum sinkronisasi pertama setelah pindah.

## Menjalankan Flutter

```powershell
cd C:\0ASP\CODING\FLUTTER\POS\aplikasi_kasir_pos
flutter pub get
dart run build_runner build
flutter devices
flutter run -d ID_ANDROID_ANDA
```

Hubungkan HP Android atau jalankan emulator dahulu, lalu ganti ID_ANDROID_ANDA dengan ID Android dari `flutter devices`.

Pada laptop ini, instalasi NDK sempat gagal karena C: tidak cukup ruang. SDK/cache tambahan disalin ke **D:\BuahPOS-Android-Tools** tanpa menghapus SDK asli. Folder `build` proyek memakai junction ke hasil build di D:. Gunakan helper yang disediakan agar pengaturan ini dipakai kembali:

```powershell
powershell -ExecutionPolicy Bypass -File .\BUILD-ANDROID.ps1
# Jalankan pada perangkat Android tertentu:
powershell -ExecutionPolicy Bypass -File .\BUILD-ANDROID.ps1 -Run -Device ID_ANDROID_ANDA
```

Helper membangun APK debug ARM64 secara default. Opsi `-Universal` membangun seluruh ABI. Folder source proyek tetap di C: sesuai permintaan; SDK/cache di D: adalah alat pengembangan, bukan penyimpanan transaksi HP.

Helper menetapkan pengaturan SDK Flutter ke `D:\BuahPOS-Android-Tools\android-sdk`, karena pengaturan Flutter tersebut didahulukan atas ANDROID_HOME dan harus konsisten saat build dicoba ulang. Pengaturan ini juga dipakai proyek Flutter lain sampai Anda menggantinya melalui `flutter config --android-sdk=LOKASI_SDK`. SDK asli di C: tetap tersedia; Android Studio tidak dikonfigurasi ulang.

Lokasi hasil: `build/app/outputs/flutter-apk/app-debug.apk`. Membangun APK tidak memerlukan HP terhubung. Ini build pengembangan, belum rilis Play Store dan belum diberi signing produksi.

Untuk uji APK tanpa USB: salin `app-debug.apk` ke HP Android ARM64, buka berkas tersebut dari pengelola file, lalu pilih Instal. Jika Android meminta izin pemasangan dari pengelola file, izinkan untuk memasang berkas uji ini. Buka **BuahPOS** setelah instalasi. Untuk HP dengan arsitektur lain, gunakan build `-Universal`.

Di HP:

1. Buka **Pengaturan**; masukkan URL server **tanpa** `/api/v1`, email dan kata sandi Laravel.
2. Tekan **Login & unduh katalog**. Laptop/MySQL harus aktif untuk login dan unduhan pertama. Perangkat pertama menjadi satu kasir utama.
3. Buka **Kasir**, tambahkan produk, isi berat kg atau jumlah pcs dan pembayaran. Uang berupa Rupiah bulat; 1 kg disimpan sebagai 1000; pcs tidak boleh pecahan.
4. **Simpan penjualan** mencatat ke SQLite dulu dan langsung memperhitungkan stok lokal. Laptop boleh mati selama kegiatan offline setelah katalog pertama diunduh.
5. Saat laptop kembali aktif, tekan **Sinkronkan**. Aplikasi juga mencoba setiap 60 detik ketika aktif dan saat kembali ke depan. Ini bukan layanan background Android permanen; jangan menganggap sinkronisasi berjalan setelah aplikasi ditutup paksa.
6. Lihat **Riwayat** untuk status menunggu, tersinkron, atau perlu diperiksa. Timeout tidak menghapus transaksi. Harga berubah, stok kurang dan produk nonaktif tidak otomatis dianggap berhasil.

## Pemeriksaan konflik

Payload transaksi yang sudah dijual tidak diedit otomatis mengikuti harga terbaru. Pemilik harus memeriksa keadaan sebenarnya di web. Misalnya catat pembelian yang belum masuk jika stok pusat kurang, atau koreksi harga katalog jika perubahan tersebut keliru, lalu pilih **Coba ulang UUID yang sama** pada rincian transaksi. Tidak ada tombol yang memaksa stok negatif, mengganti total server, atau menghapus transaksi bermasalah. Jika harga lama memang sah tetapi berbeda dari kebijakan harga pusat, penyelesaian harga historis merupakan pekerjaan lanjutan; jangan mencatat ulang transaksi menggunakan UUID baru karena dapat menimbulkan pencatatan ganda.

Hindari kasir web/pengurangan stok lain berjalan paralel saat HP offline. Sistem mendeteksi konflik, tetapi tidak menjanjikan stok realtime lintas perangkat. Pergantian perangkat utama memerlukan prosedur pemilik dan pemindahan backup; fitur administrasi pergantian perangkat belum disediakan di UI. Jangan memakai satu backup pada dua HP aktif bersamaan.

## Laporan dan backup HP

- **Laporan** memakai rentang tanggal, tombol Hari ini dan Bulan ini. PDF berisi penjualan mobile dan status konfirmasi. Excel mencakup transaksi, rincian, stok saat ekspor dan biaya yang diunduh dari server terakhir kali. Laporan seluruh toko tetap ada di Laravel.
- Tekan **Backup & bagikan ke Drive** pada Pengaturan. File `.posbackup` adalah JSON terstruktur lengkap dengan checksum, katalog, transaksi, item, status pending/synced, identitas toko/perangkat dan biaya. Ini berbeda dari PDF/Excel.
- Pilih Google Drive pada menu Bagikan Android jika aplikasi/tujuan Drive tersedia. Tidak ada janji unggahan otomatis dan aplikasi tidak menganggap pilihan share berarti file pasti berhasil diunggah.
- File backup tidak menyertakan password atau bearer token; isinya tidak dienkripsi. Simpan pribadi.
- Restore memvalidasi file dan menggabungkan transaksi berdasarkan UUID. Data lokal yang lebih baru tidak dihapus, transaksi synced tidak diturunkan menjadi pending, dan UUID yang sama dengan isi berbeda ditolak. Setelah restore, login lagi bila perlu dan sinkronkan untuk menarik receipt yang belum terdapat pada backup. Batas file 25 MB.
- Jika server pusat sendiri dipulihkan dari backup lama, lakukan rekonsiliasi transaksi HP sebelum melanjutkan operasional. Restore server yang mundur waktunya tidak dapat dianggap sama dengan pemulihan HP biasa.

## Keamanan dan cakupan MVP

Token Sanctum berumur 90 hari dan disimpan melalui Android secure storage. Kadaluarsa token tidak menghapus SQLite; login kembali untuk sinkronisasi. Perubahan password web mencabut token API. Server tidak dapat menyampaikan pencabutan akun ke HP yang sedang sepenuhnya offline; lindungi HP dengan kunci layar.

Role owner dapat mengakses laporan dan inventory API. Role cashier hanya katalog, penjualan dan sinkronisasi miliknya. Tidak ada form mobile yang dapat menetapkan role sendiri. Akun kasir terpisah/manajemen pengguna dan rotasi perangkat di UI adalah lanjutan; MVP berfungsi dengan akun pemilik toko yang sudah ada.

HTTP cleartext diizinkan Android untuk server pengembangan LAN; validasi URL aplikasi menolak HTTP publik. Gunakan HTTPS untuk akses internet. Tidak ada deploy produksi yang dilakukan.
