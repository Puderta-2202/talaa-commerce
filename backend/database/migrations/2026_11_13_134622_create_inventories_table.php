<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventories', function (Blueprint $table) {
            $table->id();

            $table->foreignId('store_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('product_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('product_variant_id')
                ->nullable()
                ->constrained('product_variants')
                ->restrictOnDelete();

            $table->integer('quantity')->default(0);
            $table->integer('reserved_quantity')->default(0);

            $table->integer('low_stock_threshold')->default(5);

            $table->boolean('track_inventory')->default(true);

            $table->timestamps();

            $table->index(['store_id', 'product_id']);
            $table->index('product_variant_id');
        });

        // Unique inventory for simple products.
        DB::statement("
            CREATE UNIQUE INDEX inventories_simple_product_unique
            ON inventories (store_id, product_id)
            WHERE product_variant_id IS NULL
        ");

        // Unique inventory for each product variant.
        DB::statement("
            CREATE UNIQUE INDEX inventories_variant_unique
            ON inventories (store_id, product_id, product_variant_id)
            WHERE product_variant_id IS NOT NULL
        ");

        // Inventory quantities must never be negative.
        DB::statement("
            ALTER TABLE inventories
            ADD CONSTRAINT inventories_quantity_check
            CHECK (quantity >= 0)
        ");

        DB::statement("
            ALTER TABLE inventories
            ADD CONSTRAINT inventories_reserved_quantity_check
            CHECK (
                reserved_quantity >= 0
                AND reserved_quantity <= quantity
            )
        ");

        DB::statement("
            ALTER TABLE inventories
            ADD CONSTRAINT inventories_low_stock_threshold_check
            CHECK (low_stock_threshold >= 0)
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('inventories');
    }
};
