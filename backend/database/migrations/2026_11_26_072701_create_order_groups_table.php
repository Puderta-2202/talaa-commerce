<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_groups', function (Blueprint $table) {
            $table->id();

            // Customer pemilik transaksi
            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();

            // Nomor transaksi checkout
            $table->string('order_group_number', 50)->unique();

            // Total seluruh pesanan dalam checkout
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('shipping_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);

            // Status pembayaran
            $table->string('payment_status', 30)->default('unpaid');

            // Status keseluruhan transaksi
            $table->string('status', 30)->default('pending');

            // Informasi pembayaran
            $table->string('payment_method', 50)->nullable();
            $table->string('payment_reference', 100)->nullable();
            $table->timestamp('paid_at')->nullable();

            // Snapshot alamat pelanggan saat checkout
            $table->jsonb('billing_address')->nullable();
            $table->jsonb('shipping_address')->nullable();

            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['payment_status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_groups');
    }
};
