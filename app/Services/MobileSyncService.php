<?php

namespace App\Services;

use App\Exceptions\SyncConflict;
use App\Http\Resources\ProductResource;
use App\Models\User;
use App\Support\Store;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MobileSyncService
{
    public function canonical(array $input): array
    {
        $items = array_map(function (array $item): array {
            // Keep the original key order and shape for receipts written before flexible pricing.
            $line = ['product_id' => (int) $item['product_id'], 'qty' => (int) $item['qty'],
                'unit' => $item['unit'], 'price' => (int) $item['price']];
            if (isset($item['grade_id'])) {
                $line['grade_id'] = (int) $item['grade_id'];
            }
            if (($item['price_mode'] ?? null) === 'custom') {
                $line['price_mode'] = 'custom';
                $line['price_override_reason'] = $item['price_override_reason'] ?? null;
            }

            return $line;
        }, $input['items']);
        usort($items, fn (array $a, array $b): int => $this->itemOrder($a) <=> $this->itemOrder($b));

        return ['uuid' => strtolower($input['uuid']), 'date' => $input['date'], 'payment' => $input['payment'],
            'discount' => (int) $input['discount'], 'paid' => (int) $input['paid'],
            'party' => $input['party'] ?? null, 'note' => $input['note'] ?? null, 'items' => $items];
    }

    private function itemOrder(array $item): array
    {
        return [$item['product_id'], $item['grade_id'] ?? 0, $item['price_mode'] ?? '', $item['price']];
    }

    public function submit(array $input, User $user, object $device): array
    {
        $payload = $this->canonical($input);
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($payload, $hash, $user, $device) {
            // Serialize submissions for the one primary device, including retries after a lost response.
            $locked = Store::table('mobile_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($locked && $locked->enabled && $locked->primary_slot === 'primary', 403);
            $receipt = Store::table('mobile_receipts')->where('uuid', $payload['uuid'])->first();
            if ($receipt) {
                if ((int) $receipt->user_id !== $user->id || $receipt->device_id !== $device->id || ! hash_equals($receipt->payload_hash, $hash)) {
                    throw new SyncConflict('idempotency_conflict', 'UUID sudah digunakan dengan isi atau pemilik berbeda.');
                }

                return $this->receipt($receipt) + ['duplicate' => true];
            }
            if (Store::table('transactions')->where('request_key', $payload['uuid'])->exists()) {
                throw new SyncConflict('idempotency_conflict', 'UUID sudah digunakan oleh transaksi web.');
            }
            $data = ['type' => 'sale', 'source' => 'mobile', 'request_key' => $payload['uuid'],
                'date' => $payload['date'], 'payment' => $payload['payment'], 'discount' => $payload['discount'],
                'paid' => $payload['paid'], 'party' => $payload['party'], 'note' => $payload['note'],
                'items' => array_map(fn (array $item) => ['product_id' => $item['product_id'],
                    'quantity' => intdiv($item['qty'], 1000).'.'.str_pad((string) ($item['qty'] % 1000), 3, '0', STR_PAD_LEFT),
                    'expected_price' => $item['price'], 'expected_unit' => $item['unit'],
                    'grade_id' => $item['grade_id'] ?? null,
                    'custom_price' => ($item['price_mode'] ?? null) === 'custom' ? $item['price'] : null,
                    'price_override_reason' => $item['price_override_reason'] ?? null], $payload['items'])];
            $id = app(InventoryService::class)->transact($data, $user->id);
            $receiptId = Store::table('mobile_receipts')->insertGetId(['uuid' => $payload['uuid'], 'device_id' => $device->id,
                'user_id' => $user->id, 'transaction_id' => $id, 'payload_hash' => $hash,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);

            return $this->receipt(Store::table('mobile_receipts')->find($receiptId)) + ['duplicate' => false];
        }, 3);
    }

    public function receipt(object $receipt): array
    {
        $transaction = Store::table('transactions')->find($receipt->transaction_id);

        return ['cursor' => (int) $receipt->id, 'uuid' => $receipt->uuid, 'transaction_id' => (int) $receipt->transaction_id,
            'total' => (int) $transaction->total, 'cost' => (int) $transaction->cost,
            'payload' => $this->canonical(json_decode($receipt->payload, true, 512, JSON_THROW_ON_ERROR))];
    }

    public function catalogPage(): LengthAwarePaginator
    {
        $page = Store::table('products')->orderBy('id')->paginate(100);
        $page->setCollection($this->withGrades($page->getCollection()));

        return $page;
    }

    private function withGrades(Collection $products): Collection
    {
        if ($products->isEmpty() || ! Schema::hasTable('product_grades')) {
            return $products;
        }

        $grades = Store::table('product_grades')->whereIn('product_id', $products->pluck('id'))
            ->where('active', true)->orderBy('id')->get()->groupBy('product_id');

        return $products->each(function (object $product) use ($grades): void {
            $product->grades = $grades->get($product->id, collect())->map(fn (object $grade): array => [
                'id' => (int) $grade->id, 'name' => $grade->name, 'price' => (int) $grade->price,
            ])->all();
        });
    }

    private function pulledReceipt(object $receipt, bool $supportsFlexiblePricing): array
    {
        $data = $this->receipt($receipt);
        if (! $supportsFlexiblePricing) {
            foreach ($data['payload']['items'] as $item) {
                if (isset($item['grade_id']) || isset($item['price_mode'])) {
                    throw new SyncConflict('client_upgrade_required', 'Perbarui aplikasi kasir untuk membaca struk dengan grade atau harga khusus.');
                }
            }
        }

        return $data;
    }

    public function pull(User $user, object $device, array $known, int $cursor, ?string $catalogCursor, bool $supportsFlexiblePricing = false): array
    {
        return DB::transaction(function () use ($user, $device, $known, $cursor, $catalogCursor, $supportsFlexiblePricing) {
            $locked = Store::table('mobile_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($locked && $locked->enabled && $locked->primary_slot === 'primary', 403);
            $products = ProductResource::collection($this->withGrades(Store::table('products')->orderBy('id')->get()))->resolve();
            $revision = hash('sha256', json_encode($products, JSON_THROW_ON_ERROR));
            $base = Store::table('mobile_receipts')->where('user_id', $user->id)->where('device_id', $device->id);
            $acknowledged = [];
            foreach (array_chunk($known, 400) as $chunk) {
                foreach ((clone $base)->whereIn('uuid', $chunk)->get() as $receipt) {
                    $acknowledged[] = $this->pulledReceipt($receipt, $supportsFlexiblePricing);
                }
            }
            $receipts = (clone $base)->where('id', '>', $cursor)->orderBy('id')->limit(201)->get();
            $page = $receipts->take(200);

            return ['server_id' => config('mobile.store_id'), 'protocol' => 1, 'server_time' => now()->toIso8601String(),
                'catalog_cursor' => $revision, 'products' => $catalogCursor === $revision ? null : $products,
                'expenses' => $user->mobile_role === 'owner' ? Store::table('expenses')->orderBy('id')->get()->map(fn ($expense) => [
                    'id' => (int) $expense->id, 'date' => $expense->date, 'category' => $expense->category,
                    'description' => $expense->description, 'amount' => (int) $expense->amount,
                ])->all() : [],
                'acknowledged' => $acknowledged, 'receipts' => $page->map(fn ($receipt) => $this->pulledReceipt($receipt, $supportsFlexiblePricing))->values()->all(),
                'receipt_cursor' => (int) ($page->last()?->id ?? $cursor), 'has_more' => $receipts->count() > 200];
        });
    }
}
