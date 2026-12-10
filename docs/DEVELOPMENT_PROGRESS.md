# Progres dan roadmap POS V2

Tanggal 25 November 2026. Phase 0 selesai dengan batas verifikasi yang dicatat. Phase 1–9 menunggu persetujuan. Tidak ada modul V2 yang dinyatakan sudah diimplementasikan.

## Hasil Phase 0

- Diperiksa working tree actual Laravel, dependency, schema operasional, jalur keuangan/inventory, web/API, Flutter dan pengujian.
- Dibuat branch audit `audit/pos-v2-phase-0-20261125` dari HEAD `072cbb3`, dengan perubahan lokal lama tetap terlihat sebagai baseline belum dikomit.
- Dibuat paket sepuluh dokumen yang diminta, termasuk arsitektur, ERD, business rules, kontrak target, migration/rollback dan matriks testing.
- PDO READ ONLY menghasilkan schema/aggregate evidence. Tidak ada perubahan record database. Baseline existing lulus 66 tes/509 asersi pada SQLite terisolasi.
- Versi kandidat .NET/MudBlazor/chart diverifikasi melalui sumber maintainer. Tidak ada install/upgrade dependency atau scaffolding frontend.

## Roadmap rinci dan dependency

| Fase | Pekerjaan | Deliverable konkret | Kriteria keluar |
|---|---|---|---|
| 1 Architecture | Selesaikan keputusan D1–D12, review dirty baseline, dev checkout+DB sanitized, versi exact, timezone/currency, ERD final, OpenAPI awal | Development branch/DB, migration rehearsal design, DTO/error contract, cost/return policy | Pemilik menyetujui aturan bisnis dan baseline dapat direproduksi |
| 2 Identity/Business | Businesses/membership/backfill, cookie auth, register/login/logout/me/profile, context middleware/policies | Scoped API dan mapping user/device lama, isolasi settings/backup/cache | Semua isolation/auth tests lulus sebelum registrasi publik |
| 3 Catalog/Purchasing/Inventory | Eloquent catalog/categories/units/suppliers, immutable units, purchase agreement/receipt/costs, opening batches, FIFO allocator | Batch writer dan compatibility façade, invariant ledger/cache | Tiga cara beli dan FIFO/rounding/receive tests lulus |
| 4 Transactions | Sale FIFO/diskon, idempotency semua mutations, sale cancel, customer/supplier returns, purchase cancel | Reversal/return linkage dan concurrency-safe posting | Concurrent sales, retries/lost-response, refunds dan historical allocation lulus |
| 5 Finance | Waste reason/batch, expenses correction/reversal, cash events/acquisition-cost controls | Profit and cashflow query layer, audited adjustment policy | Contoh waste dan anti-double-counting/reconciliation lulus |
| 6 Analytics | Dashboard dan produk, net item revenue, period opening/current, comparator, trends dan filters | Paginated API + definition metadata, explain/performance baseline | Sum produk dan laporan cocok dengan ledger, no-revenue/period boundary cases lulus |
| 7 Blazor | Standalone project, auth state, sidebar/components, DTO clients, dashboard/product analytics, catalogue/purchase/cashier/waste/settings | UI responsive dengan charts/loading/error/empty/confirmation | Browser/API contracts, build dan user acceptance per layar lulus |
| 8 Quality | Regression/e2e/security, MySQL contention, indexing, accessibility dan performance | Laporan coverage/failures dan fixed defects | Semua gate kritis lulus dan limitations diterima |
| 9 Cutover | Backup verify, rehearsal, compare history, freeze writers/pending HP, migration opening, rollback drill | Runbook, reconciliation sign-off dan release version | Persetujuan go-live eksplisit dari pemilik |

Kerangka Blazor dan session integration dapat dimulai setelah Phase 2 teruji. Halaman analitik read-only menjadi vertical slice UI pertama ketika endpoint Phase 6 siap, karena product analytics menjadi prioritas tinggi. Kasir Blazor mengikuti service FIFO yang sudah lulus agar UI tidak menjadi tempat menghitung stock/COGS. Phase 7 tetap gate penyelesaian seluruh frontend.

## Cara melaporkan setiap fase

Setiap laporan fase memuat fitur yang selesai, file dibuat/diubah, alasan arsitektur, migration/data impact, test command/environment/result, masalah yang tersisa dan pekerjaan berikutnya. Dokumen API dan rules diperbarui sesuai perilaku yang benar-benar diuji. Nilai contoh diberi label contoh dan tidak menjadi data dashboard dummy.

## Batas yang masih terbuka

FIFO opening memerlukan approval dan stock count fisik. Blazor sendiri belum didefinisikan offline. Partial receiving/deposit/biaya terlambat, retur, inventory adjustments dan lisensi grafik perlu keputusan. Pemindahan source backend dan production deployment belum disetujui. Pertanyaan terurut ada di [REQUIREMENTS.md](REQUIREMENTS.md).
