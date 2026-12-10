# Rancangan deployment POS V2

Status perencanaan Phase 0. Tidak ada deployment atau perubahan layanan operasional yang dilakukan pada audit.

## Kondisi saat ini

POS berjalan lokal melalui Laragon PHP/MySQL dan launcher port 8001. Launcher memakai `.env.mobile`, bind `0.0.0.0`, dan dapat dijangkau HP melalui jaringan lokal atau ngrok. Profil `.env` SQLite masih ada untuk jalur lama. Port database dan port HTTP adalah layanan berbeda. Keberadaan launcher lokal tidak membuktikan konfigurasi produksi siap.

## Development setelah approval

Siapkan checkout terpisah dan DB `pos_v2_dev_*` dengan user khusus. Pakai fixture sanitized dan dummy secrets. Key aplikasi development dan identitas toko uji berbeda dari operasional agar Flutter produksi tidak tersambung keliru. Lock dependency dan SDK, sediakan perintah bootstrap khusus development yang mengecek nama database sebelum migrate. Existing composer setup belum memiliki guard tersebut.

## Hosting target

Usulkan same-origin HTTPS dengan static Blazor pada `/app/`, Laravel API/session/CSRF di origin yang sama. PHP worker dan MySQL melayani backend. Deployment Laravel memakai document root `public`, secrets di luar public source, app debug off dan encrypted secret management. Gunakan user DB dengan hak sesuai kebutuhan, backup terjadwal, storage private, serta proxy trust hanya kepada proxy yang benar-benar dipakai.

Atur cookie Secure/HttpOnly/SameSite, CORS allowlist bila development lintas origin, CSRF header dan browser credentials. Fallback SPA hanya menangani deep links Blazor. Health API terpisah dari readiness schema/queue/storage. Snapshot/build version dan costing epoch harus dapat diperiksa oleh operator. Pemilihan hosting, domain dan biaya belum diputuskan.

## Runbook calon release

1. Lulus CI backend, contract tests, frontend build, browser tests dan dependency security review pada versi yang dikunci.
2. Cadangkan DB dan konfigurasi identitas secara privat, verifikasi backup dengan restore ke target rehearsal, bandingkan transaksi/stock/receipt.
3. Sepakati downtime dan freezer seluruh writer termasuk mobile. Catat pending UUID terakhir dan siapa yang memeriksa fisik.
4. Jalankan migration expand/backfill yang telah direhearsal, rekonsiliasi tenant dan opening FIFO, deploy API/Blazor compatible.
5. Periksa login existing, membership, report periode lama, opening balance, basic sale test pada data uji, API v1 compatibility dan backup setelah migration.
6. Pemilik memberi persetujuan membuka kembali operasional. Pantau error/409, mismatch ledger dan idempotency. Catat cutoff/version agar laporan dapat dijelaskan.

Rollback mengikuti [MIGRATION_PLAN.md](MIGRATION_PLAN.md). Setelah transaksi baru diposting, rollback perlu rekonsiliasi event, bukan sekadar mengembalikan binary. Jangan menghapus legacy data/metode sampai retention, audit dan restore strategy diterima.

## Dokumen dan informasi privat

Git berisi source, migration, fixture sanitized, OpenAPI dan dokumen. Kredensial, `.env*` privat, database dump, `.posbackup`, private backup JSON/gzip, token, certificate private key dan user data tidak masuk commit. Git ignore saat ini melindungi profil aktif dan private storage. Review secret scanning dan aturan ignore untuk artefak baru sebelum commit release.
