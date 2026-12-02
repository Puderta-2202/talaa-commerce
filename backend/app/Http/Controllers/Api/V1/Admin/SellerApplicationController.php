<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ApproveSellerApplicationRequest;
use App\Http\Requests\RejectSellerApplicationRequest;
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
     * List seller applications.
     */
    public function index(Request $request): JsonResponse
    {
        $query = SellerApplication::with('user:id,name,email')
            ->withCount('documents');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $applications = $query
            ->latest()
            ->paginate(15);

        return response()->json([
            'success' => true,
            'message' => 'Seller applications retrieved successfully.',
            'data' => $applications,
        ]);
    }

    /**
     * Show seller application details.
     */
    public function show(SellerApplication $sellerApplication): JsonResponse
    {
        $sellerApplication->load([
            'user:id,name,email',
            'documents',
            'reviews.reviewer:id,name,email',
        ]);

        return response()->json([
            'success' => true,
            'data' => $sellerApplication,
        ]);
    }

    /**
     * Approve seller application.
     */
    public function approve(
        ApproveSellerApplicationRequest $request,
        SellerApplication $sellerApplication
    ): JsonResponse {
        $application = $this->sellerApplicationService->approve(
            $sellerApplication,
            $request->user(),
            $request->validated('notes')
        );

        return response()->json([
            'success' => true,
            'message' => 'Seller application approved successfully.',
            'data' => $application,
        ]);
    }

    /**
     * Reject seller application.
     */
    public function reject(
        RejectSellerApplicationRequest $request,
        SellerApplication $sellerApplication
    ): JsonResponse {
        $application = $this->sellerApplicationService->reject(
            $sellerApplication,
            $request->user(),
            $request->validated('reason')
        );

        return response()->json([
            'success' => true,
            'message' => 'Seller application rejected successfully.',
            'data' => $application,
        ]);
    }
}
