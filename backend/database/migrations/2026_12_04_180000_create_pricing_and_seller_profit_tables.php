<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pricing_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 20);
            $table->string('scope_key', 40)->unique();
            $table->foreignId('store_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('commission_rate_bps')->nullable();
            $table->unsignedSmallInteger('service_fee_rate_bps')->nullable();
            $table->unsignedBigInteger('fixed_fee_per_unit_idr')->nullable();
            $table->unsignedSmallInteger('seller_discount_rate_bps')->nullable();
            $table->unsignedSmallInteger('store_voucher_rate_bps')->nullable();
            $table->unsignedSmallInteger('platform_voucher_rate_bps')->nullable();
            $table->unsignedSmallInteger('buyer_service_fee_rate_bps')->nullable();
            $table->unsignedBigInteger('buyer_fixed_fee_per_unit_idr')->nullable();
            $table->unsignedSmallInteger('tax_rate_bps')->nullable();
            $table->string('tax_basis', 30)->nullable();
            $table->timestamps();

            $table->index(['scope', 'is_active']);
        });

        Schema::table('order_groups', function (Blueprint $table): void {
            $table->jsonb('pricing_snapshot')->nullable();
            $table->decimal('seller_settlement_amount', 15, 2)->nullable();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->jsonb('pricing_snapshot')->nullable();
            $table->decimal('seller_settlement_amount', 15, 2)->nullable();
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->jsonb('pricing_snapshot')->nullable();
        });

        Schema::create('vendor_order_profit_costs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('cogs_idr')->default(0);
            $table->unsignedBigInteger('packing_idr')->default(0);
            $table->unsignedBigInteger('advertising_idr')->default(0);
            $table->timestamps();

            $table->index(['store_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_order_profit_costs');

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('pricing_snapshot');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['pricing_snapshot', 'seller_settlement_amount']);
        });

        Schema::table('order_groups', function (Blueprint $table): void {
            $table->dropColumn(['pricing_snapshot', 'seller_settlement_amount']);
        });

        Schema::dropIfExists('pricing_policies');
    }
};
