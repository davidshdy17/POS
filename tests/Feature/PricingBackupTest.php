<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use App\Services\InventoryService;
use App\Support\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class PricingBackupTest extends TestCase
{
    use RefreshDatabase;

    private function product(?int $floor = null): int
    {
        return Store::table('products', (int) (auth()->user()?->store_owner_id ?? auth()->id() ?? User::firstOrFail()->id))->insertGetId([
            'sku' => 'MNG', 'name' => 'Mangga', 'price' => 15000, 'minimum_sale_price' => $floor,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function transact(User $owner, string $type, array $item): int
    {
        return app(InventoryService::class)->transact([
            'type' => $type, 'date' => today()->toDateString(), 'request_key' => (string) Str::uuid(),
            'payment' => 'transfer', 'items' => [$item],
        ], $owner->id);
    }

    public function test_backup_roundtrip_preserves_grading_and_exact_acquisition_cost(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $product = $this->product(16000);
        $grade = Store::table('product_grades', (int) (auth()->user()?->store_owner_id ?? auth()->id() ?? User::firstOrFail()->id))->insertGetId([
            'product_id' => $product, 'name' => 'Besar', 'price' => 18000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $purchase = $this->transact($owner, 'purchase', ['product_id' => $product, 'quantity' => '85', 'acquisition_cost' => 850003]);
        $sale = $this->transact($owner, 'sale', ['product_id' => $product, 'grade_id' => $grade, 'quantity' => '2',
            'custom_price' => 15500, 'price_override_reason' => 'Kesepakatan pelanggan']);

        DB::table('product_grades')->where('id', $grade)->update(['name' => 'Jumbo', 'active' => false]);
        $backups = app(BackupService::class);
        $path = $backups->create();
        try {
            DB::table('products')->where('id', $product)->update(['minimum_sale_price' => 20000]);
            DB::table('product_grades')->where('id', $grade)->update(['name' => 'Grade berubah']);
            $backups->restore($path);

            $this->assertDatabaseHas('products', ['id' => $product, 'minimum_sale_price' => 16000, 'stock_qty' => 83000, 'stock_value' => 830003]);
            $this->assertDatabaseHas('product_grades', ['id' => $grade, 'name' => 'Jumbo', 'active' => false]);
            $this->assertDatabaseHas('transaction_items', ['transaction_id' => $sale, 'grade_id' => $grade,
                'grade_name' => 'Besar', 'price' => 15500, 'is_custom_price' => true, 'price_override_reason' => 'Kesepakatan pelanggan']);
            $this->assertDatabaseHas('transaction_items', ['transaction_id' => $purchase, 'price' => 10000, 'total' => 850003, 'acquisition_cost' => 850003]);
        } finally {
            File::delete($path);
        }
    }

    public function test_pregrading_backup_restores_into_upgraded_schema(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $product = $this->product();
        $purchase = $this->transact($owner, 'purchase', ['product_id' => $product, 'quantity' => '2', 'price' => 10000]);

        $backups = app(BackupService::class);
        $path = $backups->create();
        try {
            $envelope = json_decode(gzdecode(File::get($path)), true, 512, JSON_THROW_ON_ERROR);
            $backup = json_decode($envelope['payload'], true, 512, JSON_THROW_ON_ERROR);
            $backup['version'] = 2;
            unset($backup['tables']['product_grades'], $backup['tables']['products'][0]['minimum_sale_price']);
            foreach (['grade_id', 'grade_name', 'is_custom_price', 'price_override_reason', 'acquisition_cost'] as $column) {
                unset($backup['tables']['transaction_items'][0][$column]);
            }
            $payload = json_encode($backup, JSON_THROW_ON_ERROR);
            File::put($path, gzencode(json_encode(['checksum' => hash('sha256', $payload), 'payload' => $payload], JSON_THROW_ON_ERROR)));

            $backups->restore($path);
            $this->assertDatabaseCount('product_grades', 0);
            $this->assertDatabaseHas('products', ['id' => $product, 'stock_qty' => 2000, 'minimum_sale_price' => null]);
            $this->assertDatabaseHas('transaction_items', ['transaction_id' => $purchase, 'grade_id' => null, 'is_custom_price' => false, 'acquisition_cost' => null]);
        } finally {
            File::delete($path);
        }
    }
}
