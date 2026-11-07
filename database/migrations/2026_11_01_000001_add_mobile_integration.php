<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('mobile_role', 20)->default('owner');
        });
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('mobile_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained();
            $table->string('name', 100);
            $table->string('primary_slot', 20)->nullable()->unique();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('mobile_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignUuid('device_id')->constrained('mobile_devices');
            $table->foreignId('user_id')->constrained();
            $table->foreignId('transaction_id')->unique()->constrained();
            $table->string('payload_hash', 64);
            $table->json('payload');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_receipts');
        Schema::dropIfExists('mobile_devices');
        Schema::dropIfExists('personal_access_tokens');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('mobile_role'));
    }
};
