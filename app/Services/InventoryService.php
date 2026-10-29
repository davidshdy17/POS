<?php

namespace App\Services;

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
                    throw ValidationException::withMessages(['items' => 'Produk tidak tersedia.']);
                }
                $qty = Pos::quantity($line['quantity'], $product->unit);
                if ($qty <= 0) {
                    throw ValidationException::withMessages(['items' => 'Jumlah barang harus lebih dari nol.']);
                }
                $price = $data['type'] === 'sale' ? $product->price : (int) $line['price'];
                $total = (int) round($price * $qty / 1000);
                if ($data['type'] === 'sale' && $qty > $product->stock_qty) {
                    throw ValidationException::withMessages(['items' => 'Stok '.$product->name.' tidak cukup. Tersedia '.Pos::qty($product->stock_qty).' '.$product->unit.'.']);
                }
                $lineCost = $data['type'] === 'purchase' ? $total : (int) round($product->stock_value * $qty / $product->stock_qty);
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

    public function waste(array $data, int $userId): void
    {
        DB::transaction(function () use ($data, $userId) {
            $p = DB::table('products')->where('id', $data['product_id'])->lockForUpdate()->first();
            $qty = Pos::quantity($data['quantity'], $p->unit);
            if ($qty <= 0 || $qty > $p->stock_qty) {
                throw ValidationException::withMessages(['quantity' => 'Jumlah rusak harus lebih dari nol dan tidak melebihi stok.']);
            }
            $value = (int) round($p->stock_value * $qty / $p->stock_qty);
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
