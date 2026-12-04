<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->text('secret_configuration')->nullable();
        });

        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->string('request_hash', 64)->nullable()->after('idempotency_key');
            $table->unique(['payment_id', 'provider_transaction_id']);
        });

        Schema::table('payment_refunds', function (Blueprint $table): void {
            $table->string('idempotency_key', 150)->nullable()->unique()->after('refund_number');
            $table->string('request_hash', 64)->nullable()->after('idempotency_key');
            $table->string('provider_idempotency_key', 150)->nullable()->unique()->after('request_hash');
            $table->string('provider_request_hash', 64)->nullable()->after('provider_idempotency_key');
        });

        Schema::create('payment_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 50);
            $table->string('event_id', 150)->nullable();
            $table->string('event_type', 80);
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payment_transaction_id')->nullable()
                ->constrained('payment_transactions')->restrictOnDelete();
            $table->string('previous_status', 30)->nullable();
            $table->string('new_status', 30)->nullable();
            $table->string('payload_hash', 64)->nullable();
            $table->boolean('signature_valid')->default(false);
            $table->string('processing_status', 20)->default('received');
            $table->string('error_code', 80)->nullable();
            $table->jsonb('details')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_id']);
            $table->index(['processing_status', 'created_at']);
            $table->index(['payment_id', 'created_at']);
        });

        Schema::create('payment_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 50);
            $table->string('provider_transaction_id', 150)->nullable();
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('internal_amount', 15, 2)->nullable();
            $table->decimal('provider_amount', 15, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('outcome', 30);
            $table->string('source', 30);
            $table->jsonb('details')->nullable();
            $table->timestamp('checked_at');
            $table->timestamps();

            $table->index(['provider', 'outcome', 'checked_at']);
            $table->index(['payment_id', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliations');
        Schema::dropIfExists('payment_events');

        Schema::table('payment_refunds', function (Blueprint $table): void {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn([
                'idempotency_key',
                'request_hash',
                'provider_idempotency_key',
                'provider_request_hash',
            ]);
        });

        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->dropUnique(['payment_id', 'provider_transaction_id']);
            $table->dropColumn('request_hash');
        });

        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->dropColumn('secret_configuration');
        });
    }
};
