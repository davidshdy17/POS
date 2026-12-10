# Audit POS V2

Tanggal audit 25 November 2026, Asia/Jakarta. Status Phase 0. Implementasi menunggu persetujuan pemilik.

## Ringkasan keputusan

BuahPOS yang ada layak menjadi fondasi backend POS V2. Alur stok, pembulatan uang, snapshot HPP, transaksi atomik, dan sinkronisasi UUID sudah memiliki pengujian. Perubahan terbesar adalah isolasi bisnis, pembelian dengan penerimaan terpisah, batch FIFO, retur/reversal, dan frontend Blazor. Laporan historis rata-rata bergerak harus tetap dapat dibaca sebagai laporan dengan metode tersebut.

Branch audit adalah `audit/pos-v2-phase-0-20261125`, berangkat dari commit `072cbb3`. Saat audit dimulai, working tree `main` berisi perubahan lokal untuk grade, Laragon, harga fleksibel, dan pengarsipan produk. Branch baru membawa perubahan itu. Audit membaca isi working tree aktual, bukan menganggap HEAD mewakili aplikasi yang dipakai. Perubahan lokal tersebut belum dikomit oleh audit. Phase 1 perlu membuat baseline yang ditinjau sebelum memulai feature branch dan lingkungan pengembangan terpisah.

## Ruang lingkup dan bukti

Lokasi backend `C:\0ASP\CODING\LARAVEL\AplikasiPOS\POS`. Flutter yang sudah ada berada di `C:\0ASP\CODING\FLUTTER\POS\aplikasi_kasir_pos`. Audit mencakup seluruh kode aplikasi milik proyek, route, konfigurasi, migration, dependency manifest/lock, Blade, JavaScript aktif, dan semua kelas pengujian. Kode vendor diperiksa hanya pada bagian yang diperlukan untuk kompatibilitas dan harness pengujian.

Database aktif diperiksa melalui PDO dalam transaksi READ ONLY lalu rollback, tanpa boot aplikasi Laravel. Pemeriksaan membaca metadata, daftar migration, agregat jumlah, dan rekonsiliasi. Kredensial, password hash, token, nama pelanggan, dan baris transaksi tidak disalin ke dokumen. Ini merupakan snapshot saat audit, sehingga aktivitas toko setelahnya dapat mengubah jumlah.

## Stack terpasang

| Komponen | Hasil pemeriksaan |
|---|---|
| Laravel / Sanctum | 13.39.0 / 4.3.3 |
| PHP operasional | Laragon 8.3.30 dengan BCMath, PDO MySQL/SQLite, mbstring, OpenSSL, curl |
| Database operasional | MySQL 9.1.0, profil `.env.mobile`, `db_poskasir` |
| Testing / formatter | PHPUnit 12.5.42 / Pint 1.32.1 |
| UI sekarang | Blade, CSS dan JavaScript di `public`; Vite/Tailwind tercantum tetapi bukan pipeline UI operasional |
| .NET lokal | SDK 10.0.103 dan 10.0.204, juga 5.0.408 lama; executable tersedia di Program Files |
| Frontend C# | Belum ada `.csproj` atau `.razor` pada aplikasi ini |
| Mobile | Flutter, Drift SQLite, Riverpod, Dio, sinkronisasi offline-first satu HP utama |

Lokasi PHP dipilih oleh `POS-PHP.cmd`. `JALANKAN-MOBILE-API.bat` melayani web/API port 8001. `.env` lama masih memilih SQLite port 8000. Kedua profil perlu dibedakan saat menjalankan perintah. `composer setup` menjalankan generate key dan migration, sehingga tidak cocok sebagai perintah audit atau persiapan otomatis terhadap profil toko.

## Arsitektur dan fitur yang ada

| Area | Implementasi saat ini | Kebutuhan V2 |
|---|---|---|
| Akun | Setup pemilik pertama, login sesi, logout, ganti password | Registrasi bisnis, profil, membership dan policies |
| Produk | kg/pcs, harga default, minimum, grade, harga custom, nonaktif, hapus produk kosong tanpa histori/arsip jika ada histori | Unit configurable, categories, business scope, API CRUD |
| Pembelian | Lunas dan langsung diterima, harga satuan atau biaya borongan utuh | Draft/pending, nota satuan berbeda, penerimaan aktual, biaya terurai |
| Penjualan | Keranjang, berat pecahan, diskon transaksi, tunai/QRIS/transfer, struk | Diskon item, FIFO, reversal, retur parsial |
| Persediaan | Saldo produk dan ledger, HPP rata-rata bergerak, opname, kosongkan stok | Batch FIFO dan alokasi per pergerakan |
| Buah rusak | Qty dan alasan, biaya sesuai rata-rata saat pencatatan | Waste batch, kategori alasan dan analitik |
| Biaya | Tambah dan daftar berdasarkan periode | Edit terkendali, reversal, kategori, pemisahan owner withdrawal |
| Laporan | Penjualan, HPP, laba, arus kas, harian, produk terlaris, grade, CSV | Produk neto setelah diskon/waste, tren, perbandingan dan metrik persediaan periode |
| Dashboard | Ringkasan dan batang tujuh hari | Grafik garis dan filter periode |
| Mobile API | Sanctum bearer, katalog, sync pull, sales, inventory owner, laporan | Pertahankan v1 dan adaptasi shared service setelah migrasi |
| Backup | JSON gzip versi 1–3, checksum, restore CLI, Google Drive OAuth | Versioning V2, isolasi tenant dan restore drill |

Hanya `User` memakai model Eloquent. Data usaha lain memakai Query Builder dalam `PosController`, `InventoryService`, `ReportService`, `MobileSyncService`, dan `BackupService`. Tidak ada business model, policy, supplier entity, batch model, atau allocation table. Query Builder sendiri bukan cacat keamanan, tetapi boundary bisnis dan hubungan domain perlu dibuat eksplisit ketika V2 dibangun.

## Hasil database aktual

| Entitas | Baris |
|---|---:|
| users | 1 |
| products / product_grades | 19 / 6 |
| transactions / transaction_items | 158 / 216 |
| stock_movements | 236 |
| expenses | 4 |
| mobile_devices / mobile_receipts | 1 / 8 |

Terdapat 124 penjualan dan 34 pembelian, periode tanggal transaksi 1–25 November 2026. Satu pembelian berstatus dibatalkan. Sebanyak 57 penjualan memakai diskon transaksi. Produk menggunakan 18 unit kg dan satu pcs. Seluruh tujuh migration yang ada telah dijalankan, termasuk grade dan pembatalan pembelian.

Rekonsiliasi pada snapshot ini menghasilkan nol selisih antara saldo produk dan SUM ledger untuk qty/nilai, nol selisih subtotal/HPP transaksi dengan item, serta nol item tanpa produk/transaksi induk. Tidak ada produk bersaldo positif dengan nilai nol pada saat audit. Ada satu opname positif dengan nilai perolehan positif. Hasil ini membuktikan kesesuaian internal pada snapshot tersebut, tetapi tidak membuktikan kuantitas fisik atau kebenaran nota pemasok.

Skema aktual memiliki 19 tabel. Tabel utama adalah products, product_grades, transactions, transaction_items, stock_movements, expenses, settings, users, mobile_devices, mobile_receipts dan personal_access_tokens. Sisanya adalah tabel framework untuk sesi, reset password, cache, job dan migration. Tidak ada `business_id`, batch, alokasi FIFO, penerimaan pembelian, atau retur.

## Penilaian kualitas, keamanan dan keuangan

| Prioritas | Temuan dan bukti | Dampak / tindakan usulan |
|---|---|---|
| P1 sebelum multi-business | Query global di `PosController`, `ReportService`, `MobileSyncService::pull`, `SettingsController`; semua settings satu toko | Buat business context, membership, policies, scoped lookup dan composite FK sebelum membuka registrasi banyak bisnis |
| P1 sebelum FIFO | `InventoryService::prepareLines` menghitung HPP dari stock_value/stock_qty | Pakai saldo pembukaan terverifikasi; pertahankan cost historis lama |
| P1 sebelum analitik produk | `PosController::reports` menjumlahkan total item sebelum diskon transaksi, group top berdasarkan nama/unit | Alokasi diskon deterministik per item dan grouping product ID. Nama historis tetap snapshot tampilan |
| P2 | `ReportService::activeTransactions` mengeluarkan pembelian yang dibatalkan dari periode awal | Tentukan kebijakan period closing dan event refund/reversal agar periode lampau tidak berubah tanpa penjelasan |
| P2 | `Api/SyncController::waste` tanpa UUID operasi | Pengiriman ulang bisa mengurangi stok dua kali. V2 harus idempotent untuk seluruh mutation inventory |
| P2 | Web `InventoryService::transact` mengembalikan transaksi lama berdasarkan UUID/pemilik/jenis tanpa membandingkan payload | Konflik isi ulang perlu 409. Unique constraint melindungi double commit, tetapi race web bisa menjadi error mentah |
| P2 | `adjustStock` memakai expected_stock_qty saja | Saldo berubah lalu kembali ke qty semula dapat lolos pemeriksaan stale. V2 gunakan version/revision produk dan lock |
| P2 | `adjustStock` menilai opname masuk dari stok nol dengan biaya nol | Kasus baru memerlukan bukti biaya/approval pembukaan. Snapshot database audit tidak memiliki saldo positif bernilai nol |
| P2 | Biaya borongan dan expenses tidak mempunyai hubungan sumber biaya | Ongkir bisa dimasukkan dua kali. Buat allocation cost yang dapat ditelusuri dan larangan double capitalization |
| P2 sebelum SaaS | Restore mengganti seluruh tabel yang didukung dan menghapus sesi/token | Desain restore terisolasi dengan pemetaan tenant dan rekonsiliasi receipt |
| P2 deployment | Profil lokal, dev server bind semua interface, HTTPS/cookie produksi belum dipasang | Deployment terpisah perlu HTTPS, Secure cookies, debug off, user DB terbatas dan pengujian hosting |
| P3 | Pull memuat katalog penuh untuk hash, mengirimnya hanya saat berubah, dan selalu mengirim seluruh biaya owner | Gunakan paginated/delta endpoints dan katalog revision setelah kebutuhan nyata meningkat |
| P3 | Validasi banyak di controller, Blade membaca settings, belum ada policies/domain models | Ekstraksi bertahap memakai Form Requests, Resources, Models dan services yang teruji |

P1 di sini adalah penghalang rilis fitur V2 terkait. Ketiadaan tenant boundary pada aplikasi satu toko tidak diasumsikan sebagai kebocoran antar bisnis yang sudah terjadi.

Kontrol yang bisa dipakai kembali meliputi CSRF web, session regeneration, Hash password, throttle login, role owner/cashier, Sanctum abilities, private backup storage, escaping Blade, netralisasi formula CSV, UUID unique, transaksi DB dan lock produk terurut. Backup berisi hash password dan keuangan, dilindungi checksum tetapi belum dienkripsi. HTTPS produksi dan enkripsi backup perlu menjadi keputusan deployment.

## Reuse, refactor dan komponen baru

- Reuse `Pos::quantity` dan `Pos::ratio`, snapshot item, struktur ledger, UUID/receipt, partial retry semantics, validasi kg/pcs dan pengujian lama.
- Refactor `InventoryService` ke operasi batch/alokasi melalui façade yang mempertahankan caller lama. Pecah controller berdasarkan domain saat endpoint V2 dibuat. Tambah relasi Eloquent secara bertahap terhadap tabel yang tetap dipakai.
- Buat businesses/memberships, unit/category/supplier, purchase receipt workflow, inventory batches, batch allocations, waste details, return/reversal dan audit logs.
- Ganti frontend operasional secara bertahap melalui Blazor `/app/`. Kontrol Blade dan v1 yang lama dapat menjadi jalur validasi parity selama migrasi yang disetujui.

## Deliverable lanjutan dan batas audit

Arsitektur dan versi kandidat ada di [ARCHITECTURE.md](ARCHITECTURE.md), ERD di [DATABASE_DESIGN.md](DATABASE_DESIGN.md), cutover/rollback di [MIGRATION_PLAN.md](MIGRATION_PLAN.md), rumus di [BUSINESS_RULES.md](BUSINESS_RULES.md), serta roadmap di [DEVELOPMENT_PROGRESS.md](DEVELOPMENT_PROGRESS.md). Pertanyaan keputusan ada di [REQUIREMENTS.md](REQUIREMENTS.md).

Audit tidak memasang paket atau membangun Blazor. Pengujian FIFO, multi-tenant, browser cookie dan concurrency V2 belum tersedia. Hasil baseline yang dijalankan dicatat di [TESTING.md](TESTING.md). Perubahan file pada tahap ini hanya paket dokumentasi audit. Tidak ada approval produksi atau approval implementasi Phase 1 yang tersirat dari penyusunan proposal ini.
