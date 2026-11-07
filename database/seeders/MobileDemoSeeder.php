<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MobileDemoSeeder extends Seeder
{
    public function run(): void
    {
        $database = (string) DB::connection()->getDatabaseName();
        if (! str_starts_with($database, 'pos_mobile_test_') || DB::table('users')->exists() || DB::table('products')->exists()) {
            throw new RuntimeException('Seeder hanya untuk database uji baru berawalan pos_mobile_test_.');
        }
        User::factory()->create(['name' => 'Pemilik Uji', 'email' => 'mobile-test@example.test', 'password' => 'DemoMobile12345']);
        DB::table('products')->insert(['sku' => 'DEMO-APEL', 'name' => 'Apel Fuji Uji', 'category' => 'Buah', 'unit' => 'kg',
            'price' => 30000, 'stock_qty' => 100000, 'stock_value' => 2000000, 'minimum_qty' => 5000,
            'created_at' => now(), 'updated_at' => now()]);
    }
}
