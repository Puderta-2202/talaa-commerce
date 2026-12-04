<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('addresses', function (Blueprint $table) {
            $table->string('country_code', 2)->nullable();
        });

        Schema::create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('code', 60)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('calculation_type', 30)->default('flat');
            $table->unsignedSmallInteger('estimate_min_days')->nullable();
            $table->unsignedSmallInteger('estimate_max_days')->nullable();
            $table->timestamps();
            $table->index(['is_active', 'name']);
        });

        Schema::create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('country_code', 2);
            $table->string('province', 100);
            $table->string('city', 100);
            $table->string('postal_code', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['country_code', 'province', 'city', 'postal_code', 'is_active'], 'shipping_zones_destination_index');
            $table->unique(['country_code', 'province', 'city', 'postal_code'], 'shipping_zones_destination_unique');
        });
        DB::statement('
            CREATE UNIQUE INDEX shipping_zones_wildcard_destination_unique
            ON shipping_zones (country_code, province, city)
            WHERE postal_code IS NULL
        ');

        Schema::create('shipping_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipping_method_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipping_zone_id')->constrained()->restrictOnDelete();
            $table->decimal('base_amount', 15, 2)->default(0);
            $table->decimal('amount_per_weight_unit', 15, 2)->nullable();
            $table->string('product_weight_unit', 2)->nullable();
            $table->decimal('minimum_weight', 12, 2)->nullable();
            $table->decimal('maximum_weight', 12, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['shipping_method_id', 'shipping_zone_id', 'is_active'], 'shipping_rates_lookup_index');
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('shipping_method_id')->nullable()->constrained()->nullOnDelete();
            $table->string('shipping_method_name', 100);
            $table->string('carrier_name', 120)->nullable();
            $table->string('tracking_number', 120)->nullable();
            $table->string('status', 30)->default('ready_to_ship');
            $table->unsignedSmallInteger('estimate_min_days')->nullable();
            $table->unsignedSmallInteger('estimate_max_days')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('shipment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->string('status', 30);
            $table->string('description', 500)->nullable();
            $table->string('location', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->index(['shipment_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_events');
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('shipping_rates');
        Schema::dropIfExists('shipping_zones');
        Schema::dropIfExists('shipping_methods');

        Schema::table('addresses', function (Blueprint $table) {
            $table->dropColumn('country_code');
        });
    }
};
