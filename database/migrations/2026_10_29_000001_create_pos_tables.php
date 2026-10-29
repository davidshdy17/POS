<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('sku')->unique();
            $t->string('name');
            $t->string('category')->default('Buah');
            $t->string('unit')->default('kg');
            $t->unsignedBigInteger('price');
            $t->unsignedBigInteger('stock_qty')->default(0);
            $t->unsignedBigInteger('stock_value')->default(0);
            $t->unsignedBigInteger('minimum_qty')->default(5000);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('transactions', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->uuid('request_key')->unique();
            $t->string('type')->index();
            $t->date('date')->index();
            $t->string('party')->nullable();
            $t->string('payment')->default('cash');
            $t->unsignedBigInteger('subtotal');
            $t->unsignedBigInteger('discount')->default(0);
            $t->unsignedBigInteger('total');
            $t->unsignedBigInteger('paid')->default(0);
            $t->unsignedBigInteger('cost')->default(0);
            $t->text('note')->nullable();
            $t->foreignId('user_id')->constrained();
            $t->timestamps();
        });
        Schema::create('transaction_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('transaction_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->string('name');
            $t->string('unit');
            $t->unsignedBigInteger('qty');
            $t->unsignedBigInteger('price');
            $t->unsignedBigInteger('total');
            $t->unsignedBigInteger('cost');
            $t->timestamps();
        });
        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('transaction_id')->nullable()->constrained();
            $t->string('type');
            $t->bigInteger('qty');
            $t->bigInteger('value');
            $t->unsignedBigInteger('balance');
            $t->date('date')->index();
            $t->text('note')->nullable();
            $t->foreignId('user_id')->constrained();
            $t->timestamps();
        });
        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->date('date')->index();
            $t->string('category');
            $t->string('description');
            $t->unsignedBigInteger('amount');
            $t->foreignId('user_id')->constrained();
            $t->timestamps();
        });
        Schema::create('settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->text('value')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['settings', 'expenses', 'stock_movements', 'transaction_items', 'transactions', 'products'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
