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
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class StoreIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name): int
    {
        return Store::table('products')->insertGetId(['sku' => 'SAME-SKU', 'name' => $name, 'price' => 30000,
            'stock_qty' => 10000, 'stock_value' => 200000, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_registration_creates_an_empty_private_store_and_rejects_invalid_registration(): void
    {
        $legacy = User::factory()->create();
        $this->actingAs($legacy);
        $this->product('Buah rahasia');
        $this->post('/logout');
        $this->get('/login')->assertSee('Daftar toko baru');
        $this->get('/daftar')->assertOk();
        $data = ['name' => 'Baru', 'email' => 'new@example.com', 'store_name' => 'Toko Baru',
            'password' => 'Password12345', 'password_confirmation' => 'wrong'];
        $this->post('/daftar', $data)->assertSessionHasErrors('password');
        $this->assertDatabaseCount('users', 1);
        $data['password_confirmation'] = $data['password'];
        $this->post('/daftar', $data)->assertRedirect('/');
        $this->assertAuthenticatedAs(User::where('email', 'new@example.com')->firstOrFail());
        $this->get('/')->assertOk()->assertSee('Toko Baru')->assertDontSee('Buah rahasia');
        $this->assertSame(0, Store::table('products')->count());
        $this->post('/produk', ['sku' => 'SAME-SKU', 'name' => 'Buah baru', 'category' => 'Buah',
            'unit' => 'kg', 'price' => 10000, 'minimum' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('products', 2);
    }

    public function test_private_ids_reports_settings_exports_and_backups_are_isolated(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->actingAs($first);
        $product = $this->product('Apel privat');
        Store::table('settings')->insert(['key' => 'store_name', 'value' => 'Toko Privat']);
        $key = (string) Str::uuid();
        $sale = ['type' => 'sale', 'date' => today()->toDateString(), 'request_key' => $key, 'payment' => 'transfer',
            'items' => [['product_id' => $product, 'quantity' => 1]]];
        $transaction = app(InventoryService::class)->transact($sale, $first->id);
        $this->post('/biaya', ['date' => today()->toDateString(), 'category' => 'Rahasia', 'description' => 'Biaya privat', 'amount' => 100]);
        $grade = Store::table('product_grades')->insertGetId(['product_id' => $product, 'name' => 'Privat', 'price' => 50000, 'created_at' => now(), 'updated_at' => now()]);
        $backup = app(BackupService::class)->create();
        try {
            $this->actingAs($second);
            foreach (['/', '/produk', '/stok', '/kasir', '/pembelian', '/transaksi', '/biaya', '/laporan', '/pengaturan'] as $path) {
                $this->get($path)->assertOk()->assertDontSee('Apel privat')->assertDontSee('Toko Privat')->assertDontSee('Biaya privat');
            }
            $this->get('/transaksi/'.$transaction)->assertNotFound();
            $this->get('/produk?edit='.$product)->assertNotFound();
            $this->put('/produk/'.$product, [])->assertNotFound();
            $this->delete('/produk/'.$product)->assertNotFound();
            $this->post('/produk/'.$product.'/grade', [])->assertNotFound();
            $this->post('/stok/rusak', ['product_id' => $product, 'quantity' => 1, 'date' => today()->toDateString(), 'note' => 'Uji stok'])->assertSessionHasErrors('product_id');
            $this->post('/transaksi', $sale)->assertSessionHasErrors('items.0.product_id');
            $this->get('/laporan?product_id='.$product)->assertSessionHasErrors('product_id');
            $this->assertStringNotContainsString('Biaya privat', $this->get('/laporan/unduh')->assertOk()->streamedContent());
            $this->get('/backup/unduh/'.basename($backup))->assertNotFound();
            $this->assertSame(0, app(ReportService::class)->summary(today()->toDateString(), today()->toDateString())['revenue']);
            $ownProduct = $this->product('Mangga sendiri');
            $this->put('/produk/'.$ownProduct.'/grade/'.$grade, ['name' => 'Ganti', 'price' => 1, 'active' => true])->assertNotFound();
            $this->post('/transaksi', array_replace($sale, ['items' => [['product_id' => $ownProduct, 'quantity' => 1, 'grade_id' => $grade]]]))->assertSessionHasErrors();
            $ownSale = app(InventoryService::class)->transact(array_replace($sale, ['items' => [['product_id' => $ownProduct, 'quantity' => 1]]]), $second->id);
            $this->assertNotSame($transaction, $ownSale);
            $this->put('/pengaturan', ['store_name' => 'Toko Kedua'])->assertSessionHasNoErrors();
            $ownBackup = app(BackupService::class)->create();
            try {
                $envelope = json_decode(gzdecode(File::get($ownBackup)), true);
                $payload = json_decode($envelope['payload'], true);
                $this->assertCount(1, $payload['tables']['users']);
                $this->assertCount(1, $payload['tables']['products']);
                $this->assertSame($second->id, $payload['tables']['products'][0]['owner_id']);
                $this->assertSame('Toko Kedua', $payload['store']['store_name']);
            } finally {
                File::delete($ownBackup);
            }
            $this->actingAs($first);
            $this->assertSame('Toko Privat', Store::table('settings')->where('key', 'store_name')->value('value'));
        } finally {
            File::delete($backup);
        }
    }

    public function test_mobile_accounts_have_independent_catalog_reports_and_primary_devices(): void
    {
        $first = User::factory()->create(['password' => 'Password12345']);
        $second = User::factory()->create(['password' => 'Password12345']);
        $this->actingAs($first);
        $product = $this->product('Buah mobile privat');
        $this->post('/logout');
        $tokens = [];
        foreach ([$first, $second] as $user) {
            $tokens[] = $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'Password12345',
                'device_id' => (string) Str::uuid(), 'device_name' => 'HP toko'])->assertOk()->json('token');
        }
        $this->withToken($tokens[1])->getJson('/api/v1/products')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($tokens[1])->getJson('/api/v1/reports/sales?from='.today()->toDateString().'&to='.today()->toDateString())
            ->assertOk()->assertJsonPath('summary.revenue', 0);
        $this->withToken($tokens[1])->postJson('/api/v1/sales', ['uuid' => (string) Str::uuid(), 'date' => today()->toDateString(),
            'payment' => 'transfer', 'discount' => 0, 'paid' => 30000,
            'items' => [['product_id' => $product, 'qty' => 1000, 'unit' => 'kg', 'price' => 30000]]])->assertConflict();
        $this->assertDatabaseHas('products', ['id' => $product, 'stock_qty' => 10000]);
    }

    public function test_legacy_migration_preserves_original_rows_and_assigns_them_to_the_existing_store(): void
    {
        $originalConnection = DB::getDefaultConnection();
        $originalSchema = Schema::getFacadeRoot();
        config(['database.connections.legacy_rehearsal' => config('database.connections.sqlite')]);
        config(['database.connections.legacy_rehearsal.database' => ':memory:']);
        DB::setDefaultConnection('legacy_rehearsal');
        Schema::swap(DB::connection()->getSchemaBuilder());
        try {
            $migrationPath = database_path('migrations');
            foreach (glob($migrationPath.'/*.php') as $path) {
                if (! str_contains($path, 'isolate_store_data')) {
                    (require $path)->up();
                }
            }
            $owner = User::factory()->create();
            $cashier = User::factory()->create(['mobile_role' => 'cashier']);
            $product = DB::table('products')->insertGetId(['sku' => 'LEGACY', 'name' => 'Buah lama', 'price' => 30000, 'stock_qty' => 9000, 'stock_value' => 180000]);
            $transaction = DB::table('transactions')->insertGetId(['reference' => (string) Str::uuid(), 'request_key' => (string) Str::uuid(),
                'type' => 'sale', 'date' => today()->toDateString(), 'subtotal' => 30000, 'total' => 29000, 'discount' => 1000, 'cost' => 20000, 'user_id' => $owner->id]);
            DB::table('transaction_items')->insert(['transaction_id' => $transaction, 'product_id' => $product, 'name' => 'Nama historis', 'unit' => 'kg', 'qty' => 1000, 'price' => 30000, 'total' => 30000, 'cost' => 20000]);
            DB::table('stock_movements')->insert(['product_id' => $product, 'transaction_id' => $transaction, 'type' => 'sale', 'qty' => -1000, 'value' => -20000, 'balance' => 9000, 'date' => today()->toDateString(), 'user_id' => $owner->id]);
            DB::table('expenses')->insert(['date' => today()->toDateString(), 'category' => 'Lama', 'description' => 'Biaya lama', 'amount' => 100, 'user_id' => $owner->id]);
            DB::table('settings')->insert(['key' => 'store_name', 'value' => 'Toko Lama']);
            $before = [];
            foreach (['products', 'transactions', 'transaction_items', 'stock_movements', 'expenses', 'users'] as $table) {
                $before[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
            }
            (require $migrationPath.'/2026_11_26_000001_isolate_store_data.php')->up();
            foreach ($before as $table => $rows) {
                $after = DB::table($table)->orderBy('id')->get()->map(fn ($row) => collect((array) $row)->except(['owner_id', 'store_owner_id'])->all())->all();
                $this->assertSame($rows, $after, $table.' changed historical data');
            }
            $this->assertSame($owner->id, (int) DB::table('users')->where('id', $cashier->id)->value('store_owner_id'));
            $this->assertSame('Toko Lama', Store::table('settings', $owner->id)->where('key', 'store_name')->value('value'));
            $this->assertSame(1, Store::table('products', $owner->id)->count());
            $newOwner = User::factory()->create();
            $this->assertSame(0, Store::table('products', $newOwner->id)->count());
        } finally {
            DB::setDefaultConnection($originalConnection);
            Schema::swap($originalSchema);
            DB::purge('legacy_rehearsal');
        }
    }
}
