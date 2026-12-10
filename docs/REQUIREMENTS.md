# Kebutuhan dan keputusan terbuka POS V2

Status rancangan Phase 0. Sumber utama adalah spesifikasi pemilik POS V2 yang diterima 25 November 2026.

## Scope yang sudah jelas

- Backend Laravel existing, MySQL, Eloquent, service layer, Form Requests, API Resources, Sanctum dan policies.
- Frontend utama standalone Blazor WebAssembly dengan MudBlazor, HttpClient, responsive tables dan interactive line charts.
- Business isolation, registrasi owner dengan bisnis kosong, login/logout/me/profile, unit configurable, kategori, supplier dan arsip produk.
- Pembelian weight/piece/bulk dengan billed quantity berbeda dari actual inventory receipt. Batch terbentuk saat receive.
- FIFO, ledger, waste berbasis biaya, penjualan/retur/reversal, expense lifecycle dan dashboard/product analytics.
- Exact money/quantity, historical snapshots, safe migrations, rollback dan automated testing.
- Audit ini berhenti sebelum implementation. Persetujuan Phase 1 dan persetujuan deployment merupakan tahap yang berbeda.

## Kompatibilitas yang diperlukan

Flutter sudah ada dan aktif sebagai konsumen API v1. Usulan mempertahankan perangkat/receipt/UUID/server identity serta replay transaksi lama. Grade dan custom price web yang telah ditambahkan tetap menjadi fitur V2. Migrasi UI harus mempertahankan alur pembelian, kasir, waste, CSV, backup/restore dan sambungan Google Drive yang sudah dipakai, dengan adaptasi keamanan/isolation yang dijelaskan.

## Keputusan yang perlu dikonfirmasi

| ID | Keputusan | Usulan awal | Dampak jika berbeda |
|---|---|---|---|
| D1 | Mulai FIFO dari kapan dan bukti saldo | Cutover disepakati, opening batch nilai WAC terverifikasi, historis lama tetap WAC | Rekonstruksi lot historis membutuhkan nota/arrival order yang dapat diverifikasi |
| D2 | Unit pisang | Unit configurable, pemilik memilih pcs/sisir/tandan per produk | Tidak memakai satu konversi berat/jumlah untuk semua pisang |
| D3 | Kelanjutan Flutter | Tetap dipakai melalui adapter v1, pending UUID direkonsiliasi sebelum cutover | Menghentikan Flutter akan mengubah rollout dan dukungan offline |
| D4 | Offline Blazor | Online-first awal, offline sale tetap Flutter | Offline browser membutuhkan penyimpanan lokal, konflik dan pengujian tambahan |
| D5 | Pembayaran sebelum barang diterima | Catat deposit/payment event terpisah dari receive stok | Jika utang, termin dan parsial diperlukan, workflow purchase/payment bertambah |
| D6 | Partial receiving / biaya datang belakangan | Tentukan sebelum Phase 3, minta receipt per kedatangan dengan alokasi biaya exact | Revaluasi COGS transaksi yang sudah terjual memerlukan aturan tersendiri |
| D7 | Retur barang dan kas | Referensi item/discount/cost asli; kondisi sellable/quarantine/waste; refund event | Perlu kebijakan batas hari, approval dan retur tanpa struk |
| D8 | Opname gain/loss dan periode terkunci | Baris penyesuaian laba terpisah dengan alasan, biaya masuk terverifikasi | Rumus net profit dan laporan closing perlu disepakati |
| D9 | Bahasa UI awal | Indonesia agar sesuai penggunaan toko, resource localization untuk English | Spesifikasi membolehkan English awal; pilih sebelum desain detail |
| D10 | Chart dan penggunaan SaaS | Verifikasi lisensi engine, pilih alternatif kompatibel bila perlu | Anggaran dan distribusi menentukan paket yang dipasang |
| D11 | Lokasi frontend/Git | Sibling frontend repository, backend tetap di lokasi sekarang | Monorepo memerlukan rencana path/launcher yang disetujui |
| D12 | Hosting | Same-origin HTTPS, deployment diputuskan setelah rehearsal | Domain/subdomain berbeda memerlukan CORS/cookie dan proxy configuration tambahan |

Persetujuan awal paling penting mencakup D1–D4. D5–D12 dapat diselesaikan pada Phase 1 sebelum modul terkait dikodekan. Usulan ini belum menjadi asumsi operasional yang diaktifkan pada toko.

## Acceptance criteria yang mengikat

Isolation harus melindungi read/write/list/export/analytics/backup dan semua FK tenant. Duplicate request sukses mengembalikan receipt sama; UUID sama dengan payload berbeda ditolak. Stock/financial posting atomik dan serialisasi batch mencegah oversell. Contoh FIFO dan waste wajib tepat seperti [BUSINESS_RULES.md](BUSINESS_RULES.md). Histori sebelum cutover tidak dihitung ulang dengan metode baru. Current balance dan period metric selalu diberi label. Rilis memerlukan test dan approval yang tercatat.
