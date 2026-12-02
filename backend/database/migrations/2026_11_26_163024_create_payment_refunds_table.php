<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();

            // Pembayaran asal
            $table->foreignId('payment_id')
                ->constrained('payments')
                ->restrictOnDelete();

            // Transaksi pembayaran terkait
            $table->foreignId('payment_transaction_id')
                ->nullable()
                ->constrained('payment_transactions')
                ->restrictOnDelete();

            // Identitas refund
            $table->string('refund_number', 100)->unique();
            $table->string('provider_refund_id', 150)->nullable()->unique();

            // Informasi pengembalian dana
            $table->decimal('amount', 15, 2);
            $table->text('reason')->nullable();

            // Status refund
            $table->string('status', 30)->default('pending');

            // Waktu pemrosesan
            $table->timestamp('processed_at')->nullable();

            $table->timestamps();

            $table->index(['payment_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        DB::statement("
            ALTER TABLE payment_refunds
            ADD CONSTRAINT payment_refunds_amount_check
            CHECK (amount > 0)
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
