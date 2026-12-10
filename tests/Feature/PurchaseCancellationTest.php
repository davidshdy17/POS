<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use App\Services\InventoryService;
use App\Services\ReportService;
use App\Support\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PurchaseCancellationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private function owner(): void
    {
        $this->owner = User::factory()->create(['password' => 'Password12345']);
        $this->actingAs($this->owner);
    }

    private function product(): int
    {
        return Store::table('products', (int) (auth()->user()?->store_owner_id ?? auth()->id() ?? User::firstOrFail()->id))->insertGetId(['sku' => (string) Str::uuid(), 'name' => 'Apel uji',
            'category' => 'Buah', 'unit' => 'kg', 'price' => 30000, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function purchase(int $product, string $quantity = '1.250', int $price = 20000, string $party = 'Pemasok uji'): int
    {
        return app(InventoryService::class)->transact(['type' => 'purchase', 'date' => today()->toDateString(),
            'request_key' => (string) Str::uuid(), 'payment' => 'cash', 'party' => $party,
            'items' => [['product_id' => $product, 'quantity' => $quantity, 'price' => $price]]], $this->owner->id);
    }

    private function sale(int $product, string $quantity = '0.500'): int
    {
        return app(InventoryService::class)->transact(['type' => 'sale', 'date' => today()->toDateString(),
            'request_key' => (string) Str::uuid(), 'payment' => 'cash', 'paid' => 1000000,
            'items' => [['product_id' => $product, 'quantity' => $quantity]]], $this->owner->id);
    }

    private function cancel(int $id, string $reason = 'Harga beli salah dimasukkan'): TestResponse
    {
        return $this->from('/transaksi/'.$id)->post('/pembelian/'.$id.'/batalkan', ['cancellation_reason' => $reason]);
    }

    public function test_fractional_cancellation_preserves_audit_and_updates_all_reports(): void
    {
        $this->owner();
        $product = $this->product();
        $this->purchase($product, '2', 10000, 'Pemasok benar');
        $id = $this->purchase($product, '1.250', 20000, 'Pemasok salah');
        $this->purchase($product, '0.750', 40000);
        $this->get('/transaksi/'.$id)->assertOk()->assertSee('Batalkan pembelian ini');
        $this->cancel($id)->assertSessionHasNoErrors()->assertRedirect('/transaksi/'.$id);

        $this->assertDatabaseHas('products', ['id' => $product, 'stock_qty' => 2750, 'stock_value' => 50000]);
        $this->assertDatabaseHas('transactions', ['id' => $id, 'total' => 25000, 'cost' => 25000,
            'cancelled_by' => $this->owner->id, 'cancellation_reason' => 'Harga beli salah dimasukkan']);
        $this->assertNotNull(DB::table('transactions')->find($id)->cancelled_at);
        $this->assertDatabaseHas('stock_movements', ['transaction_id' => $id, 'type' => 'purchase_cancel',
            'qty' => -1250, 'value' => -25000, 'balance' => 2750]);
        $this->get('/transaksi/'.$id)->assertOk()->assertSee('DIBATALKAN')->assertSee($this->owner->name)
            ->assertSee('Harga beli salah dimasukkan')->assertDontSee('Batalkan pembelian ini');
        $this->get('/transaksi')->assertOk()->assertSee('Dibatalkan');
        $this->get('/stok')->assertOk()->assertSee('Pembelian dibatalkan');
        $this->get('/')->assertOk()->assertViewHas('summary', fn ($summary) => $summary['purchases'] === 50000);
        $this->get('/laporan')->assertOk()->assertViewHas('daily', fn ($daily) => (int) $daily->sum('purchases') === 50000);
        $summary = app(ReportService::class)->summary(today()->toDateString(), today()->toDateString());
        $this->assertSame(50000, $summary['purchases']);
        $this->assertSame(-50000, $summary['cashflow']);
        $csv = $this->get('/laporan/unduh')->assertOk()->streamedContent();
        $this->assertStringContainsString('Pemasok benar', $csv);
        $this->assertStringNotContainsString('Pemasok salah', $csv);
    }

    public function test_repeated_cancel_and_original_checkout_retry_do_not_change_stock_twice(): void
    {
        $this->owner();
        $product = $this->product();
        $id = $this->purchase($product);
        $requestKey = DB::table('transactions')->find($id)->request_key;
        $this->cancel($id)->assertSessionHasNoErrors();
        $this->cancel($id, 'Alasan kedua tidak mengganti audit')->assertSessionHasNoErrors();
        $this->post('/transaksi', ['type' => 'purchase', 'date' => today()->toDateString(),
            'request_key' => $requestKey, 'payment' => 'cash',
            'items' => [['product_id' => $product, 'quantity' => '1.250', 'price' => 20000]]])->assertRedirect('/transaksi/'.$id);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame(1, DB::table('stock_movements')->where('type', 'purchase_cancel')->count());
        $this->assertDatabaseHas('products', ['id' => $product, 'stock_qty' => 0, 'stock_value' => 0]);
        $this->assertDatabaseHas('transactions', ['id' => $id, 'cancellation_reason' => 'Harga beli salah dimasukkan']);
    }

    public function test_sale_after_purchase_blocks_cancellation_even_after_restock(): void
    {
        $this->owner();
        $product = $this->product();
        $id = $this->purchase($product, '10');
        $sale = $this->sale($product, '1');
        $this->purchase($product, '10');
        $this->cancel($id)->assertSessionHasErrors('cancellation');
        $this->assertDatabaseHas('products', ['id' => $product, 'stock_qty' => 19000, 'stock_value' => 380000]);
        $this->assertDatabaseHas('transactions', ['id' => $id, 'cancelled_at' => null]);
        $this->assertDatabaseHas('transactions', ['id' => $sale, 'cost' => 20000]);
        $this->assertSame(0, DB::table('stock_movements')->where('type', 'purchase_cancel')->count());
    }

    public function test_waste_after_purchase_blocks_cancellation(): void
    {
        $this->owner();
        $product = $this->product();
        $this->purchase($product, '10');
        $id = $this->purchase($product, '1');
        app(InventoryService::class)->waste(['product_id' => $product, 'quantity' => '0.100',
            'date' => today()->toDateString(), 'note' => 'Buah uji rusak'], $this->owner->id);
        $this->cancel($id)->assertSessionHasErrors('cancellation');
        $this->assertDatabaseHas('transactions', ['id' => $id, 'cancelled_at' => null]);
        $this->assertDatabaseHas('products', ['id' => $product, 'stock_qty' => 10900, 'stock_value' => 218000]);
    }

    public function test_multi_product_cancellation_is_atomic_if_one_product_has_been_sold(): void
    {
        $this->owner();
        $first = $this->product();
        $second = $this->product();
        $id = app(InventoryService::class)->transact(['type' => 'purchase', 'date' => today()->toDateString(),
            'request_key' => (string) Str::uuid(), 'payment' => 'cash', 'items' => [
                ['product_id' => $first, 'quantity' => '1.250', 'price' => 20000],
                ['product_id' => $second, 'quantity' => '2', 'price' => 20000],
            ]], $this->owner->id);
        $this->sale($second);
        $this->cancel($id)->assertSessionHasErrors('cancellation');
        $this->assertDatabaseHas('products', ['id' => $first, 'stock_qty' => 1250, 'stock_value' => 25000]);
        $this->assertDatabaseHas('products', ['id' => $second, 'stock_qty' => 1500, 'stock_value' => 30000]);
        $this->assertDatabaseHas('transactions', ['id' => $id, 'cancelled_at' => null]);
        $this->assertSame(0, DB::table('stock_movements')->where('type', 'purchase_cancel')->count());
    }

    public function test_insufficient_inventory_value_cannot_become_negative(): void
    {
        $this->owner();
        $product = $this->product();
        $id = $this->purchase($product);
        DB::table('products')->where('id', $product)->update(['stock_value' => 24999]);
        $this->cancel($id)->assertSessionHasErrors('cancellation');
        $this->assertDatabaseHas('products', ['id' => $product, 'stock_qty' => 1250, 'stock_value' => 24999]);
        $this->assertDatabaseHas('transactions', ['id' => $id, 'cancelled_at' => null]);
        $this->assertSame(1, DB::table('stock_movements')->count());
    }

    public function test_cancellation_requires_owner_and_valid_reason_and_rejects_sales(): void
    {
        $this->owner();
        $product = $this->product();
        $id = $this->purchase($product);
        $this->post('/logout');
        $this->cancel($id)->assertRedirect('/login');
        $cashier = User::factory()->create();
        $cashier->forceFill(['mobile_role' => 'cashier'])->save();
        $this->actingAs($cashier);
        $this->cancel($id)->assertForbidden();
        $this->actingAs($this->owner);
        $this->cancel($id, '')->assertSessionHasErrors('cancellation_reason');
        $this->cancel($id, str_repeat('x', 501))->assertSessionHasErrors('cancellation_reason');
        $sale = $this->sale($product);
        $this->cancel($sale)->assertNotFound();
        $this->get('/transaksi/'.$sale)->assertOk()->assertDontSee('Batalkan pembelian ini');
        $this->assertDatabaseHas('transactions', ['id' => $id, 'cancelled_at' => null]);
    }

    public function test_cancelled_purchase_and_audit_survive_backup_restore(): void
    {
        $this->owner();
        $product = $this->product();
        $id = $this->purchase($product);
        $this->cancel($id)->assertSessionHasNoErrors();
        $service = app(BackupService::class);
        $path = $service->create();
        try {
            $service->restore($path);
            $this->assertDatabaseHas('transactions', ['id' => $id, 'cancelled_by' => $this->owner->id,
                'cancellation_reason' => 'Harga beli salah dimasukkan']);
            $this->assertFalse(app(InventoryService::class)->cancelPurchase($id, 'Percobaan ulang setelah restore', $this->owner->id));
            $this->assertSame(1, DB::table('stock_movements')->where('type', 'purchase_cancel')->count());
            $this->assertSame(0, app(ReportService::class)->summary(today()->toDateString(), today()->toDateString())['purchases']);
        } finally {
            File::delete($path);
        }
    }

    public function test_backup_from_before_cancellation_feature_still_restores(): void
    {
        $this->owner();
        $product = $this->product();
        $id = $this->purchase($product);
        $service = app(BackupService::class);
        $path = $service->create();
        try {
            $envelope = json_decode(gzdecode(File::get($path)), true);
            $data = json_decode($envelope['payload'], true);
            foreach ($data['tables']['transactions'] as &$transaction) {
                unset($transaction['cancelled_at'], $transaction['cancelled_by'], $transaction['cancellation_reason']);
            }
            unset($transaction);
            $payload = json_encode($data, JSON_THROW_ON_ERROR);
            File::put($path, gzencode(json_encode(['checksum' => hash('sha256', $payload), 'payload' => $payload], JSON_THROW_ON_ERROR)));
            $service->restore($path);
            $this->assertDatabaseHas('transactions', ['id' => $id, 'cancelled_at' => null, 'cancelled_by' => null, 'cancellation_reason' => null]);
            $this->assertTrue(app(InventoryService::class)->cancelPurchase($id, 'Harga salah dari backup lama', $this->owner->id));
        } finally {
            File::delete($path);
        }
    }

    public function test_mobile_sees_reversed_stock_and_pending_sale_waits_for_corrected_purchase(): void
    {
        $this->owner();
        $product = $this->product();
        $id = $this->purchase($product, '1');
        $this->cancel($id)->assertSessionHasNoErrors();
        $this->post('/logout');
        $token = $this->postJson('/api/v1/login', ['email' => $this->owner->email, 'password' => 'Password12345',
            'device_id' => (string) Str::uuid(), 'device_name' => 'HP uji pembatalan'])->assertOk()->json('token');
        $this->withToken($token)->postJson('/api/v1/sync/pull', ['known_uuids' => [], 'receipt_cursor' => 0])
            ->assertOk()->assertJsonPath('products.0.stock_qty', 0);
        $sale = ['uuid' => (string) Str::uuid(), 'date' => today()->toDateString(), 'payment' => 'cash',
            'discount' => 0, 'paid' => 15000, 'items' => [['product_id' => $product, 'qty' => 500, 'unit' => 'kg', 'price' => 30000]]];
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertConflict()->assertJsonPath('code', 'stock_conflict');
        $this->assertDatabaseCount('mobile_receipts', 0);
        $this->purchase($product, '1', 10000);
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertCreated()->assertJsonPath('receipt.cost', 5000);
        $this->assertDatabaseHas('products', ['id' => $product, 'stock_qty' => 500, 'stock_value' => 5000]);
        $this->assertDatabaseCount('mobile_receipts', 1);

    }
}
