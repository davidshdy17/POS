<?php

namespace App\Services;

use App\Exceptions\SyncConflict;
use App\Http\Resources\ProductResource;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class MobileSyncService
{
    public function canonical(array $input): array
    {
        $items = array_map(fn (array $item) => ['product_id' => (int) $item['product_id'], 'qty' => (int) $item['qty'],
            'unit' => $item['unit'], 'price' => (int) $item['price']], $input['items']);
        usort($items, fn (array $a, array $b) => $a['product_id'] <=> $b['product_id']);

        return ['uuid' => strtolower($input['uuid']), 'date' => $input['date'], 'payment' => $input['payment'],
            'discount' => (int) $input['discount'], 'paid' => (int) $input['paid'],
            'party' => $input['party'] ?? null, 'note' => $input['note'] ?? null, 'items' => $items];
    }

    public function submit(array $input, User $user, object $device): array
    {
        $payload = $this->canonical($input);
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($payload, $hash, $user, $device) {
            // Serialize submissions for the one primary device, including retries after a lost response.
            $locked = DB::table('mobile_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($locked && $locked->enabled && $locked->primary_slot === 'primary', 403);
            $receipt = DB::table('mobile_receipts')->where('uuid', $payload['uuid'])->first();
            if ($receipt) {
                if ((int) $receipt->user_id !== $user->id || $receipt->device_id !== $device->id || ! hash_equals($receipt->payload_hash, $hash)) {
                    throw new SyncConflict('idempotency_conflict', 'UUID sudah digunakan dengan isi atau pemilik berbeda.');
                }

                return $this->receipt($receipt) + ['duplicate' => true];
            }
            if (DB::table('transactions')->where('request_key', $payload['uuid'])->exists()) {
                throw new SyncConflict('idempotency_conflict', 'UUID sudah digunakan oleh transaksi web.');
            }
            $data = ['type' => 'sale', 'source' => 'mobile', 'request_key' => $payload['uuid'],
                'date' => $payload['date'], 'payment' => $payload['payment'], 'discount' => $payload['discount'],
                'paid' => $payload['paid'], 'party' => $payload['party'], 'note' => $payload['note'],
                'items' => array_map(fn (array $item) => ['product_id' => $item['product_id'],
                    'quantity' => intdiv($item['qty'], 1000).'.'.str_pad((string) ($item['qty'] % 1000), 3, '0', STR_PAD_LEFT),
                    'expected_price' => $item['price'], 'expected_unit' => $item['unit']], $payload['items'])];
            $id = app(InventoryService::class)->transact($data, $user->id);
            $receiptId = DB::table('mobile_receipts')->insertGetId(['uuid' => $payload['uuid'], 'device_id' => $device->id,
                'user_id' => $user->id, 'transaction_id' => $id, 'payload_hash' => $hash,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);

            return $this->receipt(DB::table('mobile_receipts')->find($receiptId)) + ['duplicate' => false];
        }, 3);
    }

    public function receipt(object $receipt): array
    {
        $transaction = DB::table('transactions')->find($receipt->transaction_id);

        return ['cursor' => (int) $receipt->id, 'uuid' => $receipt->uuid, 'transaction_id' => (int) $receipt->transaction_id,
            'total' => (int) $transaction->total, 'cost' => (int) $transaction->cost,
            'payload' => json_decode($receipt->payload, true, 512, JSON_THROW_ON_ERROR)];
    }

    public function pull(User $user, object $device, array $known, int $cursor, ?string $catalogCursor): array
    {
        return DB::transaction(function () use ($user, $device, $known, $cursor, $catalogCursor) {
            $locked = DB::table('mobile_devices')->where('id', $device->id)->lockForUpdate()->first();
            abort_unless($locked && $locked->enabled && $locked->primary_slot === 'primary', 403);
            $products = ProductResource::collection(DB::table('products')->orderBy('id')->get())->resolve();
            $revision = hash('sha256', json_encode($products, JSON_THROW_ON_ERROR));
            $base = DB::table('mobile_receipts')->where('user_id', $user->id)->where('device_id', $device->id);
            $acknowledged = [];
            foreach (array_chunk($known, 400) as $chunk) {
                foreach ((clone $base)->whereIn('uuid', $chunk)->get() as $receipt) {
                    $acknowledged[] = $this->receipt($receipt);
                }
            }
            $receipts = (clone $base)->where('id', '>', $cursor)->orderBy('id')->limit(201)->get();
            $page = $receipts->take(200);

            return ['server_id' => config('mobile.store_id'), 'protocol' => 1, 'server_time' => now()->toIso8601String(),
                'catalog_cursor' => $revision, 'products' => $catalogCursor === $revision ? null : $products,
                'expenses' => $user->mobile_role === 'owner' ? DB::table('expenses')->orderBy('id')->get()->map(fn ($expense) => [
                    'id' => (int) $expense->id, 'date' => $expense->date, 'category' => $expense->category,
                    'description' => $expense->description, 'amount' => (int) $expense->amount,
                ])->all() : [],
                'acknowledged' => $acknowledged, 'receipts' => $page->map(fn ($receipt) => $this->receipt($receipt))->values()->all(),
                'receipt_cursor' => (int) ($page->last()?->id ?? $cursor), 'has_more' => $receipts->count() > 200];
        });
    }
}
