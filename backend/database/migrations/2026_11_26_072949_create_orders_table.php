<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();

            // Relasi ke transaksi checkout utama
            $table->foreignId('order_group_id')
                ->constrained('order_groups')
                ->restrictOnDelete();

            // Toko yang menerima pesanan
            $table->foreignId('store_id')
                ->constrained('stores')
                ->restrictOnDelete();

            // Snapshot nama toko saat pesanan dibuat
            $table->string('store_name');

            // Nomor pesanan individual
            $table->string('order_number', 50)->unique();

            // Status pemrosesan pesanan
            $table->string('status', 30)->default('pending');

            // Ringkasan nilai pesanan per toko
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('shipping_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);

            // Informasi pengiriman
            $table->string('shipping_method', 100)->nullable();
            $table->string('tracking_number', 100)->nullable();
            $table->jsonb('shipping_address')->nullable();

            // Waktu perubahan status
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index(['order_group_id', 'status']);
            $table->index(['store_id', 'status']);
            $table->index(['store_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
