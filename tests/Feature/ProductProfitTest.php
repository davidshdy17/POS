<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\InventoryService;
use App\Services\ReportService;
use App\Support\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductProfitTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $sku, int $price = 30000, string $unit = 'kg'): int
    {
        return Store::table('products')->insertGetId(['sku' => $sku, 'name' => $sku, 'price' => $price, 'unit' => $unit,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function transact(string $type, array $items, int $discount = 0): int
    {
        return app(InventoryService::class)->transact(['type' => $type, 'date' => today()->toDateString(),
            'request_key' => (string) Str::uuid(), 'payment' => 'transfer', 'discount' => $discount,
            'items' => $items], auth()->id());
    }

    public function test_profit_includes_exact_discount_historical_cogs_waste_and_stock_adjustment(): void
    {
        $this->actingAs(User::factory()->create());
        $apple = $this->product('Apel');
        $mango = $this->product('Mangga', 10000);
        $idle = $this->product('Jeruk');
        $this->transact('purchase', [['product_id' => $apple, 'quantity' => 10, 'price' => 20000],
            ['product_id' => $mango, 'quantity' => 10, 'price' => 15000]]);
        $this->transact('sale', [['product_id' => $apple, 'quantity' => 2], ['product_id' => $mango, 'quantity' => 1]], 7001);
        $inventory = app(InventoryService::class);
        $inventory->waste(['product_id' => $apple, 'quantity' => 1, 'date' => today()->toDateString(), 'note' => 'Buah busuk'], auth()->id());
        $inventory->shrinkage(['product_id' => $mango, 'quantity' => 1, 'date' => today()->toDateString(), 'note' => 'Susut timbangan'], auth()->id());
        $inventory->adjustStock(['product_id' => $apple, 'quantity' => 8, 'expected_stock_qty' => 7000,
            'date' => today()->toDateString(), 'note' => 'Hitung ulang stok'], auth()->id());
        Store::table('products')->where('id', $apple)->update(['price' => 99000, 'name' => 'Apel baru']);
        $reports = app(ReportService::class);
        $rows = $reports->productProfits(today()->toDateString(), today()->toDateString())->keyBy('id');
        $this->assertSame(7001, $rows->sum('discount'));
        $this->assertSame(53999, $rows[$apple]->revenue);
        $this->assertSame(40000, $rows[$apple]->cogs);
        $this->assertSame(13999, $rows[$apple]->profit);
        $this->assertSame(-21000, $rows[$mango]->profit);
        $this->assertFalse($rows[$idle]->activity);
        $summary = $reports->summary(today()->toDateString(), today()->toDateString());
        $this->assertSame($summary['revenue'], $rows->sum('revenue'));
        $this->assertSame($summary['net'] + $summary['expenses'], $rows->sum('profit'));
        $this->get('/laporan?product_id='.$apple)->assertOk()->assertSee('Apel baru')->assertSee('Rp 13.999');
        $this->get('/')->assertOk()->assertSee('sales-line')->assertDontSee('class="bar-chart"', false);
        $oldRows = $reports->productProfits(today()->subDay()->toDateString(), today()->subDay()->toDateString());
        $this->assertSame(0, $oldRows->sum('profit'));
    }

    public function test_rounding_allocation_reconciles_even_with_multiple_lines_of_the_same_product(): void
    {
        $this->actingAs(User::factory()->create());
        $id = $this->product('Pcs', 1, 'pcs');
        $other = $this->product('Lain', 1, 'pcs');
        $this->transact('purchase', [['product_id' => $id, 'quantity' => 3, 'price' => 1], ['product_id' => $other, 'quantity' => 1, 'price' => 1]]);
        $grade = Store::table('product_grades')->insertGetId(['product_id' => $id, 'name' => 'A', 'price' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->transact('sale', [['product_id' => $id, 'quantity' => 1], ['product_id' => $id, 'quantity' => 1, 'grade_id' => $grade], ['product_id' => $other, 'quantity' => 1]], 2);
        $rows = app(ReportService::class)->productProfits(today()->toDateString(), today()->toDateString());
        $this->assertSame(2, $rows->sum('discount'));
        $this->assertSame(1, $rows->sum('revenue'));
        $this->assertSame(-2, $rows->sum('profit'));
    }
}
