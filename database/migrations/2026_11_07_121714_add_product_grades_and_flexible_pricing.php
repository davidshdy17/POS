<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('minimum_sale_price')->nullable();
        });

        Schema::create('product_grades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained();
            $table->string('name', 80);
            $table->unsignedBigInteger('price');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['product_id', 'name']);
        });

        Schema::table('transaction_items', function (Blueprint $table) {
            $table->foreignId('grade_id')->nullable()->constrained('product_grades');
            $table->string('grade_name', 80)->nullable();
            $table->boolean('is_custom_price')->default(false);
            $table->text('price_override_reason')->nullable();
            $table->unsignedBigInteger('acquisition_cost')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transaction_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('grade_id');
            $table->dropColumn(['grade_name', 'is_custom_price', 'price_override_reason', 'acquisition_cost']);
        });

        Schema::dropIfExists('product_grades');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('minimum_sale_price'));
    }
};
