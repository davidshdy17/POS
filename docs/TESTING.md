# Pengujian dan bukti Phase 0

Audit dijalankan 25 November 2026. File aplikasi operasional tidak diubah untuk menjalankan pengujian.

## Hasil yang benar-benar dijalankan

| Pemeriksaan | Hasil | Lingkungan |
|---|---|---|
| Baseline PHPUnit existing | 66 tests, 509 assertions, PASS | PHP Laragon 8.3.30, SQLite `:memory:`, salinan kode aktual dalam workspace audit |
| Rekonsiliasi ledger qty/nilai | 0 mismatch | PDO READ ONLY pada database operasional, lalu rollback |
| Rekonsiliasi total/HPP transaksi | 0 mismatch | Snapshot baca-saja yang sama |
| Item tanpa produk/transaksi | 0 orphan | Snapshot baca-saja yang sama |
| Positive stock dengan nilai nol | 0 produk | Snapshot baca-saja yang sama |
| Migration | 7 migration sudah berjalan | SELECT metadata/migrations |
| Git/secret tracking | `.env`, `.env.mobile`, backup privat diabaikan Git | `git ls-files` dan `git check-ignore` |

Baseline dijalankan dari salinan app/bootstrap/config/database migrations/public/resources/routes/tests, dengan vendor existing dibaca melalui autoloader. Source app dan test berasal dari working tree aktual. Tidak menyalin `.env`, database SQLite, atau private storage toko. Key pengujian dummy, session/cache array, queue sync dan database in-memory dipakai. File backup dummy, compiled views dan cache hasil PHPUnit berada di workspace audit. Route controller, query, formulir dan file exporter yang diuji merupakan salinan kode yang sama dengan aplikasi saat audit.

Suite mencakup auth setup/login/password, semua halaman, stock weighted average, gram/pcs, rounding residual, kurang stok, validasi pembayaran, UUID retry, grade/custom, pembelian borongan exact, opname/kosongkan stok, hapus/arsip produk, pembatalan pembelian, laporan/CSV, backup legacy/baru, Google mock dan trusted proxy HTTPS. Uji Google memakai Http fake. Dua example test sederhana tetap dihitung sebagai bagian dari 66 test. Tidak mengklaim 66 kasus bisnis semuanya.

Tes MySQL pada branch ini tidak dijalankan ulang selama audit. Hasil pengujian MySQL Laragon dari pekerjaan sebelumnya tercatat dalam percakapan/dokumen lama, bukan hasil baru Phase 0. Tidak ada test concurrency dua koneksi, Blazor build, browser end-to-end, FIFO, tenancy atau production readiness yang diklaim lulus.

## Matriks acceptance per fase

| Fase | Kasus wajib | Gate kelulusan |
|---|---|---|
| 1 | Environment terpisah, reproducible install, migrations rehearsal kosong + legacy clone sanitized, OpenAPI validation | Source operasi identik, key berbeda dan DB development terverifikasi |
| 2 | Register user+business+owner atomik, failure rollback, login/logout/me/profile, CSRF, 401/403/419, cross-business ID/list/report/export/settings/backup | Dua bisnis tidak bisa membaca/mengubah milik satu sama lain, termasuk forged parent/child FK |
| 3 | Weight/piece/bulk, pending tanpa stok, receive sekali, billed/received beda unit, count bulat, biaya terurai, allocation rounding | Qty/cost exact dan contoh pembelian spesifikasi cocok |
| 3–4 | FIFO 10kg@5.500 +10kg@8.000, jual12kg@10.000 | Revenue120.000, COGS71.000, gross49.000, sisa8kg/nilai64.000 |
| 4 | Dua sale simultan saat stok hanya cukup satu, reversed payload retry, lost response, duplicate receive, rollback partial, cancel/return parsial | MySQL multi-connection test, maksimal satu penggunaan qty yang sama dan UUID hasil tetap |
| 5 | Waste3kg dari sisa batchB, alasan/batch, expense edit/reverse, perolehan vs biaya umum, owner drawing | Waste24.000, profit after waste25.000, sisa5kg/nilai40.000, tanpa double posting |
| 6 | Diskon item/header, historical price change, nama produk berubah, no-revenue margin, return/waste date, all date filters, weekly/monthly, opening denominator | Sum produk=header, period/current terpisah, grafik dan total sama dengan backend ledger |
| 7 | Cookie login WASM nyata, header CSRF, credentials, refresh session, validation, responsive sidebar/cart/table/chart, deep-link fallback | Build net10/approved packages, browser test desktop+mobile dan semantic accessibility |
| 8 | Performance EXPLAIN, contract/regression, security, batch/ledger/cache property checks, e2e | Required suites lulus, batas performa disepakati dan failures transparan |
| 9 | Backup checksum+restore drill, data/receipt reconciliation, pending HP, rollback rehearsal | Owner menerima hasil dan menyetujui go-live |

## Invariant dan teknik

Uji concurrency perlu MySQL sungguhan dengan dua process/koneksi dan synchronization barrier. Menjalankan dua request berurutan pada SQLite tidak membuktikan lock/overselling. Gunakan schema uji beridentitas unik dan test guard yang menolak nama database usaha. Teardown hanya menyentuh schema test yang dibuat sendiri.

Uji exact allocation dengan batch biaya tidak habis dibagi qty, multi-grade same-product sale, last fragment dan pengembalian sebagian. Assert qty/cost tidak negatif, original cost = remaining cost + net allocated cost, dan total diskon/expense refund tepat. Uji idempotency payload sama/berbeda serta partial retry untuk semua mutation.

Tambahkan fixture retur pada allocation berbiaya nol akibat pembulatan, kemudian jual ulang stok yang kembali. Assert biaya tetap nonnegatif, signed ledger tetap cocok, dan gabungan cancel+return tidak melampaui qty/cost/refund transaksi asal. Ini mencegah penerapan rumus cumulative awal secara keliru setelah restorasi.

Tes migrasi membandingkan hash kolom lama, IDs, receipt UUID/hash/payload/cursor, total WAC lama dan saldo opening. Pastikan tenant mapping tidak menghilangkan histori, mengubah key toko, atau membuat pendapatan historis baru. Data pribadi disanitasi sebelum masuk fixture/repository.
