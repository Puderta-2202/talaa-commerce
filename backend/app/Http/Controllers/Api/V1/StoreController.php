<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateStoreRequest;
use App\Modules\StoreManagement\Services\StoreService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Http\Requests\UpdateStoreRequest;
use App\Modules\StoreManagement\Services\StoreSettingsService;

class StoreController extends Controller
{
    public function __construct(
        protected StoreService $storeService
    ) {}

    /**
     * Create a new store.
     */
    public function store(CreateStoreRequest $request): JsonResponse
    {
        $store = $this->storeService->create(
            $request->user(),
            $request->validated()
        );

        return response()->json([
            'success' => true,
            'message' => 'Store created successfully.',
            'data' => $store,
        ], 201);
    }

    /**
     * Get stores owned by the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $stores = $request->user()
            ->ownedStores()
            ->latest()
            ->paginate(15);

        return response()->json([
            'success' => true,
            'message' => 'Stores retrieved successfully.',
            'data' => $stores,
        ]);
    }

    /**
     * Get store details owned by the authenticated user.
     */
    public function show(Request $request, int $store): JsonResponse
    {
        $store = $request->user()
            ->ownedStores()
            ->with('members.user')
            ->findOrFail($store);

        return response()->json([
            'success' => true,
            'message' => 'Store details retrieved successfully.',
            'data' => $store,
        ]);
    }

    /**
     * Update store settings.
     */
    public function update(
        UpdateStoreRequest $request,
        int $store,
        StoreSettingsService $storeSettingsService
    ): JsonResponse {
        $storeModel = \App\Models\Store::findOrFail($store);

        $updatedStore = $storeSettingsService->update(
            $storeModel,
            $request->user(),
            $request->validated()
        );

        return response()->json([
            'success' => true,
            'message' => 'Store settings updated successfully.',
            'data' => $updatedStore,
        ]);
    }

}
