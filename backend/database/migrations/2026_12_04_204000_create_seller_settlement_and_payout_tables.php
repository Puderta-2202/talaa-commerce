<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settlement_policies', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->jsonb('eligible_order_statuses');
            $table->boolean('require_shipment_delivered')->default(true);
            $table->unsignedSmallInteger('release_delay_days')->default(0);
            $table->boolean('block_pending_refunds')->default(true);
            $table->timestamps();
        });

        DB::table('settlement_policies')->insert([
            'id' => 1,
            'eligible_order_statuses' => json_encode(['delivered', 'completed'], JSON_THROW_ON_ERROR),
            'require_shipment_delivered' => true,
            'release_delay_days' => 0,
            'block_pending_refunds' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('seller_payouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('processed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 150);
            $table->string('request_hash', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 20)->default('requested');
            $table->string('bank_code', 40);
            $table->string('bank_name', 120)->nullable();
            $table->text('account_holder_name');
            $table->text('account_number');
            $table->text('rejection_reason')->nullable();
            $table->text('failure_reason')->nullable();
            $table->string('transfer_reference', 150)->nullable()->unique();
            $table->string('completion_evidence', 500)->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'idempotency_key']);
            $table->index(['store_id', 'status', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('seller_payout_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payout_id')->constrained('seller_payouts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->text('reason')->nullable();
            $table->string('transfer_reference', 150)->nullable();
            $table->string('evidence_reference', 500)->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->index(['payout_id', 'created_at']);
        });

        Schema::create('seller_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_group_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payment_refund_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payout_id')->nullable()->constrained('seller_payouts')->restrictOnDelete();
            $table->string('entry_type', 30);
            $table->string('balance_bucket', 25);
            $table->string('direction', 10);
            $table->unsignedBigInteger('amount_minor');
            $table->string('reference', 150);
            $table->string('idempotency_reference', 190)->unique();
            $table->string('description', 500);
            $table->jsonb('metadata')->nullable();
            $table->timestamp('created_at');

            $table->index(['store_id', 'balance_bucket', 'id']);
            $table->index(['store_id', 'order_id', 'entry_type']);
            $table->index(['store_id', 'created_at']);
        });

        Schema::create('payment_refund_order_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_refund_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('refund_amount_minor');
            $table->unsignedBigInteger('seller_debit_minor');
            $table->unsignedBigInteger('platform_funded_minor')->default(0);
            $table->unsignedBigInteger('other_refund_minor')->default(0);
            $table->foreignId('allocated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['payment_refund_id', 'order_id']);
            $table->index(['order_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refund_order_allocations');
        Schema::dropIfExists('seller_ledger_entries');
        Schema::dropIfExists('seller_payout_events');
        Schema::dropIfExists('seller_payouts');
        Schema::dropIfExists('settlement_policies');
    }
};
