<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use App\Services\InventoryService;
use App\Support\Pos;
use App\Support\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileApiTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $role = 'owner'): array
    {
        $user = User::factory()->create(['password' => 'Password12345']);
        $user->forceFill(['mobile_role' => $role])->save();
        $device = (string) Str::uuid();
        $token = $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'Password12345',
            'device_id' => $device, 'device_name' => 'HP uji'])->assertOk()->json('token');

        return [$user, $device, $token];
    }

    private function product(): int
    {
        return Store::table('products', (int) (User::orderByDesc('id')->firstOrFail()->id))->insertGetId(['sku' => (string) Str::uuid(), 'name' => 'Apel Fuji', 'category' => 'Buah',
            'unit' => 'kg', 'price' => 30000, 'stock_qty' => 10000, 'stock_value' => 200000, 'minimum_qty' => 2000,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function sale(int $id): array
    {
        return ['uuid' => (string) Str::uuid(), 'date' => today()->toDateString(), 'payment' => 'cash',
            'discount' => 2500, 'paid' => 50000, 'items' => [['product_id' => $id, 'qty' => 1250, 'unit' => 'kg', 'price' => 30000]]];
    }

    private function grade(int $productId, string $name, int $price, bool $active = true): int
    {
        return Store::table('product_grades', (int) (User::orderByDesc('id')->firstOrFail()->id))->insertGetId(['product_id' => $productId, 'name' => $name, 'price' => $price,
            'active' => $active, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_api_requires_bearer_and_only_one_primary_device_is_allowed(): void
    {
        $this->getJson('/api/v1/products')->assertUnauthorized();
        [$user, $device, $token] = $this->login();
        $this->withToken($token)->getJson('/api/v1/products')->assertOk();
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'Password12345',
            'device_id' => (string) Str::uuid(), 'device_name' => 'HP kedua'])->assertConflict()->assertJsonPath('code', 'primary_device_conflict');
    }

    public function test_fractional_sale_and_retry_are_atomic_and_idempotent(): void
    {
        [, , $token] = $this->login();
        $id = $this->product();
        $sale = $this->sale($id);
        $response = $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertCreated()
            ->assertJsonPath('receipt.total', 35000)->assertJsonPath('receipt.cost', 25000)->assertJsonPath('receipt.uuid', $sale['uuid']);
        DB::table('products')->where('id', $id)->update(['price' => 32000]);
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertOk()->assertJsonPath('receipt.duplicate', true)
            ->assertJsonPath('receipt.transaction_id', $response->json('receipt.transaction_id'));
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('mobile_receipts', 1);
        $legacyPayload = ['uuid' => $sale['uuid'], 'date' => $sale['date'], 'payment' => 'cash', 'discount' => 2500,
            'paid' => 50000, 'party' => null, 'note' => null, 'items' => $sale['items']];
        $this->assertSame($legacyPayload, $response->json('receipt.payload'));
        $this->assertDatabaseHas('mobile_receipts', ['uuid' => $sale['uuid'], 'payload_hash' => hash('sha256', json_encode($legacyPayload, JSON_THROW_ON_ERROR))]);
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 8750, 'stock_value' => 175000]);
        $this->withToken($token)->postJson('/api/v1/sync/pull', ['known_uuids' => [$sale['uuid']], 'receipt_cursor' => 0])
            ->assertOk()->assertJsonPath('acknowledged.0.uuid', $sale['uuid'])->assertJsonPath('products.0.stock_qty', 8750);
    }

    public function test_same_uuid_with_changed_payload_is_rejected(): void
    {
        [, , $token] = $this->login();
        $sale = $this->sale($this->product());
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertCreated();
        $sale['discount'] = 0;
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_price_change_stock_conflict_and_inactive_product_do_not_write_partial_data(): void
    {
        [, , $token] = $this->login();
        $id = $this->product();
        $sale = $this->sale($id);
        DB::table('products')->where('id', $id)->update(['price' => 32000]);
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertConflict()->assertJsonPath('code', 'price_or_unit_changed');
        DB::table('products')->where('id', $id)->update(['price' => 30000, 'stock_qty' => 1000]);
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertConflict()->assertJsonPath('code', 'stock_conflict');
        DB::table('products')->where('id', $id)->update(['active' => false]);
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertConflict()->assertJsonPath('code', 'product_unavailable');
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('mobile_receipts', 0);
    }

    public function test_client_totals_fractional_pcs_and_cash_shortfall_are_rejected(): void
    {
        [, , $token] = $this->login();
        $id = $this->product();
        $sale = $this->sale($id);
        $this->withToken($token)->postJson('/api/v1/sales', $sale + ['total' => 1])->assertUnprocessable();
        $bad = $sale;
        $bad['paid'] = 1;
        $this->withToken($token)->postJson('/api/v1/sales', $bad)->assertUnprocessable();
        DB::table('products')->where('id', $id)->update(['unit' => 'pcs']);
        $sale['items'][0]['unit'] = 'pcs';
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertUnprocessable();
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_cashier_cannot_write_inventory_view_owner_reports_or_enter_web_admin(): void
    {
        [$user, , $token] = $this->login('cashier');
        $this->withToken($token)->postJson('/api/v1/inventory/purchases', [])->assertForbidden();
        $this->withToken($token)->postJson('/api/v1/inventory/waste', [])->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/reports/sales?from=2026-01-01&to=2026-12-31')->assertForbidden();
        $this->actingAs($user)->get('/')->assertForbidden();
    }

    public function test_catalog_cursor_changes_for_web_stock_and_price_changes(): void
    {
        [, , $token] = $this->login();
        $id = $this->product();
        $snapshot = $this->withToken($token)->postJson('/api/v1/sync/pull', ['known_uuids' => [], 'receipt_cursor' => 0])->assertOk()->json();
        $this->withToken($token)->postJson('/api/v1/sync/pull', ['known_uuids' => [], 'receipt_cursor' => 0, 'catalog_cursor' => $snapshot['catalog_cursor']])
            ->assertOk()->assertJsonPath('products', null);
        DB::table('products')->where('id', $id)->update(['price' => 31000]);
        $this->withToken($token)->postJson('/api/v1/sync/pull', ['known_uuids' => [], 'receipt_cursor' => 0, 'catalog_cursor' => $snapshot['catalog_cursor']])
            ->assertOk()->assertJsonPath('products.0.price', 31000);
    }

    public function test_catalog_includes_active_grades_and_refreshes_on_grade_edit(): void
    {
        [, , $token] = $this->login();
        $id = $this->product();
        DB::table('products')->where('id', $id)->update(['minimum_sale_price' => 12000]);
        $grade = $this->grade($id, 'Besar', 18000);
        $this->grade($id, 'Nonaktif', 12000, false);

        $this->withToken($token)->getJson('/api/v1/products')->assertOk()
            ->assertJsonPath('data.0.minimum_sale_price', 12000)->assertJsonCount(1, 'data.0.grades')
            ->assertJsonPath('data.0.grades.0', ['id' => $grade, 'name' => 'Besar', 'price' => 18000]);
        $pull = ['known_uuids' => [], 'receipt_cursor' => 0];
        $snapshot = $this->withToken($token)->postJson('/api/v1/sync/pull', $pull)->assertOk();
        DB::table('product_grades')->where('id', $grade)->update(['price' => 19000]);
        $this->withToken($token)->postJson('/api/v1/sync/pull', $pull + ['catalog_cursor' => $snapshot->json('catalog_cursor')])
            ->assertOk()->assertJsonPath('products.0.grades.0.price', 19000);
    }

    public function test_multi_grade_sale_uses_shared_stock_and_reordered_retry_reuses_receipt(): void
    {
        [, , $token] = $this->login('cashier');
        $id = $this->product();
        $large = $this->grade($id, 'Besar', 38000);
        $small = $this->grade($id, 'Kecil', 25000);
        $sale = $this->sale($id);
        $sale['discount'] = 0;
        $sale['paid'] = 150000;
        $sale['items'] = [
            ['product_id' => $id, 'qty' => 1500, 'unit' => 'kg', 'price' => 25000, 'grade_id' => $small],
            ['product_id' => $id, 'qty' => 2000, 'unit' => 'kg', 'price' => 38000, 'grade_id' => $large],
        ];
        $response = $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertCreated()
            ->assertJsonPath('receipt.total', 113500)->assertJsonPath('receipt.cost', 70000)
            ->assertJsonPath('receipt.payload.items.0.grade_id', $large);

        DB::table('product_grades')->where('id', $large)->update(['price' => 39000, 'active' => false]);
        $sale['items'] = array_reverse($sale['items']);
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertOk()
            ->assertJsonPath('receipt.duplicate', true)->assertJsonPath('receipt.transaction_id', $response->json('receipt.transaction_id'));
        $changed = $sale;
        $changed['items'][0]['grade_id'] = $small;
        $this->withToken($token)->postJson('/api/v1/sales', $changed)->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('mobile_receipts', 1);
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 6500, 'stock_value' => 130000]);

        $pull = ['known_uuids' => [$sale['uuid']], 'receipt_cursor' => 0];
        $this->withToken($token)->postJson('/api/v1/sync/pull', $pull)->assertConflict()->assertJsonPath('code', 'client_upgrade_required');
        $this->withToken($token)->postJson('/api/v1/sync/pull', $pull + ['pricing_version' => 2])->assertOk()
            ->assertJsonPath('acknowledged.0.uuid', $sale['uuid'])->assertJsonPath('receipts.0.payload.items.1.grade_id', $small);
    }

    public function test_invalid_grade_and_stale_grade_price_are_rejected_without_writing_stock(): void
    {
        [, , $token] = $this->login();
        $id = $this->product();
        $sale = $this->sale($id);
        $sale['items'][0]['grade_id'] = $this->grade($this->product(), 'Produk Lain', 30000);
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertConflict()->assertJsonPath('code', 'grade_unavailable');
        $sale['items'][0]['grade_id'] = $this->grade($id, 'Besar', 32000);
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertConflict()->assertJsonPath('code', 'price_or_unit_changed');
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 10000, 'stock_value' => 200000]);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('mobile_receipts', 0);
    }

    public function test_multiple_valid_grade_lines_with_insufficient_combined_stock_fail_together(): void
    {
        [, , $token] = $this->login('cashier');
        $id = $this->product();
        $sale = $this->sale($id);
        $sale['paid'] = 400000;
        $sale['items'] = [
            ['product_id' => $id, 'qty' => 5500, 'unit' => 'kg', 'price' => 25000, 'grade_id' => $this->grade($id, 'Kecil', 25000)],
            ['product_id' => $id, 'qty' => 5000, 'unit' => 'kg', 'price' => 38000, 'grade_id' => $this->grade($id, 'Besar', 38000)],
        ];
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertConflict()->assertJsonPath('code', 'stock_conflict');
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 10000, 'stock_value' => 200000]);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('mobile_receipts', 0);
    }

    public function test_legacy_pull_sees_stock_after_a_web_grade_sale_without_a_mobile_receipt(): void
    {
        [$owner, , $token] = $this->login();
        $id = $this->product();
        $grade = $this->grade($id, 'Besar', 38000);
        $pull = ['known_uuids' => [], 'receipt_cursor' => 0];
        $before = $this->withToken($token)->postJson('/api/v1/sync/pull', $pull)->assertOk();
        app(InventoryService::class)->transact([
            'type' => 'sale', 'request_key' => (string) Str::uuid(), 'date' => today()->toDateString(),
            'payment' => 'cash', 'paid' => 100000,
            'items' => [['product_id' => $id, 'quantity' => '2', 'grade_id' => $grade]],
        ], $owner->id);

        $this->withToken($token)->postJson('/api/v1/sync/pull', $pull + ['catalog_cursor' => $before->json('catalog_cursor')])
            ->assertOk()->assertJsonPath('products.0.stock_qty', 8000)->assertJsonCount(0, 'receipts');
    }

    public function test_cashier_mobile_cannot_override_price(): void
    {
        [, , $token] = $this->login('cashier');
        $sale = $this->sale($this->product());
        $sale['items'][0]['price_mode'] = 'custom';
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertForbidden();
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_owner_custom_price_below_current_floor_needs_an_audited_reason(): void
    {
        [, , $token] = $this->login();
        $id = $this->product();
        DB::table('products')->where('id', $id)->update(['minimum_sale_price' => 25000]);
        $sale = $this->sale($id);
        $sale['items'][0]['price'] = 23000;
        $sale['items'][0]['price_mode'] = 'custom';
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertUnprocessable();
        $this->assertDatabaseCount('transactions', 0);

        $sale['items'][0]['price_override_reason'] = 'Buah terlalu matang';
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertCreated()
            ->assertJsonPath('receipt.total', 26250)->assertJsonPath('receipt.payload.items.0.price_mode', 'custom');
        $this->assertDatabaseHas('products', ['id' => $id, 'price' => 30000, 'stock_qty' => 8750]);
        $this->assertDatabaseHas('transaction_items', ['product_id' => $id, 'price' => 23000, 'is_custom_price' => true,
            'price_override_reason' => 'Buah terlalu matang']);
    }

    public function test_owner_purchase_accepts_an_exact_all_in_acquisition_cost(): void
    {
        [, , $token] = $this->login();
        $id = $this->product();
        DB::table('products')->where('id', $id)->update(['stock_qty' => 0, 'stock_value' => 0]);
        $purchase = ['request_key' => (string) Str::uuid(), 'date' => today()->toDateString(), 'payment' => 'cash',
            'items' => [['product_id' => $id, 'quantity' => '85', 'acquisition_cost' => 850001]]];
        $invalid = $purchase;
        $invalid['items'][0]['price'] = 10000;
        $this->withToken($token)->postJson('/api/v1/inventory/purchases', $invalid)->assertUnprocessable();
        $response = $this->withToken($token)->postJson('/api/v1/inventory/purchases', $purchase)->assertOk();
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 85000, 'stock_value' => 850001]);
        $this->assertDatabaseHas('transaction_items', ['transaction_id' => $response->json('transaction_id'),
            'acquisition_cost' => 850001, 'qty' => 85000, 'price' => 10000, 'cost' => 850001]);

        $purchase['request_key'] = (string) Str::uuid();
        $purchase['items'][0] = ['product_id' => $id, 'quantity' => '2', 'price' => 12000];
        $this->withToken($token)->postJson('/api/v1/inventory/purchases', $purchase)->assertOk();
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 87000, 'stock_value' => 874001]);
    }

    public function test_backup_keeps_mobile_receipts_and_restored_retry_does_not_duplicate_sale(): void
    {
        [$user, $device, $token] = $this->login();
        $sale = $this->sale($this->product());
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertCreated();
        $service = app(BackupService::class);
        $path = $service->create();
        try {
            $service->restore($path);
            $this->assertDatabaseCount('mobile_receipts', 1);
            $this->assertDatabaseCount('personal_access_tokens', 0);
            $token = $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'Password12345', 'device_id' => $device, 'device_name' => 'HP uji'])->assertOk()->json('token');
            $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertOk()->assertJsonPath('receipt.duplicate', true);
            $this->assertDatabaseCount('transactions', 1);
        } finally {
            File::delete($path);
        }
    }

    public function test_exact_integer_arithmetic_and_large_cost_ratio(): void
    {
        $this->assertSame(1250, Pos::quantity('1.250', 'kg'));
        $this->assertSame(37500, Pos::ratio(30000, 1250, 1000));
        $this->assertSame(333333333000, Pos::ratio(1000000000000, 333333333, 1000000000));
    }

    public function test_legacy_backup_can_be_restored_into_an_empty_mobile_schema(): void
    {
        $this->actingAs(User::factory()->create());
        $this->product();
        $service = app(BackupService::class);
        $path = $service->create();
        try {
            $envelope = json_decode(gzdecode(File::get($path)), true);
            $data = json_decode($envelope['payload'], true);
            $data['version'] = 1;
            unset($data['tables']['mobile_devices'], $data['tables']['mobile_receipts'], $data['tables']['product_grades']);
            unset($data['tables']['products'][0]['minimum_sale_price']);
            foreach ($data['tables']['users'] as &$user) {
                unset($user['mobile_role']);
            }
            unset($user);
            $payload = json_encode($data, JSON_THROW_ON_ERROR);
            File::put($path, gzencode(json_encode(['checksum' => hash('sha256', $payload), 'payload' => $payload])));
            $service->restore($path);
            $this->assertDatabaseCount('products', 1);
            $this->assertSame('owner', User::first()->mobile_role);
        } finally {
            File::delete($path);
        }
    }

    public function test_legacy_backup_does_not_erase_existing_mobile_idempotency_receipts(): void
    {
        [, , $token] = $this->login();
        $sale = $this->sale($this->product());
        $this->withToken($token)->postJson('/api/v1/sales', $sale)->assertCreated();
        $service = app(BackupService::class);
        $path = $service->create();
        try {
            $envelope = json_decode(gzdecode(File::get($path)), true);
            $data = json_decode($envelope['payload'], true);
            $data['version'] = 1;
            unset($data['tables']['mobile_devices'], $data['tables']['mobile_receipts'], $data['tables']['product_grades']);
            $payload = json_encode($data, JSON_THROW_ON_ERROR);
            File::put($path, gzencode(json_encode(['checksum' => hash('sha256', $payload), 'payload' => $payload])));
            try {
                $service->restore($path);
                $this->fail('Legacy restore should not erase mobile receipts');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('receipt mobile', $error->getMessage());
            }
            $this->assertDatabaseCount('mobile_receipts', 1);
            $this->assertDatabaseCount('transactions', 1);
        } finally {
            File::delete($path);
        }
    }
}
