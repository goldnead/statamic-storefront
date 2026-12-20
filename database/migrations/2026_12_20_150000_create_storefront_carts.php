<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storefront_carts', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->string('user_id')->nullable()->index();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
        Schema::create('storefront_cart_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained('storefront_carts')->cascadeOnDelete();
            $table->string('handle', 191);
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->unique(['cart_id', 'handle']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storefront_cart_lines');
        Schema::dropIfExists('storefront_carts');
    }
};
