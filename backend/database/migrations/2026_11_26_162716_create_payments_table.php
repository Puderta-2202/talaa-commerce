<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();

            // Target pembayaran: Order Group atau Order
            $table->foreignId('order_group_id')
                ->nullable()
                ->constrained('order_groups')
                ->restrictOnDelete();

            $table->foreignId('order_id')
                ->nullable()
                ->constrained('orders')
                ->restrictOnDelete();

            // Metode pembayaran
            $table->foreignId('payment_method_id')
                ->constrained('payment_methods')
                ->restrictOnDelete();

            // Identitas pembayaran
            $table->string('payment_number', 50)->unique();
            $table->decimal('amount', 15, 2);
            $table->string('currency', 3)->default('IDR');

            // Status pembayaran
            $table->string('status', 30)->default('pending');

            // Referensi eksternal dari payment provider
            $table->string('payment_reference', 150)->nullable();

            // Informasi waktu pembayaran
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();

            $table->timestamps();

            $table->index(['order_group_id', 'status']);
            $table->index(['order_id', 'status']);
            $table->index(['payment_method_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        // Setiap payment hanya boleh memiliki satu target:
        // Order Group atau Order.
        DB::statement("
            ALTER TABLE payments
            ADD CONSTRAINT payments_target_check
            CHECK (
                (
                    order_group_id IS NOT NULL
                    AND order_id IS NULL
                )
                OR
                (
                    order_group_id IS NULL
                    AND order_id IS NOT NULL
                )
            )
        ");

        // Nominal pembayaran harus positif.
        DB::statement("
            ALTER TABLE payments
            ADD CONSTRAINT payments_amount_check
            CHECK (amount > 0)
        ");
        // Satu payment untuk setiap Order Group.
        DB::statement("
            CREATE UNIQUE INDEX payments_order_group_unique
            ON payments (order_group_id)
            WHERE order_group_id IS NOT NULL
        ");

        // Satu payment untuk setiap Order.
        DB::statement("
            CREATE UNIQUE INDEX payments_order_unique
            ON payments (order_id)
            WHERE order_id IS NOT NULL
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
