# Berkas integrasi dan alasan perubahan

## Laravel — diubah

| Berkas | Alasan |
|---|---|
| composer.json / composer.lock | Sanctum untuk token mobile; deklarasi ekstensi BCMath untuk perhitungan eksak |
| bootstrap/app.php | Memuat route API, alias kemampuan/token/owner, respons konflik 409; trusted proxy ngrok dipertahankan |
| app/Models/User.php | Trait HasApiTokens; role tidak ditambahkan ke input mass assignment |
| app/Support/Pos.php | Parsing berat tanpa float dan rasio uang/HPP eksak menggunakan BCMath |
| app/Services/InventoryService.php | Satu aturan transaksi web/API; pemeriksaan pemilik UUID, harga/satuan mobile, dan konflik stok di bawah lock |
| app/Services/BackupService.php | Backup v2 membawa perangkat/receipt, restore mencabut token, dukungan backup v1 pada tujuan kosong |
| app/Http/Controllers/AuthController.php | Perubahan password mencabut token API bila tabel Sanctum tersedia |
| routes/web.php | Administrasi web dibatasi owner; database lama tanpa kolom role tetap memperlakukan akun lama sebagai owner |
| phpunit.xml | Memaksa SQLite memori untuk pengujian standar agar variabel database luar tidak mengarahkan tes ke data usaha |
| tests/Feature/PosTest.php | Mengambil ID transaksi nyata, tidak mengasumsikan auto increment selalu mulai 1; kompatibel rollback MySQL |
| .gitignore | Mengabaikan profil privat `.env.mobile` |
| README.md | Tautan panduan integrasi tambahan |

## Laravel — baru

- `database/migrations/2026_11_01_000001_add_mobile_integration.php`: menambah mobile_role pada users, personal_access_tokens, mobile_devices dan mobile_receipts. Migration lama tidak diubah.
- `config/mobile.php`: identitas toko dan masa berlaku token.
- `routes/api.php`: endpoint JSON dengan versi v1 dan kemampuan token.
- `app/Exceptions/SyncConflict.php`: konflik terstruktur yang tidak dianggap sukses oleh mobile.
- `app/Http/Middleware/EnsureMobileToken.php`, `EnsureOwner.php`: token perangkat aktif dan pembatasan owner.
- `app/Http/Requests/MobileSaleRequest.php`: validasi payload integer, UUID dan larangan total/stok dari client.
- `app/Http/Resources/ProductResource.php`: kontrak katalog yang stabil dan tipe integer eksplisit.
- `app/Services/MobileSyncService.php`: canonical payload/hash, idempotency, serialisasi perangkat, snapshot katalog dan cursor receipt.
- `app/Http/Controllers/Api/AuthController.php`, `SyncController.php`: autentikasi/API dengan service bisnis yang sama dengan web.
- `database/seeders/MobileDemoSeeder.php`: data dummy, menolak database non-uji atau database yang sudah berisi data.
- `tests/Feature/MobileApiTest.php`: pengujian API, konflik, peran, aritmetika dan backup/idempotency.
- `PREPARE-MOBILE.ps1`, `JALANKAN-MOBILE-API.bat`: profil pengembangan MySQL terpisah dan peluncur API/web.
- `docs/MOBILE-AUDIT.md`, `MOBILE-API.md`, `MOBILE-SETUP.md`, `MOBILE-TESTS.md`, `MOBILE-CHANGES.md`: audit, kontrak, prosedur, hasil dan batas verifikasi.

## Flutter — baru / starter diganti

| Berkas / direktori | Fungsi |
|---|---|
| lib/main.dart | Membuka SQLite dan mengikat repository ke Riverpod |
| lib/core/amounts.dart | Rupiah, konversi berat integer, tanggal usaha Jakarta, JSON canonical |
| lib/data/database.dart / database.g.dart | Skema Drift dan kode hasil generator untuk katalog, transaksi, item, biaya dan pengaturan |
| lib/data/pos_repository.dart | Commit lokal atomik, proyeksi stok, payload tetap, konfirmasi dan rekonsiliasi snapshot |
| lib/sync/api_client.dart | Dio, token bearer, URL LAN/HTTPS, respons API/error |
| lib/sync/sync_service.dart | Antrean berurutan, pengiriman ulang, konflik dan satu sinkronisasi aktif |
| lib/state/app_controller.dart | Riverpod, secure storage token, timer aktif, login dan state UI |
| lib/ui/ | Ringkasan, produk/stok, kasir, riwayat, pengaturan dan laporan |
| lib/reports/report_service.dart | PDF/Excel berdasarkan rentang tanggal |
| lib/backup/backup_service.dart | Backup terstruktur/checksum dan restore merge berdasarkan UUID |
| assets/fonts/ | Roboto reguler/bold dan lisensi Apache; PDF tidak memerlukan unduhan font |
| pubspec.yaml / pubspec.lock | Dependensi dan aset sesuai teknologi yang diminta |
| android/app/src/main/AndroidManifest.xml | Nama BuahPOS, izin internet, cleartext LAN pengembangan, menonaktifkan backup Android tak terkontrol |
| android/gradle/wrapper/gradle-wrapper.properties | Paket Gradle binary versi sama dan verifikasi checksum untuk mengatasi unduhan wrapper yang macet |
| test/helpers.dart / offline_sync_test.dart | Server tiruan, database nyata, kegagalan jaringan, konflik, ekspor dan restore |
| test/widget_test.dart / goldens/ | Layout ponsel dan navigasi kasir dengan font asli |
| test/server_url_test.dart | Menolak hostname publik yang menyerupai alamat IP LAN dan memeriksa validasi URL server |
| test/live_sync_test.dart | Tiga fase terhadap Laravel + MariaDB nyata: online, server mati, tersambung kembali |
| README.md | Panduan menjalankan dan tautan dokumentasi backend |
| BUILD-ANDROID.ps1 | Menjalankan build/run Android dengan SDK/cache tambahan D: pada laptop yang ruang C:-nya terbatas |

Direktori build, cache generator dan file laporan contoh adalah keluaran pengujian, bukan kode sumber aplikasi. Tidak ada deploy produksi, penghapusan data usaha, penggantian `.env` aktif atau migration pada SQLite usaha yang dilakukan.

Alat build tambahan berada di `D:\BuahPOS-Android-Tools`. SDK asli tidak dipindahkan/dihapus. `android/local.properties` (berkas lokal yang diabaikan Git) memakai SDK tersebut saat helper dijalankan; `build` adalah junction ke output D:. Ini penyesuaian lingkungan build, tidak mengubah lokasi source maupun database produksi.

Pengaturan SDK Flutter dipilih ke SDK lengkap pada D: agar percobaan ulang tidak memakai NDK C: yang sebelumnya tidak selesai terpasang. Helper menjaga lokasi tersebut konsisten. CMake yang sudah tersedia juga disalin ke SDK tambahan; Android Studio dan SDK asli dipertahankan.

## Tambahan 1 November 2026 — Batalkan pembelian

- Migration 2026_11_01_175835_add_purchase_cancellation_to_transactions_table.php menambah cancelled_at, cancelled_by dan cancellation_reason, tanpa menghapus transaksi.
- app/Services/InventoryService.php: pembatalan dalam database transaction, penguncian transaksi/produk, mutasi purchase_cancel, pemeriksaan stok/nilai dan penolakan jika ada pengurangan stok sesudah pembelian. Pengiriman ulang pembatalan tidak mengurangi stok lagi.
- app/Http/Controllers/PosController.php dan routes/web.php: POST pembelian/{id}/batalkan untuk owner, validasi alasan, serta keterangan pembatal pada struk.
- app/Services/ReportService.php: query transaksi aktif dipakai pada ringkasan, laporan harian dan ekspor CSV agar pembelian batal tidak ikut terhitung.
- app/Services/BackupService.php: menyimpan status pembatalan dan menerima backup terdahulu yang belum mempunyai tiga kolom baru.
- resources/views/receipt.blade.php, history.blade.php, dashboard.blade.php dan stock.blade.php: tombol/form pembatalan, konfirmasi, alasan wajib, status Dibatalkan, nilai asli dicoret, serta label mutasi.
- public/css/pos.css: tampilan tombol dan panel pembatalan.
- tests/Feature/PurchaseCancellationTest.php: 10 tes tambahan, mencakup laporan/CSV, berat pecahan, retry, otorisasi, stok tidak negatif, pembatalan beberapa barang, backup lama/baru, dan konflik transaksi mobile.

Pengaktifan pada profil mobile/MariaDB db_poskasir sudah dijalankan setelah backup. Checksum kolom data usaha sebelum/sesudah migration identik: 1 pengguna, 6 produk, 7 transaksi, 7 item, 7 mutasi, 0 biaya, 2 pengaturan. Tidak ada transaksi usaha yang dibatalkan secara otomatis. Profil SQLite lama tetap didukung tanpa kolom tambahan; jalankan migration pada profil tersebut bila fitur juga ingin digunakan di sana.

Cache hasil tes Flutter awal dipindahkan ke D:\BuahPOS-Android-Tools\outputs\initial-test-build, dan NDK C: dipindahkan utuh ke D:\BuahPOS-Android-Tools\outputs\original-c-ndk28 setelah seluruh checksum salinan diverifikasi. Kedua jalur C: tetap tersedia melalui junction. Langkah ini membebaskan ruang C: untuk backup/migration; source POS dan data usaha tidak dipindahkan.