<?php

namespace App\Services;

use App\Exceptions\SyncConflict;
use App\Support\Pos;
use App\Support\Store;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    public function transact(array $data, int $userId): int
    {
        return DB::transaction(function () use ($data, $userId) {
            $existing = Store::table('transactions')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                if ((int) $existing->user_id !== $userId || $existing->type !== $data['type'] || ($data['source'] ?? '') === 'mobile') {
                    throw new SyncConflict('idempotency_conflict', 'UUID sudah dipakai oleh transaksi lain.');
                }

                return $existing->id;
            }
            $sale = $data['type'] === 'sale';
            $mobile = ($data['source'] ?? '') === 'mobile';
            if ($sale && $mobile && array_filter($data['items'], fn (array $item) => isset($item['custom_price']))) {
                $role = DB::table('users')->where('id', $userId)->sharedLock()->value('mobile_role');
                abort_unless($role === 'owner', 403, 'Harga custom dari perangkat mobile hanya dapat digunakan pemilik.');
            }
            // Stable lock order and a conditional write protect stock from concurrent checkout.
            $ids = array_unique(array_column($data['items'], 'product_id'));
            $products = Store::table('products')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lines = $this->prepareLines($data['items'], $products, $sale, $mobile);
            $subtotal = array_sum(array_column($lines, 'total'));
            $cost = array_sum(array_column($lines, 'cost'));
            if (! is_int($subtotal) || ! is_int($cost)) {
                throw ValidationException::withMessages(['items' => 'Nilai transaksi melebihi batas penyimpanan.']);
            }
            $discount = $sale ? (int) ($data['discount'] ?? 0) : 0;
            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['discount' => 'Diskon tidak boleh melebihi subtotal.']);
            }
            $total = $subtotal - $discount;
            $paid = ! $sale || $data['payment'] !== 'cash' ? $total : (int) ($data['paid'] ?? 0);
            if ($paid < $total) {
                throw ValidationException::withMessages(['paid' => 'Uang diterima belum mencukupi total belanja.']);
            }
            $id = Store::table('transactions')->insertGetId([
                'reference' => (string) Str::uuid(), 'request_key' => $data['request_key'],
                'type' => $data['type'], 'date' => $data['date'], 'party' => $data['party'] ?? null,
                'payment' => $data['payment'], 'subtotal' => $subtotal, 'discount' => $discount,
                'total' => $total, 'paid' => $paid, 'cost' => $cost, 'note' => $data['note'] ?? null,
                'user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $sign = $sale ? -1 : 1;
            foreach ($lines as $line) {
                $p = $products->get($line['productId']);
                $qtyChange = $sign * $line['qty'];
                $valueChange = $sign * $line['cost'];
                $this->change($p, $qtyChange, $valueChange);
                $p->stock_qty += $qtyChange;
                $p->stock_value += $valueChange;
                Store::table('transaction_items')->insert([
                    'transaction_id' => $id, 'product_id' => $p->id, 'name' => $p->name,
                    'unit' => $p->unit, 'qty' => $line['qty'], 'price' => $line['price'],
                    'total' => $line['total'], 'cost' => $line['cost'], 'created_at' => now(), 'updated_at' => now(),
                ] + $line['metadata']);
                $this->movement($p->id, $id, $data['type'], $qtyChange, $valueChange, $p->stock_qty,
                    $data['date'], $data['note'] ?? null, $userId);
            }

            return $id;
        }, 3);
    }

    private function prepareLines(array $items, Collection $products, bool $sale, bool $mobile): array
    {
        $gradeIds = $sale ? array_unique(array_filter(array_column($items, 'grade_id'))) : [];
        $usesFlexiblePricing = $gradeIds || array_filter($items, fn (array $item): bool => isset($item[$sale ? 'custom_price' : 'acquisition_cost']));
        if ($usesFlexiblePricing && ! DB::getSchemaBuilder()->hasColumn('transaction_items', 'acquisition_cost')) {
            throw ValidationException::withMessages(['items' => 'Grade, harga custom, dan biaya borongan belum diaktifkan. Jalankan migration tambahan terlebih dahulu.']);
        }
        $grades = $gradeIds ? Store::table('product_grades')->whereIn('id', $gradeIds)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id') : collect();
        $seen = [];
        $usedQuantity = [];
        $usedCost = [];
        $lines = [];

        foreach ($items as $index => $item) {
            $productId = (int) $item['product_id'];
            $product = $products->get($productId);
            if (! $product || ! $product->active) {
                if ($mobile) {
                    throw new SyncConflict('product_unavailable', 'Produk tidak lagi tersedia.', ['product_id' => $productId]);
                }
                throw ValidationException::withMessages(['items' => 'Produk tidak tersedia.']);
            }

            $qty = Pos::quantity($item['quantity'], $product->unit);
            if ($qty <= 0) {
                throw ValidationException::withMessages(['items' => 'Jumlah barang harus lebih dari nol.']);
            }

            if ($sale) {
                $grade = $grades->get((int) ($item['grade_id'] ?? 0));
                [$price, $metadata] = $this->salePrice($item, $product, $grade, $index, $mobile);
                $key = $productId.':'.($grade->id ?? '').':'.(isset($item['custom_price']) ? $price : '');
                $total = Pos::ratio($price, $qty, 1000);
                $cumulativeQty = ($usedQuantity[$productId] ?? 0) + $qty;
                if ($cumulativeQty > (int) $product->stock_qty) {
                    if ($mobile) {
                        throw new SyncConflict('stock_conflict', 'Stok pusat '.$product->name.' tidak mencukupi.', [
                            'product_id' => $productId, 'available_qty' => (int) $product->stock_qty, 'requested_qty' => $cumulativeQty,
                        ]);
                    }
                    throw ValidationException::withMessages(['items' => 'Stok '.$product->name.' tidak cukup. Tersedia '.Pos::qty($product->stock_qty).' '.$product->unit.'.']);
                }

                // Round once at the combined quantity, then assign each line its share.
                $cumulativeCost = Pos::ratio((int) $product->stock_value, $cumulativeQty, (int) $product->stock_qty);
                $cost = $cumulativeCost - ($usedCost[$productId] ?? 0);
                $usedQuantity[$productId] = $cumulativeQty;
                $usedCost[$productId] = $cumulativeCost;
            } else {
                [$price, $total, $metadata] = $this->purchasePrice($item, $qty, $index);
                $key = (string) $productId;
                $cost = $total;
            }

            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['items' => 'Gabungkan jumlah barang dengan grade dan harga yang sama menjadi satu baris.']);
            }
            $seen[$key] = true;
            $lines[] = compact('productId', 'qty', 'price', 'total', 'cost', 'metadata');
        }

        return $lines;
    }

    private function salePrice(array $item, object $product, ?object $grade, int|string $index, bool $mobile): array
    {
        if (isset($item['grade_id']) && (! $grade || ! $grade->active || (int) $grade->product_id !== (int) $product->id)) {
            if ($mobile) {
                throw new SyncConflict('grade_unavailable', 'Grade tidak lagi tersedia untuk '.$product->name.'.', [
                    'product_id' => (int) $product->id, 'grade_id' => (int) $item['grade_id'],
                ]);
            }
            throw ValidationException::withMessages(["items.{$index}.grade_id" => 'Grade tidak tersedia untuk produk ini.']);
        }

        $default = (int) ($grade->price ?? $product->price);
        $custom = isset($item['custom_price']);
        $priceChanged = ! $custom && ($mobile || isset($item['expected_price'])) && (int) ($item['expected_price'] ?? 0) !== $default;
        if ($mobile && (($item['expected_unit'] ?? null) !== $product->unit || $priceChanged)) {
            $details = ['product_id' => (int) $product->id, 'current_price' => $default, 'current_unit' => $product->unit];
            if ($grade) {
                $details['grade_id'] = (int) $grade->id;
            }
            throw new SyncConflict('price_or_unit_changed', 'Harga atau satuan '.$product->name.' berubah sejak katalog diunduh.', $details);
        }
        if ($priceChanged) {
            throw ValidationException::withMessages(['items' => 'Harga '.$product->name.' telah berubah. Muat ulang halaman dan periksa harga terbaru.']);
        }

        $metadata = $grade ? ['grade_id' => $grade->id, 'grade_name' => $grade->name] : [];
        if (! $custom) {
            return [$default, $metadata];
        }

        $price = $this->validatePrice($item['custom_price'], 100_000_000, "items.{$index}.custom_price");
        $reason = trim($item['price_override_reason'] ?? '');
        if ($price < (int) ($product->minimum_sale_price ?? 0) && mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(["items.{$index}.price_override_reason" => 'Isi alasan minimal 5 karakter untuk harga di bawah batas produk.']);
        }
        if (mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(["items.{$index}.price_override_reason" => 'Alasan harga maksimal 500 karakter.']);
        }

        return [$price, $metadata + ['is_custom_price' => true, 'price_override_reason' => $reason === '' ? null : $reason]];
    }

    private function purchasePrice(array $item, int $qty, int|string $index): array
    {
        if (isset($item['acquisition_cost'])) {
            if (isset($item['price'])) {
                throw ValidationException::withMessages(["items.{$index}.acquisition_cost" => 'Pilih biaya total atau harga satuan untuk satu baris pembelian.']);
            }
            $total = $this->validatePrice($item['acquisition_cost'], 1_000_000_000_000_000, "items.{$index}.acquisition_cost");

            return [Pos::ratio($total, 1000, $qty), $total, ['acquisition_cost' => $total]];
        }

        $price = $this->validatePrice($item['price'] ?? null, 100_000_000, "items.{$index}.price");

        return [$price, Pos::ratio($price, $qty, 1000), []];
    }

    private function validatePrice(mixed $value, int $maximum, string $field): int
    {
        $price = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maximum]]) : false;
        if ($price === false) {
            throw ValidationException::withMessages([$field => 'Harga harus dalam rupiah bulat dan berada dalam batas yang diperbolehkan.']);
        }

        return $price;
    }

    public function cancelPurchase(int $id, string $reason, int $userId): bool
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['cancellation_reason' => 'Isi alasan pembatalan antara 5 dan 500 karakter.']);
        }
        if (! DB::getSchemaBuilder()->hasColumn('transactions', 'cancelled_at')) {
            throw ValidationException::withMessages(['cancellation' => 'Fitur pembatalan belum diaktifkan. Jalankan migration tambahan terlebih dahulu.']);
        }

        return DB::transaction(function () use ($id, $reason, $userId) {
            $purchase = Store::table('transactions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($purchase && $purchase->type === 'purchase', 404);
            if ($purchase->cancelled_at !== null) {
                return false;
            }

            $items = Store::table('transaction_items')->where('transaction_id', $id)->orderBy('product_id')->get();
            if ($items->isEmpty() || $items->pluck('product_id')->unique()->count() !== $items->count()) {
                throw ValidationException::withMessages(['cancellation' => 'Rincian pembelian tidak valid. Periksa data sebelum membatalkan.']);
            }
            $products = Store::table('products')->whereIn('id', $items->pluck('product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $movements = Store::table('stock_movements')->where('transaction_id', $id)->where('type', 'purchase')->get()->keyBy('product_id');

            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $movement = $movements->get($item->product_id);
                if (! $product || ! $movement || $item->unit !== $product->unit || (int) $item->qty <= 0
                    || (int) $movement->qty !== (int) $item->qty || (int) $movement->value !== (int) $item->cost) {
                    throw ValidationException::withMessages(['cancellation' => 'Mutasi dan rincian pembelian tidak sesuai. Periksa data sebelum membatalkan.']);
                }
                $laterDependentMovement = Store::table('stock_movements')->where('product_id', $item->product_id)
                    ->where('id', '>', $movement->id)->where('type', '!=', 'purchase_cancel')
                    ->where(fn ($query) => $query->where('qty', '<', 0)->orWhere(fn ($query) => $query->where('type', 'adjustment')->where('qty', '>', 0)))
                    ->lockForUpdate()->first(['id']);
                if ($laterDependentMovement) {
                    throw ValidationException::withMessages(['cancellation' => 'Pembelian '.$product->name.' tidak dapat dibatalkan karena stok sudah terjual, berkurang, atau disesuaikan setelahnya. HPP yang sudah tercatat harus tetap terjaga.']);
                }
                if ((int) $product->stock_qty < (int) $item->qty || (int) $product->stock_value < (int) $item->cost) {
                    throw ValidationException::withMessages(['cancellation' => 'Stok atau nilai persediaan '.$product->name.' tidak mencukupi untuk pembatalan.']);
                }
            }

            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $this->change($product, -(int) $item->qty, -(int) $item->cost);
                $this->movement($product->id, $id, 'purchase_cancel', -(int) $item->qty, -(int) $item->cost,
                    (int) $product->stock_qty - (int) $item->qty, today()->toDateString(),
                    'Pembatalan PB-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT).': '.$reason, $userId);
            }
            Store::table('transactions')->where('id', $id)->update([
                'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancellation_reason' => $reason, 'updated_at' => now(),
            ]);

            return true;
        }, 3);
    }

    public function removeEmptyProduct(int $productId): bool
    {
        return DB::transaction(function () use ($productId) {
            $product = $this->lockProduct($productId);
            if ((int) $product->stock_qty !== 0 || (int) $product->stock_value !== 0) {
                throw ValidationException::withMessages(['product' => 'Produk hanya bisa dikeluarkan dari daftar jika jumlah dan nilai stok sudah nol.']);
            }

            $hasHistory = Store::table('transaction_items')->where('product_id', $productId)->exists()
                || Store::table('stock_movements')->where('product_id', $productId)->exists();
            $products = Store::table('products')->where('id', $productId);
            if ($hasHistory) {
                $products->update(['active' => false, 'updated_at' => now()]);

                return true;
            }

            if (DB::getSchemaBuilder()->hasTable('product_grades')) {
                Store::table('product_grades')->where('product_id', $productId)->delete();
            }
            $products->delete();

            return false;
        }, 3);
    }

    public function waste(array $data, int $userId): void
    {
        $this->removeStock($data, $userId, 'waste');
    }

    public function shrinkage(array $data, int $userId): void
    {
        $this->removeStock($data, $userId, 'shrinkage');
    }

    public function adjustStock(array $data, int $userId): int
    {
        $note = $this->requireStockReason($data['note'] ?? '');

        return DB::transaction(function () use ($data, $userId, $note) {
            $product = $this->lockProduct((int) $data['product_id']);
            if ((int) $data['expected_stock_qty'] !== (int) $product->stock_qty) {
                throw ValidationException::withMessages(['expected_stock_qty' => 'Stok tercatat telah berubah. Muat ulang halaman dan hitung stok fisik kembali.']);
            }

            $physical = Pos::quantity($data['quantity'], $product->unit);
            $delta = $physical - (int) $product->stock_qty;
            $value = $product->stock_qty > 0
                ? ($delta < 0 ? -1 : 1) * Pos::ratio((int) $product->stock_value, abs($delta), (int) $product->stock_qty) : 0;

            if ($delta !== 0) {
                $this->change($product, $delta, $value);
            }
            $this->movement($product->id, null, 'adjustment', $delta, $value, $physical, $data['date'], $note, $userId);

            return $delta;
        }, 3);
    }

    private function removeStock(array $data, int $userId, string $type): void
    {
        $note = $this->requireStockReason($data['note'] ?? '');

        DB::transaction(function () use ($data, $userId, $type, $note) {
            $p = $this->lockProduct((int) $data['product_id']);
            $qty = Pos::quantity($data['quantity'], $p->unit);
            if ($qty <= 0 || $qty > $p->stock_qty) {
                throw ValidationException::withMessages(['quantity' => 'Jumlah harus lebih dari nol dan tidak melebihi stok.']);
            }
            $value = Pos::ratio((int) $p->stock_value, $qty, (int) $p->stock_qty);
            $this->change($p, -$qty, -$value);
            $this->movement($p->id, null, $type, -$qty, -$value, $p->stock_qty - $qty, $data['date'], $note, $userId);
        }, 3);
    }

    private function requireStockReason(string $note): string
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 500) {
            throw ValidationException::withMessages(['note' => 'Isi alasan perubahan stok, maksimal 500 karakter.']);
        }

        return $note;
    }

    private function lockProduct(int $id): object
    {
        $product = Store::table('products')->where('id', $id)->lockForUpdate()->first();
        if (! $product) {
            throw ValidationException::withMessages(['product_id' => 'Produk tidak tersedia.']);
        }

        return $product;
    }

    private function change(object $p, int $qty, int $value): void
    {
        if ($qty > PHP_INT_MAX - (int) $p->stock_qty || $value > PHP_INT_MAX - (int) $p->stock_value) {
            throw ValidationException::withMessages(['items' => 'Jumlah atau nilai persediaan melebihi batas penyimpanan.']);
        }
        $updated = Store::table('products')->where('id', $p->id)->where('stock_qty', $p->stock_qty)
            ->where('stock_value', $p->stock_value)->update([
                'stock_qty' => $p->stock_qty + $qty, 'stock_value' => $p->stock_value + $value, 'updated_at' => now(),
            ]);
        if (! $updated) {
            throw ValidationException::withMessages(['items' => 'Stok baru saja berubah. Muat ulang halaman dan coba lagi.']);
        }
    }

    private function movement(int $product, ?int $transaction, string $type, int $qty, int $value, int $balance, string $date, ?string $note, int $user): void
    {
        Store::table('stock_movements')->insert([
            'product_id' => $product, 'transaction_id' => $transaction, 'type' => $type, 'qty' => $qty,
            'value' => $value, 'balance' => $balance, 'date' => $date, 'note' => $note, 'user_id' => $user,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
