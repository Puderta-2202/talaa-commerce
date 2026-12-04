<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')
                ->nullable()
                ->constrained('product_variants')
                ->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamps();

            $table->index(['cart_id', 'product_id']);
        });

        DB::statement('
            CREATE UNIQUE INDEX cart_items_simple_product_unique
            ON cart_items (cart_id, product_id)
            WHERE product_variant_id IS NULL
        ');

        DB::statement('
            CREATE UNIQUE INDEX cart_items_variant_unique
            ON cart_items (cart_id, product_id, product_variant_id)
            WHERE product_variant_id IS NOT NULL
        ');

        DB::statement('
            ALTER TABLE cart_items
            ADD CONSTRAINT cart_items_quantity_check CHECK (quantity > 0)
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
    }
};
