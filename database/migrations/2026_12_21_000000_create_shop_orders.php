<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_id')->unique();
            $table->string('status')->default('paid');
            $table->timestamp('shipped_at')->nullable();
            $table->string('carrier', 64)->nullable();
            $table->string('tracking_number', 128)->nullable();
            $table->string('tracking_url', 2048)->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('shop_order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders');
            $table->string('from');
            $table->string('to');
            $table->string('user_id')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_order_events');
        Schema::dropIfExists('shop_orders');
    }
};
