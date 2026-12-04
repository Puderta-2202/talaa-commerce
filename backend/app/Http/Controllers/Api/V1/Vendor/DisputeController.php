<?php

namespace App\Http\Controllers\Api\V1\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateDisputeRequest;
use App\Http\Requests\DisputeMessageRequest;
use App\Models\Dispute;
use App\Modules\Order\Services\OrderAccessService;
use App\Modules\Returns\Services\DisputeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DisputeController extends Controller
{
    public function __construct(
        private readonly DisputeService $disputes,
        private readonly OrderAccessService $orderAccess
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->disputes->accessibleDisputes($request->user(), 'vendor')->paginate(15),
        ]);
    }

    public function show(Request $request, Dispute $dispute): JsonResponse
    {
        $this->assertStoreAccess($request, $dispute);
        $dispute = $this->disputes->accessibleDisputes($request->user(), 'vendor')
            ->whereKey($dispute->id)
            ->firstOrFail();

        return response()->json(['success' => true, 'data' => $dispute]);
    }

    public function store(
        CreateDisputeRequest $request,
        int $order
    ): JsonResponse {
        $dispute = $this->disputes->createVendor(
            $request->user(),
            $order,
            $request->validated(),
            $request->file('evidence', [])
        );

        return response()->json(['success' => true, 'data' => $dispute], 201);
    }

    public function respond(
        DisputeMessageRequest $request,
        Dispute $dispute
    ): JsonResponse {
        $this->assertStoreAccess($request, $dispute);
        $updated = $this->disputes->respond(
            $dispute,
            $request->user(),
            $request->validated('message')
        );

        return response()->json(['success' => true, 'data' => $updated]);
    }

    private function assertStoreAccess(Request $request, Dispute $dispute): void
    {
        abort_unless(
            $this->orderAccess->canAccessStore($request->user(), (int) $dispute->store_id),
            404
        );
    }
}
