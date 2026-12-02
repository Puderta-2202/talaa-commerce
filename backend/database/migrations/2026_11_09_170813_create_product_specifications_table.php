<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_specifications', function (Blueprint $table) {
            $table->id();

            $table->foreignId('product_id')
                ->constrained('products')
                ->cascadeOnDelete();

            $table->foreignId('category_specification_id')
                ->nullable()
                ->constrained('category_specifications')
                ->nullOnDelete();

            $table->string('name', 150);
            $table->text('value');

            $table->string('unit', 30)->nullable();
            $table->unsignedInteger('sort_order')->default(0);

            $table->timestamps();

            $table->index(['product_id', 'sort_order']);
            $table->index('category_specification_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_specifications');
    }
};
