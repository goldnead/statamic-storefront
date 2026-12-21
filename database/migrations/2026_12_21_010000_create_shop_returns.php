<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('withdrawal_id')->nullable()->unique();
            $table->string('status')->default('announced');
            $table->string('user_id')->nullable();
            $table->text('note')->nullable();
            $table->string('request_key', 64)->nullable()->unique();
            $table->timestamp('refund_requested_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
        });

        Schema::create('shop_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('return_id')->constrained('shop_returns');
            $table->unsignedBigInteger('payment_item_id');
            $table->string('sku', 191);
            $table->unsignedInteger('quantity');
            $table->boolean('resellable');
            $table->unsignedInteger('restocked_quantity')->nullable();
            $table->timestamps();
            $table->unique(['return_id', 'payment_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_return_lines');
        Schema::dropIfExists('shop_returns');
    }
};
