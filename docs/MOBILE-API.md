# REST API BuahPOS v1

Base URL: `http://IP-LAPTOP:8001/api/v1` atau HTTPS tunnel. JSON UTF-8, `Accept: application/json`, `Content-Type: application/json`. Setelah login, kirim `Authorization: Bearer TOKEN`. Tidak memakai cookie login web atau CSRF untuk mobile.

## Endpoint

| Metode / path | Kemampuan | Fungsi |
|---|---|---|
| GET /health | Publik, rate limit | Memeriksa server/database, protocol dan server_id |
| POST /login | Publik, 5/menit/IP | Token dan registrasi satu perangkat utama |
| POST /logout | Token mobile | Mencabut token saat ini |
| GET /products | products:read | Katalog terpaginasikan, 100/halaman, termasuk produk nonaktif |
| POST /sync/pull | sync:read | Snapshot katalog, konfirmasi UUID, receipt incremental dan biaya owner |
| POST /sales | sales:write | Menerima satu penjualan offline dengan idempotency |
| GET /sales?from=YYYY-MM-DD&to=YYYY-MM-DD | sales:read | Penjualan pusat, cashier hanya miliknya, 100/halaman |
| GET /reports/sales?from=...&to=... | reports:read + owner | Ringkasan laba/arus kas dari ReportService dan biaya periode |
| POST /inventory/purchases | inventory:write + owner | Pembelian tervalidasi menggunakan InventoryService |
| POST /inventory/waste | inventory:write + owner | Buah rusak menggunakan InventoryService |

API autentikasi dibatasi 120 permintaan/menit. Token hanya berlaku untuk perangkat utama yang aktif dan pemilik token. Masa berlaku 90 hari.

## Login

```json
{"email":"akun@toko.example","password":"kata-sandi","device_id":"00000000-0000-4000-8000-000000000001","device_name":"HP kasir utama"}
```

Respons: token, expires_at, server_id, device_id, user {id,name,role}, abilities. Device ID dibuat sekali dan disimpan lokal; jangan membuat ID baru setiap login. Perangkat kedua atau pemilik berbeda mendapat 409 `primary_device_conflict`. Password tidak disimpan mobile.

## Penjualan

```json
{
  "uuid":"00000000-0000-4000-8000-000000000002",
  "date":"2026-11-01",
  "payment":"cash",
  "discount":2500,
  "paid":50000,
  "party":null,
  "note":null,
  "items":[{"product_id":1,"qty":1250,"unit":"kg","price":30000}]
}
```

`qty=1250` berarti 1,25 kg atau 1,25 satuan; untuk pcs wajib kelipatan 1000. `price` adalah snapshot harga jual per kg/pcs yang dilihat kasir, bukan total yang dipercaya server. Server memeriksa harga/satuan terhadap katalog di bawah lock, menghitung setiap total baris, diskon, HPP dan pembayaran, lalu memperbarui stok dalam satu transaksi database. `total` dan `stock_qty` dari client dilarang.

Respons baru 201:

```json
{"server_id":"identitas-toko","status":"confirmed","receipt":{"cursor":1,"uuid":"00000000-0000-4000-8000-000000000002","transaction_id":1,"total":35000,"cost":25000,"payload":{"uuid":"...","date":"2026-11-01","payment":"cash","discount":2500,"paid":50000,"party":null,"note":null,"items":[{"product_id":1,"qty":1250,"unit":"kg","price":30000}]},"duplicate":false}}
```

UUID yang sama dengan payload/pemilik/perangkat yang sama mengembalikan 200 dan `duplicate=true`, meskipun harga/stok sudah berubah setelah transaksi pertama. Perubahan urutan item tidak mengubah hash, karena server mengurutkan berdasarkan product_id. UUID sama dengan isi berbeda ditolak; tidak menimpa transaksi sebelumnya. Receipt dan transaksi disimpan atomik, sehingga putus jaringan setelah commit aman untuk diulang.

## Pull dan cursor

```json
{"known_uuids":["00000000-0000-4000-8000-000000000002"],"receipt_cursor":0,"catalog_cursor":null}
```

Respons berisi server_id, protocol=1, server_time, catalog_cursor, products, acknowledged, receipts, receipt_cursor, has_more, expenses. `products=null` berarti fingerprint katalog sama; array kosong berarti katalog kosong. Fingerprint dihitung dari katalog lengkap, termasuk stok dan harga yang diubah lewat web. Ini MVP snapshot dengan deteksi perubahan, bukan stream delta per produk.

`acknowledged` mengonfirmasi UUID lokal yang belum tercermin pada snapshot. `receipts` memuat maksimum 200 receipt perangkat yang ID-nya melebihi cursor. Ulangi selama has_more=true. Semua data pada satu respons dibaca dalam transaksi/snapshot database konsisten. Katalog lengkap dikirim ketika berubah (belum dipaginasi untuk snapshot toko kecil); known_uuids maksimal 10000.

Di Flutter:

- `synced` berarti receipt sudah dikonfirmasi.
- `reflected` berarti receipt sudah tercakup dalam stok snapshot server lokal.
- Stok tersedia = stok snapshot pusat − jumlah semua penjualan lokal yang belum reflected, termasuk synced yang masih menunggu pull terakhir.
- Pull mengubah katalog, receipt dan status reflected secara atomik. Setelah respons POST hilang, pull dapat menemukan UUID tersebut dan mengonfirmasi tanpa membuat penjualan kedua.

## Error

| Status | Makna / tindakan |
|---|---|
| 401 | Token salah/kedaluwarsa; login lagi, jangan hapus antrean |
| 403 | Peran, kemampuan token atau perangkat tidak diizinkan |
| 409 price_or_unit_changed | Harga/satuan berubah; pemeriksaan pemilik |
| 409 stock_conflict | Stok pusat kurang; pemeriksaan pemilik |
| 409 product_unavailable | Produk hilang/nonaktif |
| 409 idempotency_conflict | UUID berbenturan atau isi berbeda; jangan ganti UUID otomatis |
| 409 primary_device_conflict | Perangkat utama sudah terdaftar |
| 422 | Validasi jumlah, pembayaran, diskon, tanggal atau format gagal; simpan transaksi sebagai bermasalah |
| 429 / 5xx / timeout | Coba ulang kemudian menggunakan UUID/payload yang sama |

Error konflik berisi `code`, `message`, `details`. Error validasi mengikuti Laravel (`message`, `errors`). Catatan ditampilkan di riwayat lokal; transaksi bermasalah tidak otomatis menjadi synced.

## Inventory owner

Pembelian menerima `request_key` UUID, date, party opsional, payment, note opsional, items [{product_id,quantity,price}]. `quantity` berupa unit desimal seperti "1.250", bukan qty per 1/1000 seperti kontrak sales. Endpoint ini untuk administrasi online, belum ada antrean pembelian offline pada Flutter.

Buah rusak menerima product_id, quantity desimal, date, note wajib. Endpoint ini tidak dipanggil otomatis ulang oleh Flutter karena belum memiliki UUID idempotency tersendiri. MVP mengirim penjualan saja dari antrean offline.
