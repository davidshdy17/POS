# Aturan bisnis usulan POS V2

Status rancangan untuk ditinjau. Seluruh perhitungan otoritatif dilakukan Laravel.

## Representasi dan pembulatan

Rupiah disimpan sebagai integer. kg disimpan gram melalui scale 1000. Count units juga memakai scale 1000 untuk kompatibilitas, tetapi step wajib 1000. Sisir, tandan, bungkus atau box menjadi unit tersendiri dengan nama configurable. Billed unit pemasok bisa berbeda dari unit stok. Tidak ada konversi pcs-ke-kg universal, karena berat aktual setiap penerimaan berbeda.

Subtotal berat adalah round_half_up(actual_price × qty_minor / 1000) per baris. Total nota dan biaya acquisition dihitung exact. Alokasi diskon transaksi ke item menggunakan bobot subtotal setelah diskon item, floor terlebih dahulu, lalu sisa rupiah diberikan menurut remainder terbesar dengan item sequence sebagai tie-breaker. Semua net item revenue harus berjumlah sama dengan header. Diskon tidak boleh melampaui eligible subtotal. Simpan hasil alokasi dan harga aktual.

## Pembelian dan penerimaan

Draft boleh diedit, pending receipt menyimpan kesepakatan pemasok dan pembayaran yang terjadi. Stok bertambah hanya pada penerimaan terkonfirmasi dengan inventory quantity lebih dari nol. Transaksi receiving harus idempotent. Receipt parsial dan pengalokasian ulang biaya tambahan setelah penjualan perlu diputuskan sebelum implementasi.

| Metode | Billed quantity | Inventory diterima | Acquisition cost | Biaya inventory per unit |
|---|---|---|---:|---:|
| Weight | 30 kg × Rp8.000 | 30 kg | Rp240.000 | Rp8.000/kg |
| Piece ke kg | 50 pcs × Rp3.000 | 20 kg aktual | Rp150.000 | Rp7.500/kg |
| Borongan | Kesepakatan Rp500.000 | 80 kg aktual | Rp550.000 termasuk Rp50.000 transport | Rp6.875/kg |

Untuk produk count, stok memakai received count unit. Measured weight boleh disimpan sebagai informasi. Semua grade memakai produk/batch pool yang sama. Biaya langsung transport/panen dialokasikan ke item/batch dan diberi sumber dokumen. Biaya tersebut dikecualikan dari operating expense posting yang sama. Biaya umum yang tidak teratribusi dicatat sebagai expense.

## FIFO dan alokasi biaya exact

Usulan urutan batch adalah received_at lalu batch ID di dalam bisnis/produk. Penjualan mengalokasikan otomatis. Lock idempotency → transaksi asal bila ada → product IDs urut → batch IDs urut. Semua validasi, transaksi, allocation, batch balance, ledger, cache dan receipt commit bersama. Jika stok kurang, seluruh operasi rollback.

Biaya setiap konsumsi batch dihitung dari original batch total cost dan cumulative consumed quantity, dikurangi biaya yang sudah dialokasikan. Ini menjaga SUM allocation + remaining_cost = total_acquisition_cost. Konsumsi terakhir mengambil seluruh residu pembulatan. Biaya unit yang ditampilkan tidak dipakai untuk menghitung ulang nilai sisa.

Rumus cumulative tersebut berlaku untuk konsumsi yang terus berkurang tanpa restorasi. Retur/reversal wajib memulihkan biaya allocation asli dan mempertahankan invariant signed initial_cost + restored_cost − consumed_cost − supplier_return_cost = remaining_cost. Rumus cumulative awal tidak boleh diterapkan ulang pada net qty setelah retur karena dapat menghasilkan biaya negatif. Phase 1 harus mengunci rounding baseline baru untuk sisa setelah restorasi atau membuat layer restitusi dengan qty/cost asli. Uji retur parsial multi-batch dan penjualan ulang wajib lulus sebelum fitur retur diaktifkan.

Contoh wajib dari spesifikasi menghasilkan angka berikut.

| Tahap | Pendapatan | HPP / waste | Qty tersisa | Nilai tersisa |
|---|---:|---:|---:|---:|
| Batch A 10 kg @5.500 dan B 10 kg @8.000 | 0 | 0 | 20 kg | Rp135.000 |
| Jual 12 kg @10.000 | Rp120.000 | HPP Rp71.000 | 8 kg | Rp64.000 |
| Rusak 3 kg dari sisa B | 0 | Waste Rp24.000 | 5 kg | Rp40.000 |

Laba kotor penjualan Rp49.000 dan laba produk setelah waste Rp25.000. Contoh ini acceptance criteria yang akan diuji setelah implementasi, belum merupakan FIFO yang bekerja di aplikasi saat audit.

## Waste, opname dan pembalikan

Waste memakai historical cost batch yang dikonsumsi. Jika batch dikenali, pemilik dapat memilihnya. Jika tidak, usulkan FIFO dengan batch allocation yang disimpan. Alasan berupa spoiled/damaged/overripe/missing/other serta catatan. Stok usable yang belum laku tetap persediaan.

Opname memakai expected inventory revision, bukan qty saja, dan memerlukan alasan/actor. Penyesuaian positif wajib memiliki sumber biaya terverifikasi atau masuk daftar reconciliation exception sebelum bisa dijual. Kehilangan fisik dicatat satu kali sebagai waste/shrinkage atau adjustment loss. Jangan sekaligus mengurangi nilai melalui opname dan mencatat waste untuk qty yang sama.

Sale cancellation/return harus mereferensikan original item dan allocation. Refund revenue mengikuti net price dan diskon asli. HPP yang dipulihkan memakai cost asli. Batas qty, biaya dan refund menghitung gabungan seluruh retur dan cancellation sebelumnya terhadap allocation asal, sehingga satu unit tidak dapat dipulihkan atau dibayar kembali dua kali. Catat kondisi barang yang kembali sebagai sellable/quarantine/waste. Barang tidak layak yang dikembalikan memerlukan alur receipt dan waste sehingga nilai tidak dihitung dua kali. Kebijakan alokasi retur parsial atas beberapa batch perlu dikunci sebelum rilis.

Purchase cancellation draft tidak menyentuh stok. Penerimaan yang sudah posted hanya dapat dibalik dari batch yang masih cukup dan belum dipakai, atau melalui workflow penyelesaian terkontrol yang disetujui. Refund kas memiliki event tanggal sendiri. Completed transaction menggunakan reversal, dengan alasan dan jejak audit.

## Laporan dan analitik

Revenue = net item sales setelah diskon − revenue retur. COGS = biaya alokasi sold − cost restored dari retur. Gross profit = revenue − COGS. Product profit after waste = gross − product waste cost. Operating expenses dikecualikan dari product profit kecuali kelak ada allocation rule yang disetujui.

Net profit standar = gross − waste − operating expenses. Target ini perlu diperluas menjadi baris adjustment gain/loss eksplisit jika opname masih mengubah laba. Tampilkan net before adjustments dan adjustment gain/loss secara terpisah sampai pemilik menyetujui kebijakan akhir. Laba dan kas tidak dicampur. Payment events pada purchase, refund dan expense menentukan cashflow pada tanggal pembayarannya. Owner drawing memengaruhi kas/equity dan tidak dikurangkan sebagai expense.

Margin produk = profit_after_waste / revenue × 100%. Usulkan hasil null dengan label tidak tersedia ketika revenue nol atau negatif, terutama pada periode yang didominasi retur. Classifier profitable/break-even/unprofitable ditentukan sign exact profit_after_waste. Inventory value = SUM exact remaining batch costs. Average selling price = net revenue penjualan / sold qty, ditampilkan bersama definisi penanganan retur. Harga perolehan historis dari receipt snapshot, sedangkan histori WAC diberi label legacy.

Purchased quantity dan acquisition expenditure periode berasal dari receipt efektif pada periode itu. Cash purchase payments memakai tanggal pembayaran, termasuk deposit untuk barang yang belum diterima. Kedua metrik diberi label berbeda. Retur pada periode ini atas penjualan periode sebelumnya boleh membuat net revenue/net sold negatif. Tampilkan gross sold, return qty dan net sold secara terpisah, serta label periode didominasi retur tanpa memaksa angka net menjadi nol.

Untuk periode, opening qty dihitung dari ledger sebelum awal periode. Usulan available_for_sale = opening eligible qty + confirmed receipts + sellable customer returns + approved positive adjustments. Sell-through = net sold qty / available_for_sale dan waste rate = waste qty / available_for_sale. Denominator nol menghasilkan null. Supplier returns dan negative adjustments ditampilkan terpisah dan tidak diam-diam mengubah rumus denominator. Produk tidak dapat dibandingkan berdasarkan jumlah lintas kg/pcs tanpa pengelompokan unit. Kebijakan ini perlu disetujui.

Kuantitas/nilai current stock ditampilkan sebagai saldo saat request, terpisah dari qty/nilai closing stock periode. Grafik revenue/gross/net/waste/expense mengisi tanggal tanpa aktivitas dengan nol. Agregasi harian/mingguan/bulanan mengikuti timezone bisnis. Minggu usulan Senin–Minggu.

## Waktu dan histori

Tanggal operasional adalah business date, timestamps baru disimpan UTC dan ditampilkan menurut Asia/Jakarta atau timezone bisnis. Batas periode adalah start inclusive hingga next-period-start exclusive dalam timezone bisnis, lalu dikonversi UTC. Waktu lama yang naive perlu dipetakan dari Asia/Jakarta dengan bukti sebelum konversi. Urutan physical posting berbeda dari tanggal transaksi yang dimundurkan. Gunakan sequence/recorded_at dan larang backdating yang mengubah allocation periode terkunci tanpa proses koreksi.
