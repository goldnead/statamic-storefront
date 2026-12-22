<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storefront_stock_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('email', 255);
            $table->string('handle', 191);
            $table->string('site')->nullable();
            $table->string('locale', 10);
            $table->char('token_hash', 64)->unique();
            $table->text('page_url')->nullable();
            $table->timestamp('confirmed_at')->nullable()->index();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamps();
            $table->unique(['email', 'handle']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storefront_stock_alerts');
    }
};
