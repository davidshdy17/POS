# Rencana migrasi dan rollback

Status proposal. Tidak ada migration V2 atau database development baru yang dibuat pada Phase 0.

## Tahap persiapan

1. Review perubahan lokal existing yang belum dikomit. Tentukan baseline Git berisi fitur yang benar-benar dipakai, pisahkan secrets/backup dan simpan manifest SHA sumber. Buat development checkout dan DB baru berawalan `pos_v2_dev_` dengan akun terbatas. Gunakan fixture sanitized, bukan copy profil operasional.
2. Siapkan backup terverifikasi untuk kebutuhan rehearsal yang memang disetujui. Backup/restore production memiliki jendela kerja tersendiri. Jangan memakai `composer setup` atau `pos:restore` existing pada target aktif tanpa rencana karena keduanya mempunyai efek schema/data.
3. Rekam baseline schema, migration versions, counts, hash kolom lama, SUM transaksi/HPP/diskon/waste/expense, qty/nilai per produk, dan seluruh UUID/hash/cursor receipt. Periksa FKs, orphan, stok negatif, saldo bernilai nol dan selisih ledger. Audit snapshot 25 November memiliki nol selisih internal, tetapi saldo fisik tetap perlu dihitung pemilik.

## Expand dan business backfill

Tambah businesses/membership/unit/category/supplier dan kolom business_id nullable dengan migration baru. Pemetaan semua record lama dibuat eksplisit ke bisnis toko existing, bukan membuat bisnis baru tiap baris user. Data settings dan secret mapping ikut ditinjau. User tetap global, membership owner menunjuk bisnis lama. Unique SKU global menjadi per bisnis setelah scope dan constraint tervalidasi.

Backfill dilakukan idempotent dengan migration-run marker dalam chunk, diverifikasi, baru NOT NULL dan composite FK diaktifkan. Existing device UUID, user ID, transactions/request UUID, receipt ID/payload/hash dan store identity tetap dipetakan konsisten. Jangan menghitung ulang payload hash dengan tambahan business_id pada receipt lama. Token baru bisa membawa konteks bisnis; token lama harus punya mapping yang terverifikasi.

Backfill business_id saja belum mengisolasi akses. Sebelum bisnis kedua diaktifkan, seluruh query v1 katalog, expense, sale, report dan inventory harus memakai business context dari device/membership yang dipetakan. Pengujian mencakup adapter lama dan endpoint V2.

## Penentuan saldo awal FIFO

Pada cutoff yang disepakati, rekonsiliasi fisik, ledger dan cache. Untuk lot yang memiliki bukti umur/biaya/sisa qty, buat opening batch eksplisit yang jumlahnya sama dengan saldo terverifikasi. Untuk stok campuran tanpa identitas lot, buat satu batch `legacy_weighted_average_opening` per produk pada cutoff dengan qty dan nilai WAC exact. Label provenance dan sumber persetujuan. Biaya historis yang hilang menjadi exception untuk diselesaikan dengan bukti, bukan harga perkiraan.

Simpan costing epoch legacy WAC dan FIFO baru. Historical transaction cost tidak ditulis ulang. Rentang laporan yang melintasi cutoff menjelaskan perbedaan metode. Jangan menampilkan hasil replay hipotetis seolah laba historis aktual.

## Transisi writer

Rehearsal memverifikasi satu service inventory yang menjadi writer seluruh jalur web/mobile. Sesudah cutover, SUM batch menjadi authority dan product totals hanya cache terverifikasi. Seluruh purchase receive, sale, waste, return, reversal dan opname menggunakan allocation/ledger baru. Adapter v1 tidak boleh terus mengurangi pool WAC di belakang layanan FIFO.

Selama jendela cutover, hentikan posting web dan sinkronisasi. Pemilik membackup HP, mendata pending/conflict UUID dan menuntaskan antrean yang bisa diposting sebelum cutoff. Pending yang tetap tersisa harus memiliki penanganan tertulis sebelum membuka toko kembali. Pilihan awal menunggu antrean kosong. Transaksi offline sebelum cutoff yang datang terlambat tidak boleh diam-diam diberi HPP historis FIFO yang belum ada.

Migrasikan timestamps dengan aturan yang mengakui naive Asia/Jakarta lama. Pertahankan business date serta original recorded timestamp. Backdated sale/receipt melewati cutoff/periode tutup perlu proses manual yang diaudit.

## Verifikasi dan persetujuan go-live

- Hash semua kolom historis yang seharusnya identik cocok. Hanya metadata tenant/costing baru yang ditambah.
- Item totals dan allocation reconcile ke header. Qty/nilai batch reconcile ke ledger/cache. Konservasi cost, diskon, refund dan biaya acquisition tepat hingga rupiah terakhir.
- Tenant negative tests, UUID retry/lost response dan concurrent sales pada MySQL lulus.
- Legacy receipt/status dan laporan WAC menghasilkan nilai sama dengan baseline. Laporan pascacutoff memakai FIFO dan contoh acceptance lulus.
- Owner memeriksa fisik, stok terlaris, transaksi terakhir, backup dan rollback drill, kemudian memberi persetujuan deployment.

## Rollback

Sebelum ada posting V2, rollback dapat memilih aplikasi lama dan snapshot sebelum cutover yang telah diuji, dengan writer tetap dihentikan. Migration additive tidak perlu langsung dihapus. `down()` yang menjatuhkan tabel baru bukan rollback data operasional.

Setelah ada posting FIFO, restore snapshot lama akan menghilangkan transaksi dan receipt baru. Gunakan forward fix atau rekonsiliasi event/alokasi yang disetujui dan diuji. Code rollback saja tidak memulihkan stock balance/metode biaya. Semua device cursors dan UUID yang sudah diacknowledge harus ikut dipertanggungjawabkan. Tetapkan siapa yang menyetujui, batas downtime dan kriteria penghentian saat Phase 1.
