# API existing dan kontrak target

Status audit dan rancangan, bukan spesifikasi endpoint yang seluruhnya sudah tersedia. Kontrak v1 lengkap yang sudah ada tetap di [MOBILE-API.md](MOBILE-API.md). OpenAPI implementable beserta contoh error akan dibuat dan diuji pada Phase 1, lalu dikembangkan bersama setiap modul.

## Endpoint yang tersedia

| Method/path | Auth dan fungsi |
|---|---|
| GET /api/v1/health | Publik, status koneksi dan server identity |
| POST /api/v1/login | Email/password/device, rate limit 5/menit |
| POST /api/v1/logout | Bearer mobile, mencabut token |
| GET /api/v1/products | Katalog paginated, termasuk active/stock/grade |
| POST /api/v1/sync/pull | Katalog/receipt/acknowledged/expense snapshot |
| POST /api/v1/sales | Payload UUID, qty minor, harga expected/custom, idempotency |
| GET /api/v1/sales | Laporan daftar sales, scope user cashier |
| GET /api/v1/reports/sales | Owner summary dan expenses |
| POST /api/v1/inventory/purchases | Owner, langsung menambah stok |
| POST /api/v1/inventory/waste | Owner, stok keluar; belum ada idempotency operation |

API v1 dijaga middleware `auth:sanctum`, `mobile.token`, abilities dan throttling. Cookie login browser saat ini berada di route web Blade dan bukan endpoint SPA yang lengkap. Respons error validasi menggunakan pola Laravel, SyncConflict 409 memiliki code/message/details. Struktur sukses bervariasi menurut endpoint. Karena itu menambahkan cookie-auth web memerlukan kontrak baru yang jelas.

## Proposal API v2

| Kelompok | Endpoint usulan | Perilaku utama |
|---|---|---|
| Session | POST auth/register, POST auth/login, POST auth/logout, GET/PATCH auth/me | Cookie session, CSRF, registration atomik, profile |
| Business | GET/PATCH business | Bisnis dari membership session |
| Catalog | GET/POST products, GET/PATCH products/{id}, POST products/{id}/archive; CRUD categories/units/suppliers; product grades | Scoped policy dan unit immutable setelah posting |
| Purchasing | GET/POST purchases, GET/PATCH purchases/{id}, POST purchases/{id}/receive, POST purchases/{id}/cancel | Draft/pending/received, biaya terurai dan actual qty |
| Sales | GET/POST sales, GET sales/{id}, POST sales/{id}/cancel, POST sales/{id}/returns | Net item total, FIFO, audited reversal |
| Inventory | GET inventory, inventory/batches, inventory/movements, POST inventory/adjustments | Balance derived from batches, stock revision |
| Waste | GET/POST waste | Reason, batch opsional dan exact loss |
| Expenses | GET/POST expenses, PATCH expenses/{id}, POST expenses/{id}/reverse | Audit correction dan cash event |
| Analytics | GET analytics/dashboard, analytics/products, analytics/products/{id}, analytics/revenue-trend, analytics/profit-trend | Date/aggregation/sort, current vs period explicit |

Semua path kelompok target memakai prefix `/api/v2/`. Single `business` dipakai awal agar scope tidak berasal dari body. Jika business selector kelak ditambah, middleware memastikan membership aktif. Resource dari bisnis lain diberi 404 atau 403 sesuai kebijakan konsisten, tanpa mengungkap atributnya.

## Kontrak data dan idempotency

Untuk v2, usulkan money dan qty minor ditransmisikan sebagai string digit desimal agar konsumen JSON/JavaScript tidak kehilangan presisi BIGINT. DTO C# mengonversinya ke `long` tervalidasi. Persentase/average display bisa berupa decimal string dengan scale jelas. Ini tidak mengubah tipe integer v1 yang sudah digunakan Flutter. Semua total, COGS, stock delta dan refund final dihitung ulang Laravel.

Mutation posted menerima operation UUID atau header Idempotency-Key yang disimpan per business dan operation dengan canonical payload hash. Retry identik mengembalikan hasil lama. UUID sama dengan payload berbeda menghasilkan 409. Resource edit menerima expected revision. Business ID/user/role/stock_value dan total server tidak dapat ditetapkan bebas oleh client.

GET list memakai page/per_page (usulan maksimum 100), q, allowlisted sort, status/category dan filter tanggal. Arah sorting eksplisit. Analytics memakai from/to business dates dan interval day/week/month. Response metadata memuat timezone, costing epoch/method, formula version, period boundaries, generated_at, serta current_stock_as_of. Nol aktivitas tetap menghasilkan titik nol, sedangkan rasio tanpa denominator menghasilkan null.

Sukses satu resource menggunakan data dan meta. List menggunakan data, links dan meta. Error memuat message, code, errors per field, dan request_id tanpa secret. Status utama 200/201 untuk sukses, 401 unauthenticated, 403 policy, 404 resource tak tersedia, 409 revision/idempotency/stock conflict, 419 CSRF/session, 422 validasi dan 429 throttle. Blazor menangani 419 dengan refresh session/CSRF, tanpa mengulang POST secara buta.

## Penerimaan kontrak

OpenAPI pada Phase 1 harus membedakan endpoints implemented vs planned, mendefinisikan cookie/CSRF security serta bearer adapter, schema DTO, query allowlist, pagination dan contoh validasi. Contract test mencakup request C# yang benar-benar dijalankan pada browser. Health hijau saja tidak membuktikan migration/tenant/FIFO siap. API v1 regression wajib lulus termasuk UUID lama, old catalogue shape dan JSON MySQL canonicalization.
