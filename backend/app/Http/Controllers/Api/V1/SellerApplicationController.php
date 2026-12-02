<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SubmitSellerApplicationRequest;
use App\Models\SellerApplication;
use App\Modules\Vendor\Services\SellerApplicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SellerApplicationController extends Controller
{
    public function __construct(
        private SellerApplicationService $sellerApplicationService
    ) {}

    /**
     * Submit a seller application.
     */
    public function store(
        SubmitSellerApplicationRequest $request
    ): JsonResponse {
        $application = $this->sellerApplicationService->submit(
            $request->user(),
            $request->validated()
        );

        return response()->json([
            'success' => true,
            'message' => 'Seller application submitted successfully.',
            'data' => $application,
        ], 201);
    }

    /**
     * Get the authenticated user's latest seller application.
     */
    public function me(Request $request): JsonResponse
    {
        $application = $request->user()
            ->sellerApplications()
            ->with(['documents', 'reviews.reviewer'])
            ->latest()
            ->first();

        return response()->json([
            'success' => true,
            'message' => $application
                ? 'Seller application retrieved successfully.'
                : 'No seller application found.',
            'data' => $application,
        ]);
    }

    /**
     * Get a specific application owned by the authenticated user.
     */
    public function show(Request $request, SellerApplication $sellerApplication): JsonResponse
    {
        if ($sellerApplication->user_id !== $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'You are not allowed to access this application.',
            ], 403);
        }

        $sellerApplication->load(['documents', 'reviews.reviewer']);

        return response()->json([
            'success' => true,
            'data' => $sellerApplication,
        ]);
    }
}
