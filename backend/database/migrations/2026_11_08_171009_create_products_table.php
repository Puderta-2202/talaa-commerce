<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();

            // Relationships
            $table->foreignId('store_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('category_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();

            $table->foreignId('brand_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();

            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            // Basic Information
            $table->string('name', 200);
            $table->string('slug', 220);
            $table->string('sku', 100);
            $table->text('description')->nullable();

            // Product Configuration
            $table->string('product_type', 30)->default('simple');

            // Pricing
            $table->decimal('price', 15, 2);
            $table->decimal('compare_at_price', 15, 2)->nullable();

            // Product Status
            $table->string('status', 30)->default('draft');
            $table->boolean('is_featured')->default(false);

            // Physical Information
            $table->decimal('weight', 10, 2)->nullable();

            // Indexes
            $table->unique(['store_id', 'sku']);
            $table->unique(['store_id', 'slug']);

            $table->index(['store_id', 'status']);
            $table->index(['category_id', 'status']);
            $table->index(['brand_id']);
            $table->index(['status', 'is_featured']);

            // Timestamps & Soft Deletes
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
