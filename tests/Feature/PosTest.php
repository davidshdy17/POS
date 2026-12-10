<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use App\Services\ReportService;
use App\Support\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        return $user;
    }

    private function product(string $unit = 'kg'): int
    {
        return Store::table('products', (int) (auth()->user()?->store_owner_id ?? auth()->id() ?? User::firstOrFail()->id))->insertGetId(['sku' => (string) Str::uuid(), 'name' => 'Apel Fuji',
            'category' => 'Buah', 'unit' => $unit, 'price' => 30000, 'minimum_qty' => 5000,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function purchase(int $product, string $qty = '10', int $price = 20000): array
    {
        return ['type' => 'purchase', 'date' => today()->toDateString(), 'request_key' => (string) Str::uuid(),
            'payment' => 'cash', 'items' => [['product_id' => $product, 'quantity' => $qty, 'price' => $price]]];
    }

    private function sale(int $product, string $qty = '1'): array
    {
        return ['type' => 'sale', 'date' => today()->toDateString(), 'request_key' => (string) Str::uuid(),
            'payment' => 'cash', 'paid' => 1000000, 'discount' => 0, 'items' => [['product_id' => $product, 'quantity' => $qty]]];
    }

    private function transactionId(string $requestKey): int
    {
        return (int) DB::table('transactions')->where('request_key', $requestKey)->value('id');
    }

    public function test_guest_must_login_and_first_owner_can_set_up_once(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('Mulai dari toko Anda');
        $this->post('/setup', ['name' => 'Pemilik', 'store_name' => 'Toko Segar', 'email' => 'owner@example.com',
            'password' => 'Password12345', 'password_confirmation' => 'Password12345'])->assertRedirect('/');
        $this->assertAuthenticated();
        $this->post('/logout')->assertRedirect('/login');
        $this->post('/setup', [])->assertForbidden();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_login_and_password_update(): void
    {
        User::factory()->create(['email' => 'owner@example.com', 'password' => 'Password12345']);
        $this->post('/login', ['email' => 'owner@example.com', 'password' => 'incorrect'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => 'owner@example.com', 'password' => 'Password12345'])->assertRedirect('/');
        DB::table('sessions')->insert(['id' => 'other-device', 'user_id' => User::first()->id,
            'payload' => base64_encode(serialize([])), 'last_activity' => time()]);
        $this->put('/password', ['current_password' => 'incorrect', 'password' => 'NewPassword123', 'password_confirmation' => 'NewPassword123'])->assertSessionHasErrors('current_password');
        $this->put('/password', ['current_password' => 'Password12345', 'password' => 'NewPassword123', 'password_confirmation' => 'NewPassword123'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('NewPassword123', User::first()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device']);
    }

    public function test_all_authenticated_pages_render_empty_and_populated_states(): void
    {
        $this->owner();
        foreach (['/', '/produk', '/kasir', '/pembelian', '/stok', '/transaksi', '/biaya', '/laporan', '/pengaturan'] as $path) {
            $this->get($path)->assertOk();
        }
        $product = $this->product();
        $this->post('/transaksi', $this->purchase($product))->assertSessionHasNoErrors();
        $this->post('/transaksi', $this->sale($product))->assertSessionHasNoErrors();
        $receipts = DB::table('transactions')->pluck('id')->map(fn ($id) => '/transaksi/'.$id)->all();
        foreach (['/', '/produk', '/kasir', '/stok', '/transaksi', '/laporan', '/produk?edit='.$product, ...$receipts] as $path) {
            $this->get($path)->assertOk();
        }
    }

    public function test_purchase_sale_fractional_stock_discount_and_change(): void
    {
        $this->owner();
        $id = $this->product();
        $purchase = $this->purchase($id);
        $response = $this->post('/transaksi', $purchase);
        $response->assertRedirect('/transaksi/'.$this->transactionId($purchase['request_key']));
        $sale = $this->sale($id, '1.250');
        $sale['discount'] = 2500;
        $sale['paid'] = 50000;
        $response = $this->post('/transaksi', $sale);
        $saleId = $this->transactionId($sale['request_key']);
        $response->assertRedirect('/transaksi/'.$saleId);
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 8750, 'stock_value' => 175000]);
        $this->assertDatabaseHas('transactions', ['id' => $saleId, 'total' => 35000, 'cost' => 25000, 'paid' => 50000]);
        $this->get('/transaksi/'.$saleId)->assertSee('Rp 15.000');
    }

    public function test_weighted_cost_updates_without_changing_historical_profit(): void
    {
        $this->owner();
        $id = $this->product();
        $this->post('/transaksi', $this->purchase($id, '2', 10000));
        $this->post('/transaksi', $this->purchase($id, '2', 20000));
        $sale = $this->sale($id);
        $this->post('/transaksi', $sale);
        $this->post('/transaksi', $this->purchase($id, '1', 50000));
        $this->assertDatabaseHas('transactions', ['id' => $this->transactionId($sale['request_key']), 'cost' => 15000]);
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 4000, 'stock_value' => 95000]);
    }

    public function test_selling_last_fraction_removes_all_remaining_cost(): void
    {
        $this->owner();
        $id = $this->product();
        $this->post('/transaksi', $this->purchase($id, '1', 10001));
        foreach (['0.333', '0.333', '0.334'] as $qty) {
            $this->post('/transaksi', $this->sale($id, $qty))->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 0, 'stock_value' => 0]);
        $this->assertSame(10001, (int) DB::table('transactions')->where('type', 'sale')->sum('cost'));
    }

    public function test_inactive_products_cannot_be_sold(): void
    {
        $this->owner();
        $id = $this->product();
        $this->post('/transaksi', $this->purchase($id));
        DB::table('products')->where('id', $id)->update(['active' => false]);
        $this->post('/transaksi', $this->sale($id))->assertSessionHasErrors('items');
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_only_owner_can_delete_an_unused_empty_product_and_its_grades(): void
    {
        $owner = $this->owner();
        $product = $this->product();
        $this->post('/logout');
        $this->delete('/produk/'.$product)->assertRedirect('/login');
        $this->actingAs(User::factory()->create(['mobile_role' => 'cashier']));
        $this->delete('/produk/'.$product)->assertForbidden();

        $this->actingAs($owner);
        $this->post("/produk/{$product}/grade", ['name' => 'Besar', 'price' => 32000, 'active' => 1])->assertSessionHasNoErrors();
        $this->get('/produk?status=empty')->assertOk()->assertSee('Hapus dari daftar');
        $this->delete('/produk/'.$product)->assertRedirect('/produk')->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('products', ['id' => $product]);
        $this->assertDatabaseMissing('product_grades', ['product_id' => $product]);
    }

    public function test_sold_out_product_is_archived_and_can_be_reactivated(): void
    {
        $this->owner();
        $product = $this->product();
        $sku = DB::table('products')->where('id', $product)->value('sku');
        $purchase = $this->purchase($product, '1');
        $this->post('/transaksi', $purchase)->assertSessionHasNoErrors();
        $this->get('/produk')->assertOk()->assertDontSee('Hapus dari daftar');
        $this->delete('/produk/'.$product)->assertSessionHasErrors('product');
        $this->assertDatabaseHas('products', ['id' => $product, 'active' => true, 'stock_qty' => 1000]);

        $sale = $this->sale($product);
        $this->post('/transaksi', $sale)->assertSessionHasNoErrors();
        $this->delete('/produk/'.$product)->assertRedirect('/produk')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $product, 'active' => false, 'stock_qty' => 0, 'stock_value' => 0]);
        $this->assertDatabaseCount('transaction_items', 2);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->get('/transaksi/'.$this->transactionId($sale['request_key']))->assertOk()->assertSee('Apel Fuji');
        $this->get('/produk?status=empty')->assertOk()->assertDontSee($sku);
        $this->get('/pembelian')->assertOk()->assertDontSee($sku);
        $this->get('/produk?status=archived')->assertOk()->assertSee('Arsip produk')->assertSee($sku);

        $this->put('/produk/'.$product, ['name' => 'Apel Fuji', 'sku' => $sku, 'category' => 'Buah',
            'unit' => 'kg', 'price' => 30000, 'minimum' => 5, 'active' => 1])->assertSessionHasNoErrors();
        $this->get('/produk')->assertOk()->assertSee($sku);
        $this->get('/produk?status=archived')->assertOk()->assertDontSee($sku);
    }

    public function test_product_with_only_stock_movements_is_archived(): void
    {
        $this->owner();
        $product = $this->product();
        $this->post('/stok/opname', ['product_id' => $product, 'quantity' => 0, 'expected_stock_qty' => 0,
            'date' => today()->toDateString(), 'note' => 'Stok fisik kosong'])->assertSessionHasNoErrors();
        $this->delete('/produk/'.$product)->assertRedirect('/produk')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $product, 'active' => false]);
        $this->assertDatabaseHas('stock_movements', ['product_id' => $product, 'note' => 'Stok fisik kosong']);
    }

    public function test_overselling_rolls_back_all_lines(): void
    {
        $this->owner();
        $a = $this->product();
        $b = $this->product();
        $this->post('/transaksi', $this->purchase($a));
        $this->post('/transaksi', $this->purchase($b, '1'));
        $sale = $this->sale($a);
        $sale['items'][] = ['product_id' => $b, 'quantity' => '2'];
        $this->post('/transaksi', $sale)->assertSessionHasErrors('items');
        $this->assertDatabaseHas('products', ['id' => $a, 'stock_qty' => 10000]);
        $this->assertDatabaseCount('transactions', 2);
    }

    public function test_repeated_checkout_does_not_duplicate_sale(): void
    {
        $this->owner();
        $id = $this->product();
        $this->post('/transaksi', $this->purchase($id));
        $sale = $this->sale($id);
        $first = $this->post('/transaksi', $sale);
        $saleId = $this->transactionId($sale['request_key']);
        $first->assertRedirect('/transaksi/'.$saleId);
        $this->post('/transaksi', $sale)->assertRedirect('/transaksi/'.$saleId);
        $this->assertDatabaseCount('transactions', 2);
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 9000]);
    }

    public function test_cash_shortfall_excess_discount_and_duplicate_product_are_rejected(): void
    {
        $this->owner();
        $id = $this->product();
        $this->post('/transaksi', $this->purchase($id));
        $sale = $this->sale($id);
        $sale['paid'] = 100;
        $this->post('/transaksi', $sale)->assertSessionHasErrors('paid');
        $sale = $this->sale($id);
        $sale['discount'] = 99999;
        $this->post('/transaksi', $sale)->assertSessionHasErrors('discount');
        $sale = $this->sale($id);
        $sale['items'][] = $sale['items'][0];
        $this->post('/transaksi', $sale)->assertSessionHasErrors('items');
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_sale_price_is_taken_from_server_and_qris_is_fully_paid(): void
    {
        $this->owner();
        $id = $this->product();
        $this->post('/transaksi', $this->purchase($id));
        $sale = $this->sale($id);
        $sale['payment'] = 'qris';
        $sale['paid'] = 0;
        $sale['items'][0]['price'] = 1;
        $this->post('/transaksi', $sale)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['id' => $this->transactionId($sale['request_key']), 'total' => 30000, 'paid' => 30000]);
    }

    public function test_pcs_cannot_have_fractional_quantity(): void
    {
        $this->owner();
        $id = $this->product('pcs');
        $this->post('/transaksi', $this->purchase($id, '1.5'))->assertSessionHasErrors('quantity');
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_waste_decreases_stock_and_reports_cost_separately(): void
    {
        $this->owner();
        $id = $this->product();
        $this->post('/transaksi', $this->purchase($id));
        $this->post('/stok/rusak', ['product_id' => $id, 'quantity' => '0.5', 'date' => today()->toDateString(), 'note' => 'Busuk'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $id, 'stock_qty' => 9500, 'stock_value' => 190000]);
        $this->assertDatabaseHas('stock_movements', ['type' => 'waste', 'qty' => -500, 'value' => -10000]);
        $this->post('/stok/rusak', ['product_id' => $id, 'quantity' => '100', 'date' => today()->toDateString(), 'note' => 'Busuk'])->assertSessionHasErrors('quantity');
    }

    public function test_profit_and_cashflow_do_not_double_count_purchases(): void
    {
        $this->owner();
        $id = $this->product();
        $this->post('/transaksi', $this->purchase($id));
        $this->post('/transaksi', $this->sale($id, '2'));
        $this->post('/stok/rusak', ['product_id' => $id, 'quantity' => '0.5', 'date' => today()->toDateString(), 'note' => 'Busuk']);
        $this->post('/biaya', ['date' => today()->toDateString(), 'category' => 'Transportasi', 'description' => 'Ongkos', 'amount' => 5000]);
        $report = app(ReportService::class)->summary(today()->toDateString(), today()->toDateString());
        $this->assertSame(60000, $report['revenue']);
        $this->assertSame(40000, $report['cogs']);
        $this->assertSame(5000, $report['net']);
        $this->assertSame(-145000, $report['cashflow']);
    }

    public function test_product_edit_keeps_units_and_does_not_reset_stock(): void
    {
        $this->owner();
        $id = $this->product();
        $this->post('/transaksi', $this->purchase($id));
        $p = DB::table('products')->find($id);
        $this->put('/produk/'.$id, ['name' => 'Apel Baru', 'sku' => $p->sku, 'category' => 'Buah', 'price' => 32000,
            'unit' => 'pcs', 'minimum' => '2.5', 'active' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $id, 'unit' => 'kg', 'stock_qty' => 10000, 'minimum_qty' => 2500]);
    }

    public function test_reports_reject_inverted_dates_and_csv_neutralizes_formulas(): void
    {
        $this->owner();
        $id = $this->product();
        $purchase = $this->purchase($id);
        $purchase['party'] = '=DANGEROUS()';
        $this->post('/transaksi', $purchase);
        $this->get('/laporan?from=2026-10-29&to=2026-10-01')->assertRedirect();
        $response = $this->get('/laporan/unduh')->assertOk();
        $this->assertStringContainsString("'=DANGEROUS()", $response->streamedContent());
    }

    public function test_backup_roundtrip_preserves_data_without_google_secrets(): void
    {
        $this->owner();
        $id = $this->product();
        $this->post('/transaksi', $this->purchase($id));
        $backups = app(BackupService::class);
        $backups->setSecret('google_refresh_token', 'private-test-token');
        $path = $backups->create();
        try {
            $this->assertStringNotContainsString('private-test-token', gzdecode(File::get($path)));
            DB::table('products')->where('id', $id)->update(['name' => 'Changed']);
            $backups->restore($path);
            $this->assertDatabaseHas('products', ['id' => $id, 'name' => 'Apel Fuji', 'stock_qty' => 10000]);
            $this->assertDatabaseCount('transactions', 1);
        } finally {
            File::delete($path);
        }
    }

    public function test_backup_rejects_corruption_without_deleting_data(): void
    {
        $this->owner();
        $id = $this->product();
        $service = app(BackupService::class);
        $path = $service->create();
        try {
            $envelope = json_decode(gzdecode(File::get($path)), true);
            $envelope['payload'] .= 'corrupt';
            File::put($path, gzencode(json_encode($envelope)));
            try {
                $service->restore($path);
                $this->fail('Expected corruption to be rejected');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Checksum', $e->getMessage());
            }
            $this->assertDatabaseHas('products', ['id' => $id]);
        } finally {
            File::delete($path);
        }
    }

    public function test_google_upload_refreshes_token_and_uploads_backup(): void
    {
        $this->owner();
        $service = app(BackupService::class);
        foreach (['google_client_id' => 'test.apps.googleusercontent.com', 'google_client_secret' => 'secret', 'google_refresh_token' => 'refresh'] as $key => $value) {
            $service->setSecret($key, $value);
        }
        Http::preventStrayRequests();
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'access']),
            'www.googleapis.com/upload/drive/v3/files*' => Http::response(['id' => 'drive-file', 'name' => 'backup'])]);
        $path = $service->create();
        try {
            $this->assertSame('drive-file', $service->upload($path)['id']);
            Http::assertSentCount(2);
            $this->assertDatabaseHas('store_settings', ['key' => 'last_cloud_backup', 'owner_id' => auth()->id()]);
        } finally {
            File::delete($path);
        }
        $this->get('/backup/google/callback?state=invalid&code=bad')->assertForbidden();
    }
}
