# Desain database dan ERD usulan

Status proposal Phase 0. Diagram menggambarkan target, bukan migration yang sudah diterapkan.

## Struktur lama dan strategi reuse

`transactions` menggabungkan pembelian dan penjualan melalui `type`. `transaction_items` menyimpan snapshot nama, unit, grade, qty, harga, total dan cost. `stock_movements` adalah ledger produk, sedangkan saldo otoritatif sekarang berada pada `products.stock_qty/stock_value`. `settings` berkey global. Produk dan transaksi tidak memiliki bisnis pemilik.

| Tabel existing | Kolom domain utama | Hubungan/constraint aktual |
|---|---|---|
| products | sku, name, category string, unit string, price, stock_qty, stock_value, minimum_qty, active, minimum_sale_price | SKU unique global |
| product_grades | product_id, name, price, active | FK product, unique product/name |
| transactions | reference, request_key, type, date, party string, payment, subtotal, discount, total, paid, cost, note, user_id, cancelled_at/by/reason | reference dan request_key unique global; FK user dan cancelled_by |
| transaction_items | transaction_id, product_id, name, unit, qty, price, total, cost, grade_id/name, is_custom_price, price_override_reason, acquisition_cost | FK transaction/product/grade; snapshot nama dan harga |
| stock_movements | product_id, transaction_id nullable, type, qty, value, balance, date, note, user_id | FK product/transaction/user; qty/value signed |
| expenses | date, category string, description, amount, user_id | FK user; belum ada status reversal |
| settings | key, value | Primary key global string |
| mobile_devices | id UUID, user_id, name, primary_slot, enabled | FK user; primary_slot unique global |
| mobile_receipts | uuid, device_id, user_id, transaction_id, payload_hash, payload JSON | UUID dan transaction_id unique; FK device/user/transaction |
| users | name, email, password, remember_token, mobile_role | Email unique global; role berada langsung pada akun |

Mayoritas qty dan uang memakai unsigned BIGINT. Ledger qty/value signed BIGINT dan date bertipe DATE. Timestamps belum memiliki offset tersimpan. Indeks tanggal/type sudah ada secara terpisah untuk transaksi, date untuk expense/movement, dan indeks FK utama ada. Composite indeks tenant/product/date belum ada karena domain bisnis/batch belum tersedia. Metadata ini diverifikasi pada database operasional, tidak hanya dibaca dari migration.

Pertahankan ID transaksi, item, produk, user, device, receipt dan request UUID. Usulan awal mempertahankan `transactions` sebagai header posting keuangan dan `transaction_items` sebagai rincian posting. Pembelian draft/nota memakai `purchases/purchase_items` baru. Receipt pembelian menghasilkan posting `transactions.type=purchase` dan batch. Penjualan V2 tetap memakai `transactions.type=sale`, dengan nama model Eloquent `Sale` yang menambahkan scope type. Tabel `sales`/`sale_items` fisik terpisah belum diperlukan. Hal ini mengurangi remap FK dari receipt Flutter dan struk lama.

## ERD target

```mermaid
erDiagram
    USERS ||--o{ BUSINESS_USERS : joins
    BUSINESSES ||--o{ BUSINESS_USERS : has
    BUSINESS_USERS }o--|| ROLES : assigned
    BUSINESSES ||--o{ PRODUCTS : owns
    BUSINESSES ||--o{ CATEGORIES : owns
    BUSINESSES ||--o{ UNITS : configures
    CATEGORIES ||--o{ PRODUCTS : groups
    UNITS ||--o{ PRODUCTS : measures
    PRODUCTS ||--o{ PRODUCT_GRADES : prices
    BUSINESSES ||--o{ SUPPLIERS : owns
    SUPPLIERS o|--o{ PURCHASES : supplies
    PURCHASES ||--|{ PURCHASE_ITEMS : contains
    PRODUCTS ||--o{ PURCHASE_ITEMS : ordered
    PURCHASES ||--o{ PURCHASE_RECEIPTS : receives
    PURCHASE_RECEIPTS ||--|{ PURCHASE_RECEIPT_ITEMS : confirms
    PURCHASE_ITEMS ||--o{ PURCHASE_RECEIPT_ITEMS : received
    PURCHASES ||--o{ PURCHASE_COSTS : acquisition
    PURCHASE_RECEIPT_ITEMS ||--o{ INVENTORY_BATCHES : creates
    PRODUCTS ||--o{ INVENTORY_BATCHES : stocked
    BUSINESSES ||--o{ TRANSACTIONS : posts
    TRANSACTIONS ||--|{ TRANSACTION_ITEMS : contains
    PRODUCTS ||--o{ TRANSACTION_ITEMS : snapshots
    TRANSACTION_ITEMS ||--o{ BATCH_ALLOCATIONS : consumes_or_restores
    INVENTORY_BATCHES ||--o{ BATCH_ALLOCATIONS : allocated
    PRODUCTS ||--o{ STOCK_MOVEMENTS : ledger
    STOCK_MOVEMENTS ||--o{ BATCH_ALLOCATIONS : details
    BUSINESSES ||--o{ WASTE_RECORDS : records
    WASTE_RECORDS ||--|{ STOCK_MOVEMENTS : posts
    TRANSACTIONS ||--o{ REVERSALS : reversed_by
    TRANSACTIONS ||--o{ RETURNS : returned_from
    RETURNS ||--|{ RETURN_ITEMS : contains
    TRANSACTION_ITEMS ||--o{ RETURN_ITEMS : original
    RETURN_ITEMS ||--o{ BATCH_ALLOCATIONS : restores
    EXPENSE_CATEGORIES ||--o{ EXPENSES : categorizes
    BUSINESSES ||--o{ EXPENSES : owns
    BUSINESSES ||--o{ PAYMENTS : cash_events
    BUSINESSES ||--o{ AUDIT_LOGS : audits
    BUSINESSES ||--o{ BUSINESS_SETTINGS : configures
    BUSINESSES ||--o{ MOBILE_DEVICES : authorizes
    MOBILE_DEVICES ||--o{ MOBILE_RECEIPTS : acknowledges
    TRANSACTIONS ||--o| MOBILE_RECEIPTS : confirms

    BUSINESSES {
        bigint id PK
        string name
        string timezone
        string currency
        datetime fifo_cutover_at
    }
    BUSINESS_USERS {
        bigint business_id FK
        bigint user_id FK
        string role_code FK
        boolean active
    }
    UNITS {
        bigint id PK
        bigint business_id FK
        string code
        integer quantity_scale
        integer quantity_step
    }
    INVENTORY_BATCHES {
        bigint id PK
        bigint business_id FK
        bigint product_id FK
        bigint receipt_item_id FK
        bigint initial_qty
        bigint remaining_qty
        bigint total_acquisition_cost
        bigint remaining_cost
        datetime received_at
        date best_before
        string provenance
    }
    BATCH_ALLOCATIONS {
        bigint id PK
        bigint business_id FK
        bigint batch_id FK
        bigint transaction_item_id FK
        bigint stock_movement_id FK
        bigint original_allocation_id FK
        bigint quantity
        bigint cost
        string direction
    }
```

ERD memuat relasi domain utama. Semua tabel milik bisnis, termasuk child yang tidak menggambarkan garis langsung ke BUSINESSES, tetap memerlukan business_id dan pemeriksaan relasi lintas bisnis. Opening batch boleh memiliki receipt_item_id null dan wajib migration_run/provenance. Waste, adjustment, reversal dan return dapat menghasilkan allocation yang transaction_item_id-nya null. Payments memakai reference terkontrol ke posting/purchase/expense sesuai jenis, dengan validasi dan constraint yang diputuskan saat migration final.

## Field dan constraint penting

| Entitas | Perubahan minimum |
|---|---|
| businesses / business_users | Identitas, timezone/currency, owner membership unique business/user. Role owner/manager/cashier melalui kode role sederhana |
| products | business_id, category_id, unit_id, revision; simpan unit/harga lama agar kompatibel saat transisi |
| units | business_id/code unique, scale dan step. kg scale=1000 step=1; pcs/sisir/tandan scale=1000 step=1000 |
| purchases/items | status, supplier, billed_qty/unit, agreed_amount, actual receipt terpisah. Metode weight/piece/bulk adalah metadata cara beli, bukan unit stok |
| purchase_receipts/items | tanggal terima, qty inventory aktual, optional measured_weight_grams/piece_count, UUID receipt, penerimaan parsial jika disetujui |
| purchase_costs | transport/harvest/other, jumlah utuh, alokasi per item yang jumlahnya tepat sama dengan biaya header |
| inventory_batches | qty/nilai awal dan sisa exact, receive order, unit snapshot, provenance, best_before/status. Sisa cost sebagai representasi nilai exact per batch |
| transactions/items | business_id, costing_method/epoch, discount allocation, net revenue snapshot, original reference untuk reversal, unit snapshot |
| stock_movements | Tambah business_id, recorded_at, posting sequence, reason/source. Pertahankan baris lama dengan metode legacy |
| batch_allocations | Hubungkan qty/cost ke movement dan item penjualan/retur. Unique source/operation mencegah alokasi ulang pada retry |
| waste_records | product, controlled reason, effective date, catatan dan batch opsional, sumber ledger |
| expenses | business/category, status/reversal, UUID dan linkage acquisition-cost bila ada. Catatan owner withdrawal memakai cash event terpisah |
| business_settings | Unique business_id/key, secret encrypted sesuai kebutuhan |
| audit_logs | business, actor, action, resource, operation UUID, timestamp, perubahan yang disaring dari secret |
| mobile_devices/receipts | business scope dan unique primary per business, identitas lama dipertahankan |

Gunakan BIGINT rupiah utuh dan BIGINT minor quantity untuk mempertahankan kontrak lama. Nilai biaya per unit adalah hasil bagi untuk tampilan atau decimal fixed precision tambahan. Total acquisition cost dan remaining cost tetap sumber pembulatan. Jangan menilai batch dengan rounded display unit cost.

Semua resource memiliki unique `(business_id, id)` jika diperlukan sebagai target composite FK. Child memakai `(business_id, product_id)` atau `(business_id, transaction_id)` ke induknya. SKU menjadi unique `(business_id, sku)`, grade `(business_id, product_id, name)`. Membership unique `(business_id,user_id)`. Operation UUID unique dalam business/operation scope, dengan payload hash. Global unique legacy UUID tetap dijaga selama adapter v1 dipakai. Primary device constraint berubah dari satu slot global menjadi satu slot per bisnis.

Indeks utama mencakup batches `(business_id,product_id,status,received_at,id)`, transactions `(business_id,type,date,id)`, movements `(business_id,product_id,date,id)`, expenses `(business_id,date,id)`, allocations `(business_id,transaction_item_id,batch_id)`, dan receipt `(business_id,device_id,id)`. Verifikasi EXPLAIN dengan ukuran data representatif sebelum menambah indeks berlebih.

## Saldo tunggal

Sesudah cutover FIFO, ketersediaan qty dan nilai berasal dari SUM remaining batches eligible. `products.stock_qty/stock_value` dapat menjadi cache yang diupdate dalam transaksi DB yang sama untuk adapter lama. Service tidak boleh menjual berdasarkan cache yang berbeda dari batch. Rekonsiliasi batch/ledger/cache menjadi invariant wajib. Histori WAC tetap snapshot terpisah menurut costing epoch.

Rencana tambah kolom nullable → backfill terverifikasi → composite constraint → NOT NULL dijelaskan di [MIGRATION_PLAN.md](MIGRATION_PLAN.md). Penghapusan tabel/kolom lama bukan bagian dari tahap awal.
