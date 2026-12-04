<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vouchers', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('sponsor', 20);
            $table->foreignId('store_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('discount_type', 20);
            $table->unsignedSmallInteger('discount_value_bps')->nullable();
            $table->unsignedBigInteger('discount_value_minor')->nullable();
            $table->unsignedBigInteger('maximum_discount_minor')->nullable();
            $table->unsignedBigInteger('minimum_purchase_minor')->default(0);
            $table->unsignedInteger('min_eligible_items')->default(1);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('per_user_usage_limit')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['sponsor', 'store_id', 'is_active']);
            $table->index(['is_active', 'starts_at', 'ends_at']);
        });

        Schema::create('voucher_stores', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voucher_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->unique(['voucher_id', 'store_id']);
        });

        Schema::create('voucher_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voucher_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unique(['voucher_id', 'product_id']);
        });

        Schema::create('voucher_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voucher_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->unique(['voucher_id', 'category_id']);
        });

        Schema::create('voucher_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedSmallInteger('max_seller_percentage_bps');
            $table->unsignedBigInteger('max_seller_fixed_discount_minor');
            $table->unsignedBigInteger('max_seller_maximum_discount_minor');
            $table->unsignedSmallInteger('max_seller_duration_days');
            $table->unsignedSmallInteger('max_active_seller_vouchers_per_store');
            $table->unsignedInteger('max_seller_usage_limit');
            $table->unsignedInteger('max_seller_per_user_usage_limit');
            $table->timestamps();
        });

        Schema::create('voucher_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voucher_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_group_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('discount_minor');
            $table->unsignedBigInteger('seller_funded_minor')->default(0);
            $table->unsignedBigInteger('platform_funded_minor')->default(0);
            $table->timestamp('redeemed_at');
            $table->timestamps();

            $table->index(['voucher_id', 'user_id']);
            $table->index(['voucher_id', 'redeemed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_redemptions');
        Schema::dropIfExists('voucher_settings');
        Schema::dropIfExists('voucher_categories');
        Schema::dropIfExists('voucher_products');
        Schema::dropIfExists('voucher_stores');
        Schema::dropIfExists('vouchers');
    }
};
