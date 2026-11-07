# Audit integrasi mobile — 1 November 2026

## Keadaan sebelum perubahan

- Laravel 13.39.0, PHP 8.3.16, PHPUnit 12.5.42, tanpa Sanctum dan tanpa `routes/api.php`.
- 26 pengujian lama, 122 assertion: lulus. Pengujian menggunakan SQLite `:memory:`.
- Database aktif SQLite `database/database.sqlite`, bukan MySQL. Terdapat 1 pengguna, 1 produk, 2 transaksi, 2 item transaksi, dan 2 mutasi. Data ini tidak boleh ditimpa atau dimigrasikan otomatis.
- Tabel usaha: users, products, transactions, transaction_items, stock_movements, expenses, settings. Tabel pendukung: sessions, cache/cache_locks, jobs/job_batches/failed_jobs, password_reset_tokens, migrations.
- Produk menyimpan harga jual Rupiah bulat, stok per 1/1000 unit, nilai persediaan, batas minimum, kategori, satuan kg/pcs, dan status aktif. Harga beli historis berada di item pembelian; harga pokok berasal dari nilai persediaan rata-rata bergerak.
- `PosController` menangani web; `InventoryService` menjalankan transaksi/pengurangan stok; `ReportService` menghitung omzet, HPP, laba dan arus kas; `BackupService` menangani backup terstruktur dan Google Drive.
- `InventoryService` sudah menggunakan transaksi database, urutan penguncian produk, pemeriksaan stok, penulisan kondisional, dan `request_key` unik. Namun replay sebelumnya hanya memeriksa UUID, belum membandingkan pemilik dan isi permintaan. Belum ada registrasi perangkat, antrean mobile, atau konfirmasi sinkronisasi.
- Login web memakai session, hash password, pembatas percobaan login dan CSRF. Belum ada autentikasi bearer atau pembatasan kemampuan API.
- Harga jual diambil dari server; HPP dibekukan saat penjualan dicatat. Laba bersih = omzet − HPP − biaya − kerugian buah rusak. Pembelian memengaruhi persediaan dan arus kas, tidak dikurangkan dua kali dari laba.
- Konversi berat dan beberapa perkalian masih melewati floating point. Perlu operasi integer/desimal eksak untuk kontrak mobile.
- Web sudah mencakup login, kasir, pembelian, katalog, restock, buah rusak, biaya, struk, laporan CSV, backup/restore, dan sambungan Drive. Tidak ada PDF/Excel native, kasir offline, API atau sinkronisasi mobile.
- Flutter 3.47.9/Dart 3.13.7 dan toolchain Android tersedia. Folder Flutter tujuan sudah berisi starter counter, belum ada fitur POS. Tidak ada HP/emulator Android aktif pada audit awal.
- XAMPP menyediakan MariaDB 10.4.32 (kompatibel protokol MySQL); layanan tidak aktif pada audit awal. Pengujian MySQL harus memakai database pengembangan terisolasi, bukan data usaha.

## Perubahan minimum dan urutan

1. Tambahkan Sanctum, endpoint `/api/v1`, kemampuan token dan identitas satu perangkat kasir utama. Web tetap memakai session.
2. Tambahkan migration baru untuk peran mobile, perangkat, dan receipt sinkronisasi. Jangan mengubah migration lama. Jangan menjalankan migration pada database usaha selama implementasi.
3. Gunakan `InventoryService` untuk web dan API. Tambahkan pemeriksaan harga/satuan mobile di dalam transaksi yang sama, operasi aritmetika eksak, serta ikatan UUID dengan pemilik, perangkat, dan hash payload.
4. Buat Flutter dengan Drift, Riverpod dan Dio. Penjualan lokal, item, dan reservasi stok harus atomik. Berat integer per 1/1000 unit; uang integer Rupiah.
5. Sinkronisasi mengirim transaksi satu per satu dalam urutan lokal. Status `synced` hanya sesudah konfirmasi UUID/total yang valid. Timeout mempertahankan UUID dan payload. Konflik tidak menghapus transaksi.
6. Pull katalog menggunakan snapshot konsisten dan cursor receipt. Bedakan `synced` dengan `reflected`: stok server baru menggantikan proyeksi lokal setelah snapshot mengonfirmasi receipt. Ini mencegah pengurangan ganda setelah respons jaringan hilang.
7. Tambahkan laporan PDF/Excel dan backup terstruktur. Restore menggabungkan berdasarkan UUID, memvalidasi checksum dan kepemilikan, tidak menghapus transaksi yang sudah ada, serta tidak membawa token login dalam file.
8. Uji SQLite, database MySQL/MariaDB terisolasi, unit/widget Flutter, integrasi HTTP nyata, build Android dan keterbatasan pengujian perangkat. Dokumentasikan hasil yang benar-benar dijalankan.

## Kebijakan konflik MVP

- Harga/satuan berubah atau produk nonaktif: HTTP 409; transaksi offline tetap berstatus bermasalah untuk pemeriksaan pemilik.
- Stok pusat tidak mencukupi: HTTP 409; tidak membuat stok negatif atau transaksi parsial.
- UUID sama dengan payload/pemilik/perangkat berbeda: HTTP 409; tidak menimpa transaksi sebelumnya.
- Gangguan jaringan/5xx: tetap pending dan dapat dicoba ulang memakai UUID yang sama.
- Login pertama dan unduhan katalog pertama memerlukan server. Setelah itu aplikasi dapat dipakai offline; login baru dan sinkronisasi memerlukan server kembali.
- Satu perangkat utama, tidak ada janji sinkronisasi realtime banyak perangkat. Hindari transaksi stok paralel web ketika HP offline; konflik tetap mungkin dan ditampilkan.
- Migrasi data SQLite usaha ke pusat MySQL adalah langkah operasional terpisah yang memerlukan backup dan rekonsiliasi. Selama pengembangan `.env` aktif tidak diganti.

## Peta arsitektur untuk dipelajari

```mermaid
flowchart LR
    UI[Flutter / Riverpod] --> LOCAL[(Drift / SQLite)]
    LOCAL --> OUTBOX[Pending dengan UUID tetap]
    OUTBOX --> SYNC[SyncService / Dio]
    SYNC --> AUTH[Sanctum + token perangkat]
    AUTH --> MOBILE[MobileSyncService]
    MOBILE --> INV[InventoryService]
    WEB[Controller web Laravel] --> INV
    INV --> CENTRAL[(MySQL pusat)]
    CENTRAL --> ACK[Receipt + snapshot stok]
    ACK --> LOCAL
```

Controller mengurus HTTP, autentikasi dan validasi bentuk input. InventoryService mengurus aturan usaha dan perubahan stok. MobileSyncService menambahkan aturan pengiriman ulang/snapshot tanpa membuat aturan penjualan kedua. PosRepository mengurus commit lokal dan proyeksi stok; SyncService mengurus urutan komunikasi dan kegagalan jaringan. UI tidak menghitung atau mengubah stok server secara langsung.

Contoh 100 kg dan penjualan offline 1,25 kg:

| Tahap | Status | reflected | Stok snapshot lokal | Reservasi lokal | Tersedia |
|---|---|---|---:|---:|---:|
| Baru disimpan | pending | false | 100 kg | 1,25 kg | 98,75 kg |
| POST dikonfirmasi, pull belum berhasil | synced | false | 100 kg | 1,25 kg | 98,75 kg |
| Snapshot server mengonfirmasi UUID | synced | true | 98,75 kg | 0 | 98,75 kg |

Jika respons POST hilang, baris tetap pending sampai receipt ditemukan lewat pull atau replay UUID yang sama. Isi transaksi tidak diganti diam-diam dan stok tidak dikurangi dua kali.
