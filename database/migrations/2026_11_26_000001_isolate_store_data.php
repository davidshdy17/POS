<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = ['products', 'transactions', 'transaction_items', 'stock_movements', 'expenses', 'product_grades', 'mobile_devices', 'mobile_receipts'];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('store_owner_id')->nullable()->constrained('users');
        });
        $legacyOwner = DB::table('users')->where('mobile_role', 'owner')->orderBy('id')->value('id')
            ?? DB::table('users')->orderBy('id')->value('id');
        if ($legacyOwner) {
            DB::table('users')->update(['store_owner_id' => $legacyOwner]);
        }
        foreach ($this->tables as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('owner_id')->nullable()->constrained('users');
            });
            if ($legacyOwner) {
                DB::table($name)->update(['owner_id' => $legacyOwner]);
            }
        }
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['sku']);
            $table->unique(['owner_id', 'sku']);
        });
        Schema::table('mobile_devices', function (Blueprint $table) {
            $table->dropUnique(['primary_slot']);
            $table->unique(['owner_id', 'primary_slot']);
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(['request_key']);
            $table->unique(['owner_id', 'request_key']);
        });
        Schema::table('mobile_receipts', function (Blueprint $table) {
            $table->dropUnique(['uuid']);
            $table->unique(['owner_id', 'uuid']);
        });
        Schema::create('store_settings', function (Blueprint $table) {
            $table->foreignId('owner_id')->constrained('users');
            $table->string('key');
            $table->text('value')->nullable();
            $table->primary(['owner_id', 'key']);
        });
        if ($legacyOwner) {
            foreach (DB::table('settings')->get() as $setting) {
                DB::table('store_settings')->insert(['owner_id' => $legacyOwner, 'key' => $setting->key, 'value' => $setting->value]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Migrasi pemisahan toko tidak dapat di-rollback otomatis. Pulihkan backup database sebelum migrasi.');
    }
};
