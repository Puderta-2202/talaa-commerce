<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ActivateStoreRequest;
use App\Http\Requests\RejectStoreRequest;
use App\Models\Store;
use App\Modules\StoreManagement\Services\StoreActivationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreController extends Controller
{
    public function __construct(
        private StoreActivationService $storeActivationService
    ) {}

    /**
     * List stores.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Store::with([
            'owner:id,name,email',
            'sellerApplication:id,user_id,business_name,status',
        ]);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $stores = $query
            ->latest()
            ->paginate(15);

        return response()->json([
            'success' => true,
            'message' => 'Stores retrieved successfully.',
            'data' => $stores,
        ]);
    }

    /**
     * Show store details.
     */
    public function show(Store $store): JsonResponse
    {
        $store->load([
            'owner:id,name,email',
            'sellerApplication',
            'members.user:id,name,email',
            'reviews.reviewer:id,name,email',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Store details retrieved successfully.',
            'data' => $store,
        ]);
    }

    /**
     * Activate store.
     */
    public function activate(
        ActivateStoreRequest $request,
        Store $store
    ): JsonResponse {
        $activatedStore = $this->storeActivationService->activate(
            $store,
            $request->user(),
            $request->validated('notes')
        );

        return response()->json([
            'success' => true,
            'message' => 'Store activated successfully.',
            'data' => $activatedStore,
        ]);
    }

    /**
     * Reject store.
     */
    public function reject(
        RejectStoreRequest $request,
        Store $store
    ): JsonResponse {
        $rejectedStore = $this->storeActivationService->reject(
            $store,
            $request->user(),
            $request->validated('reason')
        );

        return response()->json([
            'success' => true,
            'message' => 'Store rejected successfully.',
            'data' => $rejectedStore,
        ]);
    }
}
