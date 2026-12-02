<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_transactions', function (Blueprint $table) {
            $table->id();

            // Pembayaran yang terkait
            $table->foreignId('payment_id')
                ->constrained('payments')
                ->restrictOnDelete();

            // Identitas transaksi
            $table->string('transaction_number', 100)->unique();
            $table->string('provider_transaction_id', 150)->nullable();
            $table->string('idempotency_key', 150)->unique();

            // Jenis dan status transaksi
            $table->string('type', 30)->default('payment');
            $table->string('status', 30)->default('pending');

            // Nominal transaksi
            $table->decimal('amount', 15, 2);

            // Snapshot komunikasi dengan payment gateway
            $table->jsonb('request_payload')->nullable();
            $table->jsonb('response_payload')->nullable();

            // Waktu pemrosesan
            $table->timestamp('processed_at')->nullable();

            $table->timestamps();

            $table->index(['payment_id', 'status']);
            $table->index(['type', 'status']);
            $table->index(['status', 'created_at']);
        });
        DB::statement("
            ALTER TABLE payment_transactions
            ADD CONSTRAINT payment_transactions_amount_check
            CHECK (amount > 0)
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_transactions');
    }
};
