<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('return_policies', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedSmallInteger('return_window_days')->nullable();
            $table->unsignedSmallInteger('vendor_response_hours')->nullable();
            $table->unsignedSmallInteger('dispute_resolution_hours')->nullable();
            $table->json('eligible_order_statuses');
            $table->json('reason_categories');
            $table->boolean('hold_settlement_on_return')->default(false);
            $table->boolean('hold_settlement_on_dispute')->default(false);
            $table->timestamps();
        });

        Schema::create('return_policy_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->boolean('is_returnable');
            $table->unsignedSmallInteger('return_window_days')->nullable();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('returns', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->string('reason_code', 80)->nullable();
            $table->string('reason', 500);
            $table->text('description')->nullable();
            $table->string('status', 30)->default('requested');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('return_carrier', 120)->nullable();
            $table->string('return_tracking_number', 150)->nullable();
            $table->timestamp('return_shipped_at')->nullable();
            $table->timestamp('return_received_at')->nullable();
            $table->text('inspection_notes')->nullable();
            $table->foreignId('inspected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('inspected_at')->nullable();
            $table->foreignId('payment_refund_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'created_at']);
            $table->index(['store_id', 'status', 'created_at']);
            $table->index(['order_id', 'status']);
        });

        Schema::create('return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('return_id')->constrained('returns')->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('requested_quantity');
            $table->unsignedInteger('accepted_quantity')->nullable();
            $table->timestamps();
            $table->unique(['return_id', 'order_item_id']);
            $table->index(['order_item_id', 'return_id']);
        });

        Schema::create('return_evidence', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('return_id')->constrained('returns')->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('disk', 40);
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedInteger('size_bytes');
            $table->timestamps();
            $table->index(['return_id', 'id']);
        });

        Schema::create('return_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('return_id')->constrained('returns')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('event_type', 50);
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');
            $table->index(['return_id', 'id']);
        });

        Schema::create('disputes', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('return_id')->nullable()->constrained('returns')->restrictOnDelete();
            $table->foreignId('payment_refund_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('initiator_type', 20);
            $table->string('category', 80);
            $table->text('description');
            $table->string('status', 30)->default('open');
            $table->foreignId('assigned_admin_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('resolution')->nullable();
            $table->text('resolution_reason')->nullable();
            $table->boolean('refund_recommended')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'created_at']);
            $table->index(['store_id', 'status', 'created_at']);
            $table->index(['assigned_admin_id', 'status']);
        });

        Schema::create('dispute_evidence', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dispute_id')->constrained('disputes')->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('disk', 40);
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedInteger('size_bytes');
            $table->timestamps();
            $table->index(['dispute_id', 'id']);
        });

        Schema::create('dispute_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dispute_id')->constrained('disputes')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->text('message');
            $table->boolean('is_internal')->default(false);
            $table->timestamps();
            $table->index(['dispute_id', 'id']);
        });

        Schema::create('dispute_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dispute_id')->constrained('disputes')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('event_type', 50);
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');
            $table->index(['dispute_id', 'id']);
        });

        Schema::create('settlement_holds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('return_id')->nullable()->constrained('returns')->restrictOnDelete();
            $table->foreignId('dispute_id')->nullable()->constrained('disputes')->restrictOnDelete();
            $table->string('idempotency_reference', 150)->unique();
            $table->string('reason', 255);
            $table->boolean('payout_at_risk')->default(false);
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('released_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('release_reason')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'status', 'order_id']);
        });

        Schema::create('settlement_hold_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('settlement_hold_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('event_type', 30);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->text('reason')->nullable();
            $table->timestamp('created_at');
            $table->index(['settlement_hold_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_hold_events');
        Schema::dropIfExists('settlement_holds');
        Schema::dropIfExists('dispute_events');
        Schema::dropIfExists('dispute_messages');
        Schema::dropIfExists('dispute_evidence');
        Schema::dropIfExists('disputes');
        Schema::dropIfExists('return_events');
        Schema::dropIfExists('return_evidence');
        Schema::dropIfExists('return_items');
        Schema::dropIfExists('returns');
        Schema::dropIfExists('return_policy_overrides');
        Schema::dropIfExists('return_policies');
    }
};
