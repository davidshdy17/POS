# Hasil pengujian — 1 November 2026

## Lingkungan dan isolasi

Laravel 13.39.0, PHP 8.3.16, PHPUnit 12.5.42, Sanctum 4.3.3. Flutter 3.47.9, Dart 3.13.7, Drift 2.35.3, Riverpod 3.4.3, Dio 5.11.1.

Pengujian standar memaksa SQLite memori. Pengujian MySQL memakai instance MariaDB 10.4.32 XAMPP yang baru dibuat, terikat ke `127.0.0.1:33307`, dengan direktori data baru di Temp dan database berawalan `pos_mobile_test_`. Server HTTP dummy berada di `127.0.0.1:18081`. Tidak ada migration, seed, truncate atau restore pada database usaha.

Audit akhir database aktif: masih SQLite, 15 tabel, 4 migration lama, 1 pengguna, 1 produk, 2 transaksi, 2 item dan 2 mutasi. Migration integrasi hanya dijalankan dalam database pengujian. `.env` aktif tidak diganti.

## Hasil yang sudah dijalankan

| Pemeriksaan | Hasil |
|---|---|
| Baseline Laravel sebelum perubahan | 26 tes, 122 assertion, lulus |
| Suite akhir Laravel / SQLite | 47 tes, 274 assertion, lulus |
| Integrasi awal Laravel / MariaDB driver mysql | 37 tes, 189 assertion, lulus |
| Suite akhir Laravel / MariaDB driver mariadb | 47 tes, 274 assertion, lulus |
| Flutter analyze | No issues found |
| Flutter unit + widget | 16 tes lulus; tes live sengaja dilewati pada perintah standar tanpa URL |
| Live integrasi fase online | Lulus terhadap API Laravel dan MariaDB nyata |
| Live integrasi fase server mati | Lulus setelah proses API benar-benar dihentikan |
| Live integrasi fase reconnect | Lulus setelah proses API yang sama dinyalakan kembali |
| Render layout HP 390×844 | Lulus, tidak ada RenderFlex overflow setelah perbaikan tinggi kartu |
| PDF / Excel | File PDF terbuat dengan font lokal; workbook Excel dibuka kembali dan sheet/isi diperiksa |
| PDF bulanan 1.000 transaksi | Lulus; menghasilkan lebih dari 20 halaman, tanpa terkena batas halaman bawaan |
| Backup / restore Flutter | Pending/synced dipertahankan; restore berulang tidak menggandakan UUID; checksum/identitas salah ditolak |
| APK Android debug / ARM64 | Build exit 0; isi SQLite/font dan tanda tangan APK v2 terverifikasi |
| Backup / restore Laravel | Receipt mobile dipertahankan; replay setelah restore tidak membuat transaksi kedua; backup v1 kompatibel pada tujuan kosong dan ditolak bila akan menghilangkan receipt yang sudah ada |

Pengujian restore membuka beberapa database SQLite dengan executor yang berbeda secara sengaja. Drift menampilkan peringatan debug tentang beberapa instance; executor/file tidak dibagi antara instance dan seluruh pengujian integritas lulus.

## Bukti alur nyata

1. Katalog dummy awal: Apel Fuji, 100000 per 1/1000 unit (=100 kg), harga jual Rp30.000/kg, nilai persediaan Rp2.000.000.
2. Flutter menyimpan 1,25 kg ke SQLite dengan diskon Rp2.500; total Rp35.000 dan HPP pusat Rp25.000.
3. API menyimpan transaksi ke MariaDB; adapter uji sengaja membuang respons setelah server menerima. Flutter masih pending. Replay UUID yang sama menghasilkan duplicate=true, lalu pull mengonfirmasi tanpa mengurangi stok dua kali.
4. Dua transaksi lain (0,5 kg dan 0,75 kg) dikirim berurutan. Tiga transaksi confirmed; stok 97500 (=97,5 kg).
5. Proses Laravel dummy benar-benar dihentikan. Flutter membuka kembali file SQLite yang sama, menjual 0,333 kg, dan mempertahankan status pending ketika koneksi gagal.
6. Proses Laravel dinyalakan kembali dengan database dan identitas toko yang sama. Transaksi keempat dikonfirmasi.
7. Pemeriksaan SQL independen: COUNT transactions=4, COUNT mobile_receipts=4, SUM total=82490, SUM cost=56660, stock_qty=97167, stock_value=1943340.

Artinya: omzet Rp82.490; HPP Rp56.660; stok akhir 97,167 kg. Tidak ada data dummy yang dimasukkan ke SQLite usaha.

## Skenario tambahan yang diuji

- Jumlah kg pecahan dan pcs wajib bulat; uang dan rasio HPP memakai aritmetika eksak.
- Antrean beberapa penjualan, sinkronisasi berulang, dan panggilan sinkronisasi bersamaan.
- Server menerima transaksi tetapi respons hilang; server mati setelah POST dikonfirmasi tetapi sebelum snapshot terakhir ditarik.
- Harga berubah, produk nonaktif, dan stok pusat kurang: tetap bermasalah, tidak otomatis synced.
- Total client dilarang, uang kurang ditolak, pemilik UUID diperiksa, dan role cashier tidak mendapat akses inventory/laporan owner.
- Katalog berubah lewat web terdeteksi meskipun tidak ada observer Eloquent, melalui fingerprint snapshot.
- Pemulihan backup pending setelah server sudah menyimpan transaksi tidak menurunkan transaksi lokal synced atau membuat duplikasi pusat.
- Penjualan dan stok tetap tersedia setelah SQLite ditutup/dibuka kembali.
- Filter tanggal laporan, sheet transaksi/rincian/stok/biaya, serta checksum dan kepemilikan backup.
- Validasi URL membatasi HTTP ke alamat IPv4 LAN/loopback yang benar; hostname publik yang menyerupai IP privat ditolak.

## Build Android dan batas verifikasi

APK debug berhasil dibangun dengan `flutter build apk --debug --target-platform android-arm64` (exit 0). Lokasi: `C:\0ASP\CODING\FLUTTER\POS\aplikasi_kasir_pos\build\app\outputs\flutter-apk\app-debug.apk`.

- Ukuran: 98.150.572 byte (sekitar 98 MB).
- SHA-256: `CC8D954866E2EBADDD1E1E4F076DDF3628DC4675DCEEDC25205F6E95D77D239B`.
- Package: `com.example.aplikasi_kasir_pos`, versi 1.0.0+1, label BuahPOS, compile/target SDK 36.
- Pemeriksaan ZIP: `lib/arm64-v8a/libflutter.so`, `lib/arm64-v8a/libsqlite3.so`, Roboto regular dan bold tersedia.
- Android apksigner: **Verifies**, signature scheme v2, satu signer debug. Ini bukan signing rilis/Play Store.
- Engine Flutter dibangun untuk ARM64. Sebagian dependensi JNI juga membawa library ABI lain; keberadaan library tersebut tidak menjadikan APK ini universal. Gunakan `-Universal` pada helper bila memerlukan engine untuk ABI lain.

Pengujian instalasi dan interaksi pada HP/emulator Android belum dilakukan karena tidak ada perangkat Android terhubung saat audit. Keberhasilan build/verifikasi APK tidak dianggap sebagai bukti pengujian perangkat nyata.

Build pertama berhenti pada pemasangan NDK 28.2 karena ruang C: tidak cukup, bukan karena kegagalan pengujian Dart. Build dilanjutkan memakai salinan SDK/cache pada D:\BuahPOS-Android-Tools, dengan source proyek tetap di C:. SDK asli dipertahankan dan folder build awal disimpan di .dart_tool/buahpos-build-before-d-cache. Server/database dummy dihentikan dan hanya direktori datanya yang dibuat untuk pengujian ini dibersihkan setelah seluruh tes integrasi selesai.

Percobaan berikutnya sempat gagal ketika Gradle memindahkan berkas cache dan saat retry memilih NDK C: yang belum lengkap. Pemeriksaan berkas sementara dihentikan, pengaturan SDK Flutter dipilih konsisten ke D:, lalu build berhasil menggunakan cache yang sudah terunduh. NDK 28.2, Build Tools 36, platform 35 dan CMake kini tersedia di SDK tambahan. Peringatan Java target 8 dari dependensi tidak menggagalkan build akhir.

Belum diverifikasi secara interaktif: Android secure storage pada HP pengguna, dialog pemilihan file, share ke akun Google Drive, dialog printing/printer, instalasi APK pada HP tertentu, mode background ketika aplikasi ditutup paksa, dan variasi Android/OEM. API Drive otomatis bukan syarat MVP dan tidak ditambahkan pada Flutter.

Belum disediakan: multi-device realtime, UI rotasi perangkat, antrean pembelian/stock adjustment offline di Flutter, dan penyelesaian harga historis yang berbeda dari harga pusat tanpa mengubah payload. HPP dihitung saat server memposting penjualan menurut persediaan rata-rata bergerak saat itu; bukan replay historis seluruh kejadian stok.

## Mengulang pengujian dengan aman

```powershell
# Laravel standar: SQLite memori dipaksa oleh phpunit.xml
php vendor/bin/phpunit --no-progress

# Flutter
flutter analyze
flutter test
```

Untuk tes MariaDB/MySQL, buat database baru berawalan `pos_mobile_test_`, gunakan konfigurasi PHPUnit terpisah yang memaksa koneksi dan nama database uji, lalu jalankan runner PHPUnit langsung. Jangan mengganti konfigurasi tes standar menjadi database usaha.

Untuk tiga fase live, gunakan `test/live_sync_test.dart` dengan POS_E2E_URL ke server dummy, POS_E2E_DB_PATH ke file SQLite uji yang sama, dan POS_E2E_PHASE berturut-turut online, offline, reconnect. Jalankan offline hanya setelah server dummy dihentikan; nyalakan kembali server/database yang sama sebelum reconnect. MobileDemoSeeder menolak database non-uji atau database yang telah berisi data.

## Pengujian tambahan — pembatalan pembelian

Sepuluh tes pembatalan lulus dengan 85 assertion. Suite keseluruhan terakhir lulus 47 tes/274 assertion pada SQLite memori dan pada MariaDB 10.4.32 dengan driver mariadb. Tes MariaDB memakai database baru berawalan pos_mobile_test_cancel_ pada port 3306; hanya database dummy tersebut yang dihapus setelah tes selesai. db_poskasir tidak dipakai untuk tes.

Pembatalan memulihkan jumlah dan nilai persediaan dari pembelian, menyimpan alasan/aktor/waktu, mengeluarkan transaksi dari ringkasan dan CSV, dan mempertahankan transaksi asli. Jika ada penjualan atau pengurangan stok terkait setelah pembelian, seluruh pembatalan ditolak tanpa perubahan sebagian. Katalog API mencerminkan stok baru; transaksi mobile yang stoknya belum cukup tetap ditolak, lalu UUID yang sama dapat dikirim setelah pembelian pengganti dicatat.

Backup sebelum pengaktifan: storage/app/private/backups/pos-20261101-181733-s68aom.json.gz. Migration hanya menambah tiga kolom nullable pada transaksi di db_poskasir. Pemeriksaan checksum seluruh kolom data usaha yang sudah ada, sebelum/sesudah migration, menghasilkan nilai yang sama. Tidak ada pembatalan transaksi usaha dilakukan oleh pengujian atau proses pengaktifan.

Pemeriksaan form, label status, halaman mutasi, dashboard, laporan, dan CSV dijalankan melalui pengujian HTTP Laravel. Dialog konfirmasi browser dan interaksi visual pada perangkat pengguna belum diuji secara langsung.