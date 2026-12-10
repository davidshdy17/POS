<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ReportService;
use App\Support\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class FlexiblePricingTest extends TestCase
{
    use RefreshDatabase;

    private int $mango;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        $this->mango = Store::table('products', (int) (auth()->user()?->store_owner_id ?? auth()->id() ?? User::firstOrFail()->id))->insertGetId([
            'sku' => 'MNG-TEST', 'name' => 'Mangga', 'unit' => 'kg', 'price' => 15000,
            'minimum_sale_price' => 11000, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function grade(string $name, int $price): int
    {
        $this->post("/produk/{$this->mango}/grade", ['name' => $name, 'price' => $price, 'active' => 1])
            ->assertSessionHasNoErrors()->assertRedirect();

        return (int) DB::table('product_grades')->where('product_id', $this->mango)->where('name', $name)->value('id');
    }

    private function checkoutData(string $type, array $lines): array
    {
        return [
            'type' => $type, 'date' => today()->toDateString(), 'request_key' => (string) Str::uuid(),
            'payment' => 'transfer', 'items' => array_map(fn (array $line) => ['product_id' => $this->mango] + $line, $lines),
        ];
    }

    private function checkout(string $type, array $lines): int
    {
        $data = $this->checkoutData($type, $lines);
        $this->post('/transaksi', $data)->assertSessionHasNoErrors()->assertRedirect();

        return (int) DB::table('transactions')->where('request_key', $data['request_key'])->value('id');
    }

    public function test_85_kg_bulk_purchase_and_two_grades_share_stock_and_preserve_receipt_and_profit(): void
    {
        $big = $this->grade('Besar', 18000);
        $small = $this->grade('Kecil', 12000);
        $this->get('/kasir')->assertOk()->assertSee('Besar')->assertSee('Kecil');
        $this->get('/pembelian')->assertOk()->assertSee('Borongan', false);

        $purchase = $this->checkout('purchase', [['quantity' => '85', 'acquisition_cost' => 850000]]);
        $this->assertDatabaseHas('transaction_items', ['transaction_id' => $purchase, 'qty' => 85000,
            'price' => 10000, 'acquisition_cost' => 850000, 'total' => 850000, 'grade_id' => null]);
        $this->assertDatabaseHas('stock_movements', ['transaction_id' => $purchase, 'qty' => 85000, 'value' => 850000]);
        $this->assertDatabaseHas('products', ['id' => $this->mango, 'stock_qty' => 85000, 'stock_value' => 850000]);
        $sale = $this->checkout('sale', [
            ['quantity' => '2', 'grade_id' => $big], ['quantity' => '1.5', 'grade_id' => $small],
        ]);
        $this->assertDatabaseHas('transactions', ['id' => $sale, 'total' => 54000, 'cost' => 35000]);
        $this->assertDatabaseHas('transaction_items', ['transaction_id' => $sale, 'grade_id' => $big,
            'grade_name' => 'Besar', 'qty' => 2000, 'price' => 18000, 'total' => 36000, 'cost' => 20000]);
        $this->assertDatabaseHas('transaction_items', ['transaction_id' => $sale, 'grade_id' => $small,
            'grade_name' => 'Kecil', 'qty' => 1500, 'price' => 12000, 'total' => 18000, 'cost' => 15000]);
        $this->assertDatabaseHas('products', ['id' => $this->mango, 'stock_qty' => 81500, 'stock_value' => 815000]);

        $this->put("/produk/{$this->mango}/grade/$big", ['name' => 'Jumbo', 'price' => 25000, 'active' => 0])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->get("/transaksi/$sale")->assertOk()->assertSee('Besar')->assertSee('Kecil')->assertSee('Rp 18.000')->assertDontSee('Jumbo');
        $this->get('/laporan')->assertOk()->assertSee('Penjualan per grade')->assertSee('Besar')->assertSee('Kecil');
        $this->get('/kasir')->assertOk()->assertDontSee('Jumbo');
        $this->post('/transaksi', $this->checkoutData('sale', [['quantity' => '1', 'grade_id' => $big]]))->assertSessionHasErrors();
        $summary = app(ReportService::class)->summary(today()->toDateString(), today()->toDateString());
        $this->assertSame(19000, $summary['gross']);
        $this->assertSame(-796000, $summary['cashflow']);
    }

    public function test_custom_price_below_owner_floor_requires_a_reason_and_keeps_catalogue_prices(): void
    {
        $big = $this->grade('Besar', 18000);
        $this->checkout('purchase', [['quantity' => '10', 'price' => 10000]]);
        $line = ['quantity' => '1.250', 'grade_id' => $big, 'custom_price' => 10000];
        $this->post('/transaksi', $this->checkoutData('sale', [$line]))->assertSessionHasErrors();
        $this->assertDatabaseHas('products', ['id' => $this->mango, 'stock_qty' => 10000, 'stock_value' => 100000]);
        $sale = $this->checkout('sale', [$line + ['price_override_reason' => 'Harga promo pelanggan']]);
        $this->assertDatabaseHas('transaction_items', ['transaction_id' => $sale, 'qty' => 1250, 'price' => 10000,
            'total' => 12500, 'is_custom_price' => true, 'price_override_reason' => 'Harga promo pelanggan']);
        $this->assertDatabaseHas('products', ['id' => $this->mango, 'price' => 15000]);
        $this->assertDatabaseHas('product_grades', ['id' => $big, 'price' => 18000]);
        $default = $this->checkout('sale', [['quantity' => '1']]);
        $this->assertDatabaseHas('transaction_items', ['transaction_id' => $default, 'price' => 15000, 'is_custom_price' => false]);
    }

    public function test_two_lines_cannot_oversell_shared_stock_and_a_stale_price_requires_a_retry(): void
    {
        $big = $this->grade('Besar', 18000);
        $small = $this->grade('Kecil', 12000);
        $this->checkout('purchase', [['quantity' => '3', 'acquisition_cost' => 30000]]);
        $this->post('/transaksi', $this->checkoutData('sale', [
            ['quantity' => '2', 'grade_id' => $big], ['quantity' => '1.5', 'grade_id' => $small],
        ]))->assertSessionHasErrors();
        $this->post('/transaksi', $this->checkoutData('sale', [
            ['quantity' => '1', 'grade_id' => $big, 'expected_price' => 16000],
        ]))->assertSessionHasErrors();
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('products', ['id' => $this->mango, 'stock_qty' => 3000, 'stock_value' => 30000]);
    }

    public function test_cost_from_multiple_lots_stays_exact_and_bulk_cancellation_reverses_exact_cost(): void
    {
        $this->checkout('purchase', [['quantity' => '2', 'price' => 10000]]);
        $lot = $this->checkout('purchase', [['quantity' => '3', 'acquisition_cost' => 40001]]);
        $this->assertDatabaseHas('transaction_items', ['transaction_id' => $lot, 'price' => 13334, 'total' => 40001]);
        $this->post("/pembelian/$lot/batalkan", ['cancellation_reason' => 'Nota biaya borongan salah'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $this->mango, 'stock_qty' => 2000, 'stock_value' => 20000]);
        $this->checkout('purchase', [['quantity' => '3', 'acquisition_cost' => 40001]]);
        $sale = $this->checkout('sale', [['quantity' => '2'], ['quantity' => '3', 'custom_price' => 14000]]);
        $this->assertDatabaseHas('transactions', ['id' => $sale, 'cost' => 60001, 'total' => 72000]);
        $this->assertDatabaseHas('products', ['id' => $this->mango, 'stock_qty' => 0, 'stock_value' => 0]);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_stock_opname_records_difference_with_reason_and_rejects_stale_balance(): void
    {
        $this->checkout('purchase', [['quantity' => '25', 'acquisition_cost' => 250000]]);
        $data = ['product_id' => $this->mango, 'expected_stock_qty' => 25000, 'quantity' => '23.5',
            'date' => today()->toDateString(), 'note' => 'Hasil timbang stok fisik'];
        $this->post('/stok/opname', array_replace($data, ['note' => '']))->assertSessionHasErrors('note');
        $this->post('/stok/opname', $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->post('/stok/opname', $data)->assertSessionHasErrors();
        $this->assertDatabaseHas('stock_movements', ['product_id' => $this->mango, 'transaction_id' => null,
            'type' => 'adjustment', 'qty' => -1500, 'value' => -15000, 'balance' => 23500, 'note' => $data['note']]);
        $this->post('/stok/susut', array_replace($data, ['quantity' => '0.2', 'note' => 'Susut karena penguapan']))
            ->assertSessionHasNoErrors();
        $this->post('/stok/rusak', array_replace($data, ['quantity' => '0.3', 'note' => 'Buah rusak saat simpan']))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $this->mango, 'stock_qty' => 23000, 'stock_value' => 230000]);
        $this->assertDatabaseCount('transactions', 1);
        $summary = app(ReportService::class)->summary(today()->toDateString(), today()->toDateString());
        $this->assertSame(0, $summary['gross']);
        $this->assertSame(-15000, $summary['adjustment']);
        $this->assertSame(2000, $summary['shrinkage']);
        $this->assertSame(3000, $summary['waste']);
        $this->assertSame(-20000, $summary['net']);
        $this->assertSame(-250000, $summary['cashflow']);
        $this->get('/stok')->assertOk()->assertSee($data['note']);
        $this->assertStringContainsString('Susut karena penguapan', $this->get('/laporan/unduh')->assertOk()->streamedContent());
    }

    public function test_emptying_stock_records_remaining_cost_and_preserves_purchase_history(): void
    {
        $purchase = $this->checkout('purchase', [['quantity' => '2.375', 'acquisition_cost' => 40001]]);
        $this->get('/stok')->assertOk()->assertSee('data-stock-clear', false)->assertSee('Kosongkan stok');

        $date = today()->toDateString();
        $data = ['product_id' => $this->mango, 'quantity' => '0', 'expected_stock_qty' => 2375,
            'date' => $date, 'note' => 'Stok fisik sudah kosong'];
        $this->post('/stok/opname', array_replace($data, ['note' => '']))->assertSessionHasErrors('note');
        $this->post('/stok/opname', $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->post('/stok/opname', $data)->assertSessionHasErrors('expected_stock_qty');

        $this->assertDatabaseHas('products', ['id' => $this->mango, 'stock_qty' => 0, 'stock_value' => 0, 'active' => true]);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseHas('transactions', ['id' => $purchase, 'type' => 'purchase', 'total' => 40001]);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseHas('stock_movements', ['product_id' => $this->mango, 'transaction_id' => null,
            'type' => 'adjustment', 'qty' => -2375, 'value' => -40001, 'balance' => 0, 'note' => $data['note']]);
        $this->assertSame(-40001, app(ReportService::class)->summary($date, $date)['adjustment']);
        $this->get('/stok')->assertOk()->assertSee('Pengosongan stok')->assertSee($data['note']);
    }
}
