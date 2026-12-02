<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();

            // Relasi ke pesanan toko
            $table->foreignId('order_id')
                ->constrained('orders')
                ->restrictOnDelete();

            // Referensi produk dan varian (boleh null jika sudah tidak tersedia)
            $table->foreignId('product_id')
                ->nullable()
                ->constrained('products')
                ->nullOnDelete();

            $table->foreignId('product_variant_id')
                ->nullable()
                ->constrained('product_variants')
                ->nullOnDelete();

            // Snapshot informasi produk
            $table->string('product_name');
            $table->string('product_sku', 100)->nullable();
            $table->string('variant_name')->nullable();
            $table->string('variant_sku', 100)->nullable();
            $table->jsonb('variant_attributes')->nullable();
            $table->string('product_image')->nullable();

            // Harga dan kuantitas ketika checkout
            $table->decimal('unit_price', 15, 2);
            $table->unsignedInteger('quantity');
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2);
            $table->decimal('total', 15, 2);

            // Snapshot berat produk
            $table->decimal('unit_weight', 10, 3)->nullable();
            $table->decimal('total_weight', 10, 3)->nullable();

            $table->timestamps();

            $table->index(['order_id', 'created_at']);
            $table->index('product_id');
            $table->index('product_variant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
