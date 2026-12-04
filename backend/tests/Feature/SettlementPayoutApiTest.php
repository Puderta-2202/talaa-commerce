<?php

namespace Tests\Feature;

use App\Models\CustomerReturn;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentRefundOrderAllocation;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ReturnItem;
use App\Models\Role;
use App\Models\SellerLedgerEntry;
use App\Models\SellerPayout;
use App\Models\Store;
use App\Models\User;
use App\Modules\Payment\Services\PaymentLifecycleService;
use App\Modules\Payment\Services\PaymentRefundService;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Settlement\Services\SettlementService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class SettlementPayoutApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
    }

    public function test_order_entitlement_uses_snapshot_and_remains_pending_until_delivery(): void
    {
        $store = $this->createStore();
        $order = $this->createOrder($store, [
            'payment_status' => 'paid',
            'pricing_snapshot' => $this->snapshot(),
        ]);
        $service = app(SettlementService::class);

        $this->assertTrue($service->recordPaidOrderEarnings($order));
        $this->assertSame(7300, $service->balance($store->id)['pending_balance_minor']);
        $this->assertSame(0, $service->balance($store->id)['available_balance_minor']);
        $this->assertFalse($service->releaseIfEligible($order));

        $order->update([
            'status' => 'delivered',
            'delivered_at' => now(),
        ]);
        $this->createDeliveredShipment($order);
        $this->assertTrue($service->releaseIfEligible($order));
        $this->assertFalse($service->releaseIfEligible($order));
        $this->assertSame(0, $service->balance($store->id)['pending_balance_minor']);
        $this->assertSame(7300, $service->balance($store->id)['available_balance_minor']);
        $this->assertDatabaseCount('seller_ledger_entries', 7);
        $this->assertDatabaseHas('seller_ledger_entries', [
            'order_id' => $order->id,
            'entry_type' => 'seller_discount',
            'amount_minor' => 1000,
            'direction' => 'debit',
        ]);
        $this->assertDatabaseMissing('seller_ledger_entries', [
            'order_id' => $order->id,
            'entry_type' => 'platform_discount',
        ]);
    }

    public function test_multi_store_checkout_keeps_each_seller_entitlement_separate(): void
    {
        $group = $this->createGroup();
        $storeA = $this->createStore();
        $storeB = $this->createStore();
        $first = $this->createOrder($storeA, [
            'order_group_id' => $group->id,
            'payment_status' => 'paid',
            'pricing_snapshot' => $this->snapshot(['gross' => 10000, 'settlement' => 7300]),
        ]);
        $second = $this->createOrder($storeB, [
            'order_group_id' => $group->id,
            'payment_status' => 'paid',
            'pricing_snapshot' => $this->snapshot(['gross' => 25000, 'settlement' => 22300]),
        ]);
        $service = app(SettlementService::class);

        $service->recordPaidOrderEarnings($first);
        $service->recordPaidOrderEarnings($second);

        $this->assertSame(7300, $service->balance($storeA->id)['pending_balance_minor']);
        $this->assertSame(22300, $service->balance($storeB->id)['pending_balance_minor']);
        $this->assertSame(29600, SellerLedgerEntry::query()
            ->whereIn('order_id', [$first->id, $second->id])
            ->where('entry_type', 'order_earning')
            ->sum('amount_minor') - SellerLedgerEntry::query()
            ->whereIn('order_id', [$first->id, $second->id])
            ->whereIn('entry_type', ['seller_discount', 'platform_commission', 'service_fee', 'fixed_fee'])
            ->sum('amount_minor'));
    }

    public function test_fixed_fee_bases_are_taken_from_each_order_snapshot_without_policy_recalculation(): void
    {
        $service = app(SettlementService::class);
        $expected = [
            ['basis' => 'per_unit', 'fixed' => 300, 'settlement' => 9700],
            ['basis' => 'per_order', 'fixed' => 500, 'settlement' => 9500],
            ['basis' => 'per_checkout', 'fixed' => 0, 'settlement' => 10000],
        ];
        foreach ($expected as $number => $values) {
            $store = $this->createStore();
            $snapshot = $this->snapshot([
                'gross' => 10000,
                'settlement' => $values['settlement'],
                'seller_discount' => 0,
                'commission' => 0,
                'service_fee' => 0,
                'fixed' => $values['fixed'],
                'basis' => $values['basis'],
            ]);
            if ($values['basis'] === 'per_checkout') {
                $snapshot['platform'] = [
                    'fixed_fee_minor' => 250,
                    'fixed_fee_basis' => 'per_checkout',
                    'seller_deduction_minor' => 0,
                ];
            }
            $order = $this->createOrder($store, [
                'payment_status' => 'paid',
                'pricing_snapshot' => $snapshot,
            ]);

            $service->recordPaidOrderEarnings($order);
            $this->assertSame(
                $values['fixed'],
                (int) SellerLedgerEntry::query()
                    ->where('order_id', $order->id)
                    ->where('entry_type', 'fixed_fee')
                    ->sum('amount_minor')
            );
            $this->assertSame(
                $values['settlement'],
                $service->balance($store->id)['pending_balance_minor']
            );
        }
    }

    public function test_cod_balance_is_not_pending_or_available_until_payment_collection_is_recorded(): void
    {
        $store = $this->createStore();
        $order = $this->createOrder($store, [
            'payment_status' => 'pending',
            'payment_method' => 'cod',
            'pricing_snapshot' => $this->snapshot(),
        ]);
        $service = app(SettlementService::class);

        $this->assertFalse($service->recordPaidOrderEarnings($order));
        $this->assertSame(0, $service->balance($store->id)['pending_balance_minor']);

        $order->update(['payment_status' => 'paid']);
        $service->recordPaidOrderEarnings($order);
        $this->assertSame(7300, $service->balance($store->id)['pending_balance_minor']);
        $this->assertSame(0, $service->balance($store->id)['available_balance_minor']);
    }

    public function test_failed_refund_does_not_change_ledger_and_successful_refund_debits_only_explicit_seller_share(): void
    {
        $customer = $this->createUser();
        $store = $this->createStore();
        $group = $this->createGroup($customer);
        $order = $this->createOrder($store, [
            'order_group_id' => $group->id,
            'payment_status' => 'paid',
            'pricing_snapshot' => $this->snapshot(),
        ]);
        $payment = Payment::query()->create([
            'order_group_id' => $group->id,
            'payment_number' => 'PAY-'.Str::random(10),
            'amount' => '100.00',
            'currency' => 'IDR',
            'status' => 'paid',
        ]);
        $transaction = PaymentTransaction::query()->create([
            'payment_id' => $payment->id,
            'transaction_number' => 'TRX-'.Str::random(10),
            'idempotency_key' => Str::random(20),
            'type' => 'payment',
            'status' => 'success',
            'amount' => '100.00',
        ]);
        $refundService = app(PaymentRefundService::class);
        $settlements = app(SettlementService::class);
        $settlements->recordPaidOrderEarnings($order);
        $failed = PaymentRefund::query()->create([
            'payment_id' => $payment->id,
            'payment_transaction_id' => $transaction->id,
            'refund_number' => 'REF-FAILED-01',
            'amount' => '3.00',
            'status' => 'pending',
        ]);
        $settlements->recordRefundAllocations($failed, [[
            'order_id' => $order->id,
            'refund_amount_minor' => 300,
            'seller_debit_minor' => 200,
            'platform_funded_minor' => 0,
        ]], $customer->id);
        $refundService->processFailedRefund($failed);
        $this->assertSame(7300, $settlements->balance($store->id)['pending_balance_minor']);
        $this->assertDatabaseMissing('seller_ledger_entries', [
            'payment_refund_id' => $failed->id,
            'entry_type' => 'refund_debit',
        ]);

        $successful = PaymentRefund::query()->create([
            'payment_id' => $payment->id,
            'payment_transaction_id' => $transaction->id,
            'refund_number' => 'REF-SUCCESS-01',
            'amount' => '5.00',
            'status' => 'pending',
        ]);
        $settlements->recordRefundAllocations($successful, [[
            'order_id' => $order->id,
            'refund_amount_minor' => 500,
            'seller_debit_minor' => 350,
            'platform_funded_minor' => 100,
        ]], $customer->id);
        $refundService->processSuccessfulRefund($successful);
        $refundService->processSuccessfulRefund($successful);

        $this->assertSame(6950, $settlements->balance($store->id)['pending_balance_minor']);
        $this->assertSame(350, (int) SellerLedgerEntry::query()
            ->where('payment_refund_id', $successful->id)
            ->where('entry_type', 'refund_debit')
            ->where('direction', 'debit')
            ->sum('amount_minor'));
        $refundService->processReversedRefund($successful, 'provider-refund-reversed');
        $refundService->processReversedRefund($successful, 'provider-refund-reversed');
        $this->assertSame(7300, $settlements->balance($store->id)['pending_balance_minor']);
        $this->assertSame(350, (int) SellerLedgerEntry::query()
            ->where('payment_refund_id', $successful->id)
            ->where('entry_type', 'refund_reversal')
            ->sum('amount_minor'));
    }

    public function test_vendor_requests_full_available_balance_with_encrypted_masked_bank_details_and_idempotency(): void
    {
        [$vendor, $store] = $this->createVendor(['settlements.view', 'payouts.request']);
        $this->creditAvailable($store, 7300);
        Sanctum::actingAs($vendor);

        $payload = [
            'store_id' => $store->id,
            'bank_code' => 'BANK-TEST',
            'bank_name' => 'Test Bank',
            'account_holder_name' => 'Seller Example',
            'account_number' => '123456789012',
        ];
        $first = $this->postJson('/api/v1/vendor/payouts', $payload, [
            'Idempotency-Key' => 'seller-payout-request-1',
        ])->assertCreated()
            ->assertJsonPath('data.amount_minor', 7300)
            ->assertJsonPath('data.account_number_masked', '********9012');
        $this->assertStringNotContainsString('123456789012', $first->getContent());

        $payout = SellerPayout::query()->firstOrFail();
        $this->assertNotSame('123456789012', DB::table('seller_payouts')->value('account_number'));
        $this->assertSame(0, app(SettlementService::class)->balance($store->id)['available_balance_minor']);
        $this->assertSame(7300, app(SettlementService::class)->balance($store->id)['payout_processing_balance_minor']);

        $this->postJson('/api/v1/vendor/payouts', $payload, [
            'Idempotency-Key' => 'seller-payout-request-1',
        ])->assertOk()->assertJsonPath('idempotent_replay', true);
        $this->postJson('/api/v1/vendor/payouts', [
            ...$payload,
            'account_number' => '9988776655',
        ], ['Idempotency-Key' => 'seller-payout-request-1'])->assertConflict();
        $this->assertSame(1, SellerPayout::query()->count());
        $this->assertSame('requested', $payout->fresh()->status);
    }

    public function test_admin_payout_completion_is_audited_and_cannot_be_completed_twice(): void
    {
        [$vendor, $store] = $this->createVendor(['settlements.view', 'payouts.request']);
        $admin = $this->createAdmin(['payouts.view', 'payouts.manage']);
        $this->creditAvailable($store, 12345);
        Sanctum::actingAs($vendor);
        $response = $this->postJson('/api/v1/vendor/payouts', [
            'store_id' => $store->id,
            'bank_code' => 'BANK-TEST',
            'account_holder_name' => 'Seller Example',
            'account_number' => '9876543210',
        ], ['Idempotency-Key' => 'flow-payout-1'])->assertCreated();
        $payoutId = $response->json('data.id');

        Sanctum::actingAs($vendor);
        $this->patchJson("/api/v1/admin/payouts/{$payoutId}/approve")
            ->assertForbidden();

        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/admin/payouts/{$payoutId}/approve")->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->postJson("/api/v1/admin/payouts/{$payoutId}/process", [
            'transfer_reference' => 'MANUAL-TRANSFER-1001',
        ])->assertOk()->assertJsonPath('data.status', 'processing');
        $this->postJson("/api/v1/admin/payouts/{$payoutId}/complete", [
            'evidence_reference' => 'transfer-proof-1001',
        ])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->postJson("/api/v1/admin/payouts/{$payoutId}/complete", [
            'evidence_reference' => 'transfer-proof-1001',
        ])->assertUnprocessable();

        $balance = app(SettlementService::class)->balance($store->id);
        $this->assertSame(0, $balance['payout_processing_balance_minor']);
        $this->assertSame(12345, $balance['paid_out_total_minor']);
        $this->assertSame(4, DB::table('seller_payout_events')->where('payout_id', $payoutId)->count());
        $this->assertSame(2, SellerLedgerEntry::query()
            ->where('payout_id', $payoutId)
            ->where('entry_type', 'payout_completed')
            ->count());
    }

    public function test_rejected_and_failed_payouts_release_the_hold_back_to_available(): void
    {
        [$vendor, $store] = $this->createVendor(['settlements.view', 'payouts.request']);
        $admin = $this->createAdmin(['payouts.view', 'payouts.manage']);
        $this->creditAvailable($store, 4000);
        Sanctum::actingAs($vendor);
        $reject = $this->requestPayout($store, 'payout-reject');
        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/admin/payouts/{$reject}/reject", [
            'reason' => 'Verification failed.',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');
        Sanctum::actingAs($vendor);
        $fail = $this->requestPayout($store, 'payout-fail');
        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/admin/payouts/{$fail}/approve")->assertOk();
        $this->postJson("/api/v1/admin/payouts/{$fail}/process", [
            'transfer_reference' => 'MANUAL-FAILED-TRANSFER',
        ])->assertOk();
        $this->postJson("/api/v1/admin/payouts/{$fail}/fail", [
            'reason' => 'Bank transfer was returned.',
        ])->assertOk()->assertJsonPath('data.status', 'failed');

        $balance = app(SettlementService::class)->balance($store->id);
        $this->assertSame(4000, $balance['available_balance_minor']);
        $this->assertSame(0, $balance['payout_processing_balance_minor']);
    }

    public function test_vendor_cannot_read_or_cancel_another_store_payout(): void
    {
        [$firstVendor, $firstStore] = $this->createVendor(['settlements.view', 'payouts.request']);
        [$secondVendor, $secondStore] = $this->createVendor(['settlements.view', 'payouts.request']);
        $this->creditAvailable($firstStore, 2000);
        Sanctum::actingAs($firstVendor);
        $payoutId = $this->requestPayout($firstStore, 'store-payout-key');

        Sanctum::actingAs($secondVendor);
        $this->getJson("/api/v1/vendor/payouts/{$payoutId}")->assertNotFound();
        $this->postJson("/api/v1/vendor/payouts/{$payoutId}/cancel")->assertNotFound();
        $this->assertSame(2000, app(SettlementService::class)->balance($firstStore->id)['payout_processing_balance_minor']);
        $this->assertSame(0, app(SettlementService::class)->balance($secondStore->id)['payout_processing_balance_minor']);
    }

    public function test_admin_permissions_are_required_and_settlement_policy_is_configurable(): void
    {
        $admin = $this->createAdmin(['settlements.view', 'settlements.manage']);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/settlement-policy')
            ->assertOk()
            ->assertJsonPath('data.require_shipment_delivered', true);
        $this->patchJson('/api/v1/admin/settlement-policy', [
            'eligible_order_statuses' => ['completed'],
            'require_shipment_delivered' => true,
            'release_delay_days' => 7,
            'block_pending_refunds' => true,
        ])->assertOk()->assertJsonPath('data.release_delay_days', 7);
    }

    public function test_ledger_rows_are_immutable_and_manual_adjustments_are_idempotent(): void
    {
        $admin = $this->createAdmin(['ledger.adjust']);
        $store = $this->createStore();
        Sanctum::actingAs($admin);
        $payload = [
            'store_id' => $store->id,
            'amount_minor' => 500,
            'direction' => 'credit',
            'balance_bucket' => 'available',
            'reference' => 'manual-case-001',
            'idempotency_reference' => 'manual-adjustment-001',
            'description' => 'Documented correction.',
        ];
        $response = $this->postJson('/api/v1/admin/ledger/adjustments', $payload)->assertCreated();
        $this->postJson('/api/v1/admin/ledger/adjustments', $payload)->assertCreated();
        $entry = SellerLedgerEntry::query()->findOrFail($response->json('data.id'));

        $this->assertSame(1, SellerLedgerEntry::query()->count());
        $this->assertSame(500, app(SettlementService::class)->balance($store->id)['available_balance_minor']);
        try {
            $entry->update(['description' => 'Changed history']);
            $this->fail('Ledger entries must reject edits.');
        } catch (LogicException) {
            $this->assertSame('Documented correction.', $entry->fresh()->description);
        }
    }

    public function test_customer_return_is_order_owned_quantity_limited_and_evidence_is_private(): void
    {
        Storage::fake('local');
        $customer = $this->createUser();
        $otherCustomer = $this->createUser();
        [$vendor, $store] = $this->createVendor(['returns.view', 'returns.review']);
        $this->setReturnPolicy(['return_window_days' => 14, 'reason_categories' => ['damaged']]);
        [$order, $item] = $this->createReturnOrder($customer, $store, 1);
        $payload = [
            'reason_code' => 'damaged',
            'reason' => 'The item arrived damaged.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            'evidence' => [UploadedFile::fake()->image('damage.png')],
        ];
        Sanctum::actingAs($otherCustomer);
        $this->post("/api/v1/orders/{$order->id}/returns", $payload)
            ->assertNotFound();

        Sanctum::actingAs($customer);
        $response = $this->post("/api/v1/orders/{$order->id}/returns", $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'requested')
            ->assertJsonMissingPath('data.evidence.0.path');
        $returnId = (int) $response->json('data.id');
        $evidenceId = (int) DB::table('return_evidence')->value('id');
        $this->assertSame(1, DB::table('return_events')->where('return_id', $returnId)->count());

        $this->postJson("/api/v1/orders/{$order->id}/returns", [
            'reason_code' => 'damaged',
            'reason' => 'Second request.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ])->assertUnprocessable();
        $this->get("/api/v1/returns/evidence/{$evidenceId}")->assertOk();

        Sanctum::actingAs($otherCustomer);
        $this->get("/api/v1/returns/evidence/{$evidenceId}")->assertNotFound();
        $this->assertDatabaseHas('returns', ['id' => $returnId, 'customer_id' => $customer->id]);
    }

    public function test_product_override_and_return_review_shipment_and_partial_inspection_flow(): void
    {
        $customer = $this->createUser();
        [$vendor, $store] = $this->createVendor(['returns.view', 'returns.review']);
        $this->setReturnPolicy(['return_window_days' => 14]);
        [$order, $item] = $this->createReturnOrder($customer, $store, 2);
        app(ReturnService::class)->saveOverride([
            'product_id' => $item->product_id,
            'is_returnable' => true,
            'return_window_days' => 14,
        ], $vendor);
        Sanctum::actingAs($customer);
        $response = $this->postJson("/api/v1/orders/{$order->id}/returns", [
            'reason' => 'Wrong size.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 2]],
        ])->assertCreated();
        $returnId = (int) $response->json('data.id');

        Sanctum::actingAs($vendor);
        $this->getJson('/api/v1/vendor/returns/'.$returnId)->assertOk();
        $this->patchJson("/api/v1/vendor/returns/{$returnId}/review", [
            'decision' => 'reject',
        ])->assertUnprocessable();
        $this->patchJson("/api/v1/vendor/returns/{$returnId}/review", [
            'decision' => 'approve',
        ])->assertOk()->assertJsonPath('data.status', 'awaiting_shipment');
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/returns/{$returnId}/shipment", [
            'carrier' => 'Manual courier',
            'tracking_number' => 'RET-TRACK-001',
        ])->assertOk()->assertJsonPath('data.status', 'return_shipped');

        Sanctum::actingAs($vendor);
        $this->patchJson("/api/v1/vendor/returns/{$returnId}/receive")->assertOk()
            ->assertJsonPath('data.status', 'return_received');
        $returnItemId = (int) DB::table('return_items')->where('return_id', $returnId)->value('id');
        $this->patchJson("/api/v1/vendor/returns/{$returnId}/inspection", [
            'items' => [['return_item_id' => $returnItemId, 'accepted_quantity' => 1]],
            'notes' => 'One unit accepted.',
        ])->assertOk()->assertJsonPath('data.status', 'partially_accepted');

        $this->assertDatabaseHas('return_items', [
            'id' => $returnItemId,
            'requested_quantity' => 2,
            'accepted_quantity' => 1,
        ]);
        $this->assertDatabaseHas('return_events', [
            'return_id' => $returnId,
            'event_type' => 'inspection_started',
        ]);
        $this->assertDatabaseCount('payment_refunds', 0);
    }

    public function test_dispute_requires_admin_resolution_and_hold_blocks_settlement_without_ledger_debit(): void
    {
        $customer = $this->createUser();
        [$vendor, $store] = $this->createVendor(['disputes.view', 'disputes.manage']);
        $admin = $this->createAdmin(['disputes.view', 'disputes.manage', 'disputes.resolve']);
        $this->setReturnPolicy([
            'hold_settlement_on_dispute' => true,
            'return_window_days' => 14,
        ]);
        [$order] = $this->createReturnOrder($customer, $store, 1);
        $this->createDeliveredShipment($order);
        $settlements = app(SettlementService::class);
        $settlements->recordPaidOrderEarnings($order);
        $this->assertTrue($settlements->releaseIfEligible($order));
        $before = SellerLedgerEntry::query()->count();

        Sanctum::actingAs($customer);
        $response = $this->postJson("/api/v1/orders/{$order->id}/disputes", [
            'category' => 'damaged_item',
            'description' => 'The item arrived damaged.',
        ])->assertCreated()->assertJsonPath('data.status', 'open');
        $disputeId = (int) $response->json('data.id');
        $this->assertSame(7300, $settlements->balance($store->id)['held_balance_minor']);
        $this->assertSame(0, $settlements->balance($store->id)['available_balance_minor']);
        $this->assertSame($before, SellerLedgerEntry::query()->count());

        Sanctum::actingAs($vendor);
        $this->postJson("/api/v1/vendor/disputes/{$disputeId}/responses", [
            'message' => 'We are reviewing the case.',
        ])->assertOk();
        $this->patchJson("/api/v1/admin/disputes/{$disputeId}/resolve", [
            'outcome' => 'resolved',
            'reason' => 'Refund review is required.',
            'refund_recommended' => true,
        ])->assertForbidden();

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/disputes/{$disputeId}/responses", [
            'message' => 'Internal case note.',
            'is_internal' => true,
        ])->assertOk();
        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/disputes/{$disputeId}")
            ->assertOk()
            ->assertJsonMissing(['message' => 'Internal case note.']);

        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/admin/disputes/{$disputeId}/resolve", [
            'outcome' => 'resolved',
            'reason' => 'Refund review is required.',
            'refund_recommended' => true,
        ])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->assertSame(7300, $settlements->balance($store->id)['held_balance_minor']);
        $this->assertSame(0, $settlements->balance($store->id)['available_balance_minor']);
        $this->assertDatabaseHas('settlement_hold_events', [
            'event_type' => 'placed',
            'to_status' => 'active',
        ]);
    }

    public function test_successful_provider_refund_completes_linked_return_and_posts_seller_debit_once(): void
    {
        $customer = $this->createUser();
        $vendor = $this->createUser();
        $store = Store::query()->create([
            'owner_id' => $vendor->id,
            'name' => 'Return store',
            'slug' => Str::slug(Str::uuid()),
            'status' => 'active',
        ]);
        $this->setReturnPolicy(['return_window_days' => 14, 'hold_settlement_on_return' => true]);
        [$order, $item] = $this->createReturnOrder($customer, $store, 1);
        $return = CustomerReturn::query()->create([
            'reference' => 'RET-TEST-01',
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'store_id' => $store->id,
            'reason' => 'Damaged item',
            'status' => 'accepted',
        ]);
        ReturnItem::query()->create([
            'return_id' => $return->id,
            'order_item_id' => $item->id,
            'requested_quantity' => 1,
            'accepted_quantity' => 1,
        ]);
        app(SettlementService::class)->placeHold($order, 'return:'.$return->id, 'Return opened', $customer->id, $return->id);
        $payment = Payment::query()->create([
            'order_group_id' => $order->order_group_id,
            'payment_number' => 'PAY-'.Str::random(10),
            'amount' => '200.00',
            'currency' => 'IDR',
            'status' => 'paid',
        ]);
        $transaction = PaymentTransaction::query()->create([
            'payment_id' => $payment->id,
            'transaction_number' => 'TRX-'.Str::random(10),
            'idempotency_key' => Str::random(20),
            'type' => 'payment',
            'status' => 'success',
            'amount' => '200.00',
        ]);
        $refund = PaymentRefund::query()->create([
            'payment_id' => $payment->id,
            'payment_transaction_id' => $transaction->id,
            'refund_number' => 'REF-RETURN-01',
            'amount' => '100.00',
            'status' => 'pending',
        ]);
        PaymentRefundOrderAllocation::query()->create([
            'payment_refund_id' => $refund->id,
            'order_id' => $order->id,
            'refund_amount_minor' => 10000,
            'seller_debit_minor' => 7000,
            'platform_funded_minor' => 0,
            'other_refund_minor' => 3000,
            'allocated_by' => $vendor->id,
        ]);
        app(ReturnService::class)->attachRefund($return, (int) $refund->id, $vendor);

        $service = app(PaymentRefundService::class);
        $service->processSuccessfulRefund($refund);
        $service->processSuccessfulRefund($refund);
        $this->assertSame('completed', CustomerReturn::query()->findOrFail($return->id)->status->value);
        $this->assertDatabaseCount('seller_ledger_entries', 6);
        $this->assertDatabaseHas('seller_ledger_entries', [
            'payment_refund_id' => $refund->id,
            'entry_type' => 'refund_debit',
            'direction' => 'debit',
            'amount_minor' => 7000,
        ]);
        $this->assertSame(1, SellerLedgerEntry::query()
            ->where('payment_refund_id', $refund->id)
            ->where('entry_type', 'refund_debit')
            ->count());
        $this->assertSame(0, app(SettlementService::class)->balance($store->id)['held_balance_minor']);
    }

    public function test_configured_return_hold_blocks_release_and_cancel_releases_it(): void
    {
        $customer = $this->createUser();
        $store = $this->createStore();
        $this->setReturnPolicy(['hold_settlement_on_return' => true]);
        [$order, $item] = $this->createReturnOrder($customer, $store, 1);
        $this->createDeliveredShipment($order);
        $settlements = app(SettlementService::class);
        $settlements->recordPaidOrderEarnings($order);
        Sanctum::actingAs($customer);
        $response = $this->postJson("/api/v1/orders/{$order->id}/returns", [
            'reason' => 'Product defect.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ])->assertCreated();
        $returnId = (int) $response->json('data.id');

        $this->assertFalse($settlements->releaseIfEligible($order));
        $this->postJson("/api/v1/returns/{$returnId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertTrue($settlements->releaseIfEligible($order));
        $this->assertSame(7300, $settlements->balance($store->id)['available_balance_minor']);
        $this->assertSame(0, $settlements->balance($store->id)['held_balance_minor']);
    }

    public function test_return_refund_amount_is_derived_from_accepted_order_items_and_requires_explicit_funding_allocation(): void
    {
        $customer = $this->createUser();
        $vendor = $this->createUser();
        $admin = $this->createAdmin(['returns.manage', 'payments.manage']);
        $store = Store::query()->create([
            'owner_id' => $vendor->id,
            'name' => 'Refund return store',
            'slug' => Str::slug(Str::uuid()),
            'status' => 'active',
        ]);
        [$order, $item] = $this->createReturnOrder($customer, $store, 2);
        $return = CustomerReturn::query()->create([
            'reference' => 'RET-REFUND-01',
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'store_id' => $store->id,
            'reason' => 'Incorrect item.',
            'status' => 'partially_accepted',
        ]);
        ReturnItem::query()->create([
            'return_id' => $return->id,
            'order_item_id' => $item->id,
            'requested_quantity' => 2,
            'accepted_quantity' => 1,
        ]);
        $payment = Payment::query()->create([
            'order_group_id' => $order->order_group_id,
            'payment_number' => 'PAY-'.Str::random(10),
            'amount' => '200.00',
            'currency' => 'IDR',
            'status' => 'paid',
        ]);
        $transaction = PaymentTransaction::query()->create([
            'payment_id' => $payment->id,
            'transaction_number' => 'TRX-'.Str::random(10),
            'idempotency_key' => Str::random(20),
            'type' => 'payment',
            'status' => 'success',
            'amount' => '200.00',
        ]);
        $this->mock(PaymentLifecycleService::class)
            ->shouldReceive('initiateRefund')
            ->once()
            ->andReturnUsing(function (int $refundId, string $key): array {
                return ['refund' => PaymentRefund::query()->findOrFail($refundId), 'replayed' => false];
            });

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/returns/{$return->id}/refund", [
            'seller_debit_minor' => 7000,
            'platform_funded_minor' => 0,
            'amount_minor' => 1,
        ], ['Idempotency-Key' => 'return-refund-idem-1'])
            ->assertAccepted()
            ->assertJsonPath('data.amount', '100.00');
        $refund = PaymentRefund::query()->firstOrFail();
        $this->assertSame(10000, (int) $refund->orderAllocations()->value('refund_amount_minor'));
        $this->assertSame(7000, (int) $refund->orderAllocations()->value('seller_debit_minor'));
        $this->assertSame((int) $refund->id, (int) $return->fresh()->payment_refund_id);
    }

    public function test_return_policy_and_product_exclusion_are_enforced(): void
    {
        $customer = $this->createUser();
        $store = $this->createStore();
        $this->setReturnPolicy(['return_window_days' => 14]);
        [$order, $item] = $this->createReturnOrder($customer, $store, 1);
        $order->update(['delivered_at' => now()->subDays(15)]);
        Sanctum::actingAs($customer);
        $payload = [
            'reason' => 'No longer wanted.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ];
        $this->postJson("/api/v1/orders/{$order->id}/returns", $payload)->assertUnprocessable();

        $order->update(['delivered_at' => now()]);
        $admin = $this->createAdmin([]);
        app(ReturnService::class)->saveOverride([
            'product_id' => $item->product_id,
            'is_returnable' => false,
        ], $admin);
        $this->postJson("/api/v1/orders/{$order->id}/returns", $payload)->assertUnprocessable();
        $this->assertDatabaseCount('returns', 0);
    }

    public function test_vendor_cannot_read_foreign_return_and_cannot_resolve_dispute(): void
    {
        $customer = $this->createUser();
        [$firstVendor, $firstStore] = $this->createVendor(['returns.view', 'returns.review', 'disputes.view', 'disputes.manage']);
        [$otherVendor] = $this->createVendor(['returns.view', 'returns.review', 'disputes.view', 'disputes.manage']);
        $this->setReturnPolicy(['return_window_days' => 14]);
        [$order, $item] = $this->createReturnOrder($customer, $firstStore, 1);
        Sanctum::actingAs($customer);
        $returnId = (int) $this->postJson("/api/v1/orders/{$order->id}/returns", [
            'reason' => 'Damaged item.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');
        $disputeId = (int) $this->postJson("/api/v1/orders/{$order->id}/disputes", [
            'category' => 'damaged',
            'description' => 'The item was damaged.',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($otherVendor);
        $this->getJson("/api/v1/vendor/returns/{$returnId}")->assertNotFound();
        $this->getJson("/api/v1/vendor/disputes/{$disputeId}")->assertNotFound();

        Sanctum::actingAs($firstVendor);
        $this->patchJson("/api/v1/admin/disputes/{$disputeId}/resolve", [
            'outcome' => 'resolved',
            'reason' => 'Vendor decision is not final.',
            'refund_recommended' => false,
        ])->assertForbidden();
    }

    public function test_dispute_refund_requires_admin_allocation_and_releases_hold_only_after_provider_success(): void
    {
        $customer = $this->createUser();
        $vendor = $this->createUser();
        $admin = $this->createAdmin([
            'disputes.view',
            'disputes.resolve',
            'payments.manage',
        ]);
        $store = Store::query()->create([
            'owner_id' => $vendor->id,
            'name' => 'Dispute refund store',
            'slug' => Str::slug(Str::uuid()),
            'status' => 'active',
        ]);
        $this->setReturnPolicy(['hold_settlement_on_dispute' => true]);
        [$order] = $this->createReturnOrder($customer, $store, 1);
        $this->createDeliveredShipment($order);
        $settlements = app(SettlementService::class);
        $settlements->recordPaidOrderEarnings($order);
        $settlements->releaseIfEligible($order);

        Sanctum::actingAs($customer);
        $disputeId = (int) $this->postJson("/api/v1/orders/{$order->id}/disputes", [
            'category' => 'not_as_described',
            'description' => 'Product condition differs from listing.',
        ])->assertCreated()->json('data.id');
        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/admin/disputes/{$disputeId}/resolve", [
            'outcome' => 'resolved',
            'reason' => 'Customer refund approved; verify with provider.',
            'refund_recommended' => true,
        ])->assertOk();
        $this->assertSame(7300, $settlements->balance($store->id)['held_balance_minor']);

        $payment = Payment::query()->create([
            'order_group_id' => $order->order_group_id,
            'payment_number' => 'PAY-'.Str::random(10),
            'amount' => '200.00',
            'currency' => 'IDR',
            'status' => 'paid',
        ]);
        $transaction = PaymentTransaction::query()->create([
            'payment_id' => $payment->id,
            'transaction_number' => 'TRX-'.Str::random(10),
            'idempotency_key' => Str::random(20),
            'type' => 'payment',
            'status' => 'success',
            'amount' => '200.00',
        ]);
        $this->mock(PaymentLifecycleService::class)
            ->shouldReceive('initiateRefund')
            ->once()
            ->andReturnUsing(function (int $refundId, string $key): array {
                return ['refund' => PaymentRefund::query()->findOrFail($refundId), 'replayed' => false];
            });
        $this->postJson("/api/v1/admin/disputes/{$disputeId}/refund", [
            'amount_minor' => 10000,
            'seller_debit_minor' => 6000,
            'platform_funded_minor' => 3000,
        ], ['Idempotency-Key' => 'dispute-refund-001'])
            ->assertAccepted()
            ->assertJsonPath('data.amount', '100.00');
        $this->assertSame(7300, $settlements->balance($store->id)['held_balance_minor']);

        $refund = PaymentRefund::query()->firstOrFail();
        app(PaymentRefundService::class)->processSuccessfulRefund($refund);
        $this->assertSame(0, $settlements->balance($store->id)['held_balance_minor']);
        $this->assertDatabaseHas('dispute_events', [
            'dispute_id' => $disputeId,
            'event_type' => 'refund_completed',
        ]);
        $this->assertSame($transaction->id, (int) $refund->payment_transaction_id);
    }

    public function test_hold_records_when_a_manual_payout_is_already_in_progress(): void
    {
        $admin = $this->createAdmin(['payouts.manage']);
        $customer = $this->createUser();
        $store = $this->createStore();
        [$order] = $this->createReturnOrder($customer, $store, 1);
        $dispute = Dispute::query()->create([
            'reference' => 'DSP-PAYOUT-RISK-01',
            'order_id' => $order->id,
            'store_id' => $store->id,
            'created_by' => $customer->id,
            'customer_id' => $customer->id,
            'initiator_type' => 'customer',
            'category' => 'delivery',
            'description' => 'Transfer review requested.',
            'status' => 'open',
        ]);
        $payout = SellerPayout::query()->create([
            'store_id' => $store->id,
            'requested_by' => $customer->id,
            'idempotency_key' => 'in-flight-payout',
            'request_hash' => hash('sha256', 'payout'),
            'amount_minor' => 1000,
            'status' => 'processing',
            'bank_code' => 'BANK-TEST',
            'account_holder_name' => 'Seller',
            'account_number' => '1234567890',
            'requested_at' => now(),
            'transfer_reference' => 'MANUAL-AT-RISK-01',
        ]);
        $hold = app(SettlementService::class)->placeHold(
            $order,
            'dispute:payout-risk',
            'Dispute opened while transfer is in progress.',
            $admin->id,
            disputeId: (int) $dispute->id
        );

        $this->assertTrue($hold->payout_at_risk);
        $this->assertDatabaseHas('settlement_hold_events', [
            'settlement_hold_id' => $hold->id,
            'event_type' => 'placed_during_or_after_payout',
        ]);
        $this->assertSame('processing', $payout->fresh()->status);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('display_name');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('display_name')->nullable();
            $table->string('module')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });
        Schema::create('role_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            $table->primary(['role_id', 'user_id']);
        });
        Schema::create('permission_role', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();
            $table->primary(['permission_id', 'role_id']);
        });
        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('store_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
            $table->string('role');
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('order_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('order_group_number');
            $table->string('payment_status')->default('unpaid');
            $table->string('status')->default('pending');
            $table->decimal('grand_total', 15, 2)->nullable();
            $table->json('pricing_snapshot')->nullable();
            $table->decimal('seller_settlement_amount', 15, 2)->nullable();
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_group_id');
            $table->unsignedBigInteger('store_id');
            $table->string('store_name');
            $table->string('order_number')->unique();
            $table->string('status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            $table->string('payment_method')->nullable();
            $table->string('pricing_status')->default('finalized');
            $table->json('pricing_snapshot')->nullable();
            $table->decimal('seller_settlement_amount', 15, 2)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
        });
        Schema::create('shipments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->string('status');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_group_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->string('payment_number')->unique();
            $table->decimal('amount', 15, 2);
            $table->string('currency');
            $table->string('status');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payment_id');
            $table->string('transaction_number')->unique();
            $table->string('idempotency_key')->unique();
            $table->string('type');
            $table->string('status');
            $table->decimal('amount', 15, 2);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('payment_transaction_id')->nullable();
            $table->string('refund_number')->unique();
            $table->string('provider_refund_id')->nullable()->unique();
            $table->string('idempotency_key')->nullable()->unique();
            $table->string('request_hash', 64)->nullable();
            $table->string('provider_idempotency_key')->nullable()->unique();
            $table->string('provider_request_hash', 64)->nullable();
            $table->decimal('amount', 15, 2);
            $table->text('reason')->nullable();
            $table->json('response_payload')->nullable();
            $table->string('status');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_refund_order_allocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payment_refund_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('refund_amount_minor');
            $table->unsignedBigInteger('seller_debit_minor');
            $table->unsignedBigInteger('platform_funded_minor')->default(0);
            $table->unsignedBigInteger('other_refund_minor')->default(0);
            $table->unsignedBigInteger('allocated_by');
            $table->timestamps();
            $table->unique(['payment_refund_id', 'order_id']);
        });
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->text('description')->nullable();
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('sku')->nullable();
            $table->text('description')->nullable();
            $table->string('product_type')->default('physical');
            $table->decimal('price', 15, 2)->default(100);
            $table->decimal('compare_at_price', 15, 2)->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_featured')->default(false);
            $table->decimal('weight', 10, 2)->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->string('product_name');
            $table->string('product_sku')->nullable();
            $table->string('variant_name')->nullable();
            $table->string('variant_sku')->nullable();
            $table->json('variant_attributes')->nullable();
            $table->string('product_image')->nullable();
            $table->decimal('unit_price', 15, 2);
            $table->unsignedInteger('quantity');
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2);
            $table->decimal('total', 15, 2);
            $table->decimal('unit_weight', 12, 3)->nullable();
            $table->decimal('total_weight', 12, 3)->nullable();
            $table->json('pricing_snapshot')->nullable();
            $table->timestamps();
        });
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
            $table->unsignedBigInteger('product_id')->nullable()->unique();
            $table->unsignedBigInteger('category_id')->nullable()->unique();
            $table->boolean('is_returnable');
            $table->unsignedSmallInteger('return_window_days')->nullable();
            $table->unsignedBigInteger('updated_by');
            $table->timestamps();
        });
        Schema::create('returns', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('store_id');
            $table->string('reason_code')->nullable();
            $table->string('reason');
            $table->text('description')->nullable();
            $table->string('status')->default('requested');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('return_carrier')->nullable();
            $table->string('return_tracking_number')->nullable();
            $table->timestamp('return_shipped_at')->nullable();
            $table->timestamp('return_received_at')->nullable();
            $table->text('inspection_notes')->nullable();
            $table->unsignedBigInteger('inspected_by')->nullable();
            $table->timestamp('inspected_at')->nullable();
            $table->unsignedBigInteger('payment_refund_id')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
        Schema::create('return_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('return_id');
            $table->unsignedBigInteger('order_item_id');
            $table->unsignedInteger('requested_quantity');
            $table->unsignedInteger('accepted_quantity')->nullable();
            $table->timestamps();
            $table->unique(['return_id', 'order_item_id']);
        });
        Schema::create('return_evidence', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('return_id');
            $table->unsignedBigInteger('uploaded_by');
            $table->string('disk');
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type');
            $table->unsignedInteger('size_bytes');
            $table->timestamps();
        });
        Schema::create('return_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('return_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->string('event_type');
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');
        });
        Schema::create('disputes', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_item_id')->nullable();
            $table->unsignedBigInteger('return_id')->nullable();
            $table->unsignedBigInteger('payment_refund_id')->nullable();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('initiator_type');
            $table->string('category');
            $table->text('description');
            $table->string('status')->default('open');
            $table->unsignedBigInteger('assigned_admin_id')->nullable();
            $table->text('resolution')->nullable();
            $table->text('resolution_reason')->nullable();
            $table->boolean('refund_recommended')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('dispute_evidence', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('dispute_id');
            $table->unsignedBigInteger('uploaded_by');
            $table->string('disk');
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type');
            $table->unsignedInteger('size_bytes');
            $table->timestamps();
        });
        Schema::create('dispute_messages', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('dispute_id');
            $table->unsignedBigInteger('actor_id');
            $table->text('message');
            $table->boolean('is_internal')->default(false);
            $table->timestamps();
        });
        Schema::create('dispute_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('dispute_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->string('event_type');
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');
        });
        Schema::create('settlement_holds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('return_id')->nullable();
            $table->unsignedBigInteger('dispute_id')->nullable();
            $table->string('idempotency_reference')->unique();
            $table->string('reason');
            $table->boolean('payout_at_risk')->default(false);
            $table->string('status')->default('active');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('released_by')->nullable();
            $table->text('release_reason')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
        });
        Schema::create('settlement_hold_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('settlement_hold_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('event_type');
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->text('reason')->nullable();
            $table->timestamp('created_at');
        });
        Schema::create('settlement_policies', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('eligible_order_statuses');
            $table->boolean('require_shipment_delivered')->default(true);
            $table->unsignedSmallInteger('release_delay_days')->default(0);
            $table->boolean('block_pending_refunds')->default(true);
            $table->timestamps();
        });
        Schema::create('seller_payouts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->unsignedBigInteger('processed_by')->nullable();
            $table->string('idempotency_key');
            $table->string('request_hash', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->string('status');
            $table->string('bank_code');
            $table->string('bank_name')->nullable();
            $table->text('account_holder_name');
            $table->text('account_number');
            $table->text('rejection_reason')->nullable();
            $table->text('failure_reason')->nullable();
            $table->string('transfer_reference')->nullable()->unique();
            $table->string('completion_evidence')->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'idempotency_key']);
        });
        Schema::create('seller_payout_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payout_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->text('reason')->nullable();
            $table->string('transfer_reference')->nullable();
            $table->string('evidence_reference')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
        Schema::create('seller_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('order_group_id')->nullable();
            $table->unsignedBigInteger('payment_refund_id')->nullable();
            $table->unsignedBigInteger('payout_id')->nullable();
            $table->string('entry_type');
            $table->string('balance_bucket');
            $table->string('direction');
            $table->unsignedBigInteger('amount_minor');
            $table->string('reference');
            $table->string('idempotency_reference')->unique();
            $table->string('description');
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');
        });
    }

    private function createUser(): User
    {
        return User::query()->create([
            'name' => 'Test user',
            'email' => Str::uuid().'@example.test',
            'password' => 'password',
        ]);
    }

    private function createStore(): Store
    {
        return Store::query()->create([
            'owner_id' => $this->createUser()->id,
            'name' => 'Seller store',
            'slug' => Str::slug(Str::uuid()),
            'status' => 'active',
        ]);
    }

    private function createGroup(?User $customer = null): OrderGroup
    {
        $customer ??= $this->createUser();

        return OrderGroup::query()->create([
            'user_id' => $customer->id,
            'order_group_number' => 'GRP-'.Str::random(12),
        ]);
    }

    private function createOrder(Store $store, array $attributes = []): Order
    {
        $group = isset($attributes['order_group_id'])
            ? OrderGroup::query()->findOrFail($attributes['order_group_id'])
            : $this->createGroup();

        return Order::query()->create([
            'order_group_id' => $group->id,
            'store_id' => $store->id,
            'store_name' => $store->name,
            'order_number' => 'ORD-'.Str::random(12),
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'pricing_snapshot' => $this->snapshot(),
            ...$attributes,
        ]);
    }

    private function snapshot(array $overrides = []): array
    {
        $gross = $overrides['gross'] ?? 10000;
        $sellerDiscount = $overrides['seller_discount'] ?? 1000;
        $commission = $overrides['commission'] ?? 1000;
        $serviceFee = $overrides['service_fee'] ?? 200;
        $fixedFee = $overrides['fixed'] ?? 500;
        $settlement = $overrides['settlement'] ?? ($gross - $sellerDiscount - $commission - $serviceFee - $fixedFee);

        return [
            'currency' => 'IDR',
            'arithmetic_unit' => 'one_hundredth_idr',
            'buyer' => [
                'gross_subtotal_minor' => $gross,
                'platform_voucher_minor' => 2000,
            ],
            'seller' => [
                'seller_funded_discount_minor' => $sellerDiscount,
                'commission_minor' => $commission,
                'service_fee_minor' => $serviceFee,
                'fixed_fee_minor' => $fixedFee,
                'fixed_fee_basis' => $overrides['basis'] ?? 'per_order',
                'fixed_fee_policy_sources' => [],
                'settlement_minor' => $settlement,
            ],
        ];
    }

    private function createDeliveredShipment(Order $order): void
    {
        DB::table('shipments')->insert([
            'order_id' => $order->id,
            'status' => 'delivered',
            'delivered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createVendor(array $permissions): array
    {
        $vendor = $this->createUser();
        $role = Role::query()->create(['name' => 'vendor-'.Str::random(5), 'display_name' => 'Vendor']);
        $vendor->roles()->attach($role);
        foreach ($permissions as $permissionName) {
            $permission = Permission::query()->firstOrCreate(
                ['name' => $permissionName],
                ['display_name' => $permissionName, 'module' => 'Settlement']
            );
            $role->permissions()->attach($permission);
        }
        $store = Store::query()->create([
            'owner_id' => $vendor->id,
            'name' => 'Vendor owned store',
            'slug' => Str::slug(Str::uuid()),
            'status' => 'active',
        ]);

        return [$vendor, $store];
    }

    private function createAdmin(array $permissions): User
    {
        $admin = $this->createUser();
        $role = Role::query()->create(['name' => 'admin', 'display_name' => 'Admin']);
        $admin->roles()->attach($role);
        foreach ($permissions as $permissionName) {
            $permission = Permission::query()->firstOrCreate(
                ['name' => $permissionName],
                ['display_name' => $permissionName, 'module' => 'Settlement']
            );
            $role->permissions()->attach($permission);
        }

        return $admin;
    }

    private function creditAvailable(Store $store, int $amount): void
    {
        SellerLedgerEntry::query()->create([
            'store_id' => $store->id,
            'entry_type' => 'settlement_release',
            'balance_bucket' => 'available',
            'direction' => 'credit',
            'amount_minor' => $amount,
            'reference' => 'settlement-fixture-'.$store->id,
            'idempotency_reference' => 'fixture:available:'.$store->id,
            'description' => 'Fixture balance from released settlement.',
            'created_at' => now(),
        ]);
    }

    private function requestPayout(Store $store, string $key): int
    {
        return (int) $this->postJson('/api/v1/vendor/payouts', [
            'store_id' => $store->id,
            'bank_code' => 'BANK-TEST',
            'account_holder_name' => 'Seller Example',
            'account_number' => '1122334455',
        ], ['Idempotency-Key' => $key])->assertCreated()->json('data.id');
    }

    private function setReturnPolicy(array $overrides = []): void
    {
        app(ReturnService::class)->updatePolicy([
            'return_window_days' => 14,
            'vendor_response_hours' => null,
            'dispute_resolution_hours' => null,
            'eligible_order_statuses' => ['delivered', 'completed'],
            'reason_categories' => [],
            'hold_settlement_on_return' => false,
            'hold_settlement_on_dispute' => false,
            ...$overrides,
        ]);
    }

    private function createReturnOrder(User $customer, Store $store, int $quantity): array
    {
        $group = $this->createGroup($customer);
        $order = $this->createOrder($store, [
            'order_group_id' => $group->id,
            'status' => 'delivered',
            'payment_status' => 'paid',
            'delivered_at' => now(),
            'pricing_snapshot' => $this->snapshot(),
        ]);
        $product = Product::query()->create([
            'store_id' => $store->id,
            'name' => 'Return test product',
            'slug' => Str::slug(Str::uuid()),
            'sku' => Str::upper(Str::random(8)),
            'price' => '100.00',
            'status' => 'active',
        ]);
        $lineAmount = 100 * $quantity;
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => '100.00',
            'quantity' => $quantity,
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'subtotal' => number_format($lineAmount, 2, '.', ''),
            'total' => number_format($lineAmount, 2, '.', ''),
            'pricing_snapshot' => [],
        ]);

        return [$order, $item];
    }
}
