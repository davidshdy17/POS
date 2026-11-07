<?php

namespace App\Services;

use App\Exceptions\SyncConflict;
use App\Support\Pos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    public function transact(array $data, int $userId): int
    {
        return DB::transaction(function () use ($data, $userId) {
            $existing = DB::table('transactions')->where('request_key', $data['request_key'])->first();
            if ($existing) {
                if ((int) $existing->user_id !== $userId || $existing->type !== $data['type'] || ($data['source'] ?? '') === 'mobile') {
                    throw new SyncConflict('idempotency_conflict', 'UUID sudah dipakai oleh transaksi lain.');
                }

                return $existing->id;
            }
            $lines = [];
            $subtotal = 0;
            $cost = 0;
            $ids = array_column($data['items'], 'product_id');
            if (count(array_unique($ids)) !== count($ids)) {
                throw ValidationException::withMessages(['items' => 'Gabungkan jumlah barang yang sama menjadi satu baris.']);
            }
            // Stable lock order and a conditional write protect stock from concurrent checkout.
            $products = DB::table('products')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($data['items'] as $line) {
                $product = $products->get($line['product_id']);
                if (! $product || ! $product->active) {
                    if (($data['source'] ?? '') === 'mobile') {
                        throw new SyncConflict('product_unavailable', 'Produk tidak lagi tersedia.', ['product_id' => $line['product_id']]);
                    }
                    throw ValidationException::withMessages(['items' => 'Produk tidak tersedia.']);
                }
                if (($data['source'] ?? '') === 'mobile' && ((int) $line['expected_price'] !== (int) $product->price || $line['expected_unit'] !== $product->unit)) {
                    throw new SyncConflict('price_or_unit_changed', 'Harga atau satuan '.$product->name.' berubah sejak katalog diunduh.', [
                        'product_id' => $product->id, 'current_price' => (int) $product->price, 'current_unit' => $product->unit,
                    ]);
                }
                $qty = Pos::quantity($line['quantity'], $product->unit);
                if ($qty <= 0) {
                    throw ValidationException::withMessages(['items' => 'Jumlah barang harus lebih dari nol.']);
                }
                $price = $data['type'] === 'sale' ? $product->price : (int) $line['price'];
                $total = Pos::ratio((int) $price, $qty, 1000);
                if ($data['type'] === 'sale' && $qty > $product->stock_qty) {
                    if (($data['source'] ?? '') === 'mobile') {
                        throw new SyncConflict('stock_conflict', 'Stok pusat '.$product->name.' tidak mencukupi.', [
                            'product_id' => $product->id, 'available_qty' => (int) $product->stock_qty, 'requested_qty' => $qty,
                        ]);
                    }
                    throw ValidationException::withMessages(['items' => 'Stok '.$product->name.' tidak cukup. Tersedia '.Pos::qty($product->stock_qty).' '.$product->unit.'.']);
                }
                $lineCost = $data['type'] === 'purchase' ? $total : Pos::ratio((int) $product->stock_value, $qty, (int) $product->stock_qty);
                $lines[] = compact('product', 'qty', 'price', 'total', 'lineCost');
                $subtotal += $total;
                $cost += $lineCost;
            }
            $discount = $data['type'] === 'sale' ? (int) ($data['discount'] ?? 0) : 0;
            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['discount' => 'Diskon tidak boleh melebihi subtotal.']);
            }
            $total = $subtotal - $discount;
            $paid = $data['type'] === 'purchase' || $data['payment'] !== 'cash' ? $total : (int) ($data['paid'] ?? 0);
            if ($paid < $total) {
                throw ValidationException::withMessages(['paid' => 'Uang diterima belum mencukupi total belanja.']);
            }
            $id = DB::table('transactions')->insertGetId([
                'reference' => (string) Str::uuid(), 'request_key' => $data['request_key'],
                'type' => $data['type'], 'date' => $data['date'], 'party' => $data['party'] ?? null,
                'payment' => $data['payment'], 'subtotal' => $subtotal, 'discount' => $discount,
                'total' => $total, 'paid' => $paid, 'cost' => $cost, 'note' => $data['note'] ?? null,
                'user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($lines as $line) {
                $p = $line['product'];
                $sign = $data['type'] === 'purchase' ? 1 : -1;
                $this->change($p, $sign * $line['qty'], $sign * $line['lineCost']);
                DB::table('transaction_items')->insert([
                    'transaction_id' => $id, 'product_id' => $p->id, 'name' => $p->name,
                    'unit' => $p->unit, 'qty' => $line['qty'], 'price' => $line['price'],
                    'total' => $line['total'], 'cost' => $line['lineCost'], 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->movement($p->id, $id, $data['type'], $sign * $line['qty'], $sign * $line['lineCost'],
                    $p->stock_qty + $sign * $line['qty'], $data['date'], $data['note'] ?? null, $userId);
            }

            return $id;
        }, 3);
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
            $purchase = DB::table('transactions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($purchase && $purchase->type === 'purchase', 404);
            if ($purchase->cancelled_at !== null) {
                return false;
            }

            $items = DB::table('transaction_items')->where('transaction_id', $id)->orderBy('product_id')->get();
            if ($items->isEmpty() || $items->pluck('product_id')->unique()->count() !== $items->count()) {
                throw ValidationException::withMessages(['cancellation' => 'Rincian pembelian tidak valid. Periksa data sebelum membatalkan.']);
            }
            $products = DB::table('products')->whereIn('id', $items->pluck('product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $movements = DB::table('stock_movements')->where('transaction_id', $id)->where('type', 'purchase')->get()->keyBy('product_id');

            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $movement = $movements->get($item->product_id);
                if (! $product || ! $movement || $item->unit !== $product->unit || (int) $item->qty <= 0
                    || (int) $movement->qty !== (int) $item->qty || (int) $movement->value !== (int) $item->cost) {
                    throw ValidationException::withMessages(['cancellation' => 'Mutasi dan rincian pembelian tidak sesuai. Periksa data sebelum membatalkan.']);
                }
                $hasLaterOutflow = DB::table('stock_movements')->where('product_id', $item->product_id)
                    ->where('id', '>', $movement->id)->where('qty', '<', 0)->where('type', '!=', 'purchase_cancel')->exists();
                if ($hasLaterOutflow) {
                    throw ValidationException::withMessages(['cancellation' => 'Pembelian '.$product->name.' tidak dapat dibatalkan karena sudah ada penjualan atau pengurangan stok setelahnya. HPP yang sudah tercatat harus tetap terjaga.']);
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
            DB::table('transactions')->where('id', $id)->update([
                'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancellation_reason' => $reason, 'updated_at' => now(),
            ]);

            return true;
        }, 3);
    }

    public function waste(array $data, int $userId): void
    {
        DB::transaction(function () use ($data, $userId) {
            $p = DB::table('products')->where('id', $data['product_id'])->lockForUpdate()->first();
            $qty = Pos::quantity($data['quantity'], $p->unit);
            if ($qty <= 0 || $qty > $p->stock_qty) {
                throw ValidationException::withMessages(['quantity' => 'Jumlah rusak harus lebih dari nol dan tidak melebihi stok.']);
            }
            $value = Pos::ratio((int) $p->stock_value, $qty, (int) $p->stock_qty);
            $this->change($p, -$qty, -$value);
            $this->movement($p->id, null, 'waste', -$qty, -$value, $p->stock_qty - $qty, $data['date'], $data['note'], $userId);
        }, 3);
    }

    private function change(object $p, int $qty, int $value): void
    {
        $updated = DB::table('products')->where('id', $p->id)->where('stock_qty', $p->stock_qty)
            ->where('stock_value', $p->stock_value)->update([
                'stock_qty' => $p->stock_qty + $qty, 'stock_value' => $p->stock_value + $value, 'updated_at' => now(),
            ]);
        if (! $updated) {
            throw ValidationException::withMessages(['items' => 'Stok baru saja berubah. Muat ulang halaman dan coba lagi.']);
        }
    }

    private function movement(int $product, ?int $transaction, string $type, int $qty, int $value, int $balance, string $date, ?string $note, int $user): void
    {
        DB::table('stock_movements')->insert([
            'product_id' => $product, 'transaction_id' => $transaction, 'type' => $type, 'qty' => $qty,
            'value' => $value, 'balance' => $balance, 'date' => $date, 'note' => $note, 'user_id' => $user,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
