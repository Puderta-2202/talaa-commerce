<?php

namespace App\Http\Controllers\Api\V1\Vendor;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReturnInspectionRequest;
use App\Http\Requests\VendorReturnReviewRequest;
use App\Models\CustomerReturn;
use App\Modules\Order\Services\OrderAccessService;
use App\Modules\Returns\Services\ReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReturnController extends Controller
{
    public function __construct(
        private readonly ReturnService $returns,
        private readonly OrderAccessService $orderAccess
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->returns->accessibleReturns($request->user(), true)->paginate(15),
        ]);
    }

    public function show(Request $request, CustomerReturn $return): JsonResponse
    {
        $this->assertStoreAccess($request, $return);
        $return = $this->returns->accessibleReturns($request->user(), true)
            ->whereKey($return->id)
            ->firstOrFail();

        return response()->json(['success' => true, 'data' => $return]);
    }

    public function review(
        VendorReturnReviewRequest $request,
        CustomerReturn $return
    ): JsonResponse {
        $this->assertStoreAccess($request, $return);
        $data = $request->validated();
        $updated = $this->returns->review(
            $return,
            $request->user(),
            $data['decision'] === 'approve',
            $data['reason'] ?? null
        );

        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function receive(Request $request, CustomerReturn $return): JsonResponse
    {
        $this->assertStoreAccess($request, $return);
        $updated = $this->returns->receive($return, $request->user());

        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function inspect(
        ReturnInspectionRequest $request,
        CustomerReturn $return
    ): JsonResponse {
        $this->assertStoreAccess($request, $return);
        $data = $request->validated();
        $updated = $this->returns->inspect(
            $return,
            $request->user(),
            $data['items'],
            $data['notes'] ?? null
        );

        return response()->json(['success' => true, 'data' => $updated]);
    }

    private function assertStoreAccess(Request $request, CustomerReturn $return): void
    {
        abort_unless(
            $this->orderAccess->canAccessStore($request->user(), (int) $return->store_id),
            404
        );
    }
}
