<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_groups', function (Blueprint $table) {
            $table->string('idempotency_key', 100)->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->string('pricing_status', 30)->default('finalized');
            $table->unique(['user_id', 'idempotency_key']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('pricing_status', 30)->default('finalized');
        });

        DB::statement('
            ALTER TABLE order_groups
                ALTER COLUMN shipping_amount DROP NOT NULL,
                ALTER COLUMN tax_amount DROP NOT NULL,
                ALTER COLUMN grand_total DROP NOT NULL,
                ALTER COLUMN grand_total DROP DEFAULT
        ');

        DB::statement('
            ALTER TABLE orders
                ALTER COLUMN shipping_amount DROP NOT NULL,
                ALTER COLUMN tax_amount DROP NOT NULL,
                ALTER COLUMN grand_total DROP NOT NULL,
                ALTER COLUMN grand_total DROP DEFAULT
        ');

        DB::statement('
            ALTER TABLE order_items
                ALTER COLUMN tax_amount DROP NOT NULL,
                ALTER COLUMN total DROP NOT NULL,
                ALTER COLUMN total DROP DEFAULT
        ');
    }

    public function down(): void
    {
        foreach ([
            'order_groups' => ['shipping_amount', 'tax_amount', 'grand_total'],
            'orders' => ['shipping_amount', 'tax_amount', 'grand_total'],
            'order_items' => ['tax_amount', 'total'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                if (DB::table($table)->whereNull($column)->exists()) {
                    throw new RuntimeException(
                        "Cannot reverse order pricing migration while {$table}.{$column} contains null values."
                    );
                }
            }
        }

        DB::statement('
            ALTER TABLE order_groups
                ALTER COLUMN shipping_amount SET NOT NULL,
                ALTER COLUMN tax_amount SET NOT NULL,
                ALTER COLUMN grand_total SET NOT NULL,
                ALTER COLUMN grand_total SET DEFAULT 0
        ');

        DB::statement('
            ALTER TABLE orders
                ALTER COLUMN shipping_amount SET NOT NULL,
                ALTER COLUMN tax_amount SET NOT NULL,
                ALTER COLUMN grand_total SET NOT NULL,
                ALTER COLUMN grand_total SET DEFAULT 0
        ');

        DB::statement('
            ALTER TABLE order_items
                ALTER COLUMN tax_amount SET NOT NULL,
                ALTER COLUMN total SET NOT NULL
        ');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('pricing_status');
        });

        Schema::table('order_groups', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'idempotency_key']);
            $table->dropColumn(['idempotency_key', 'request_hash', 'pricing_status']);
        });
    }
};
