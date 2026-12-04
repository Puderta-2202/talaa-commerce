<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateDisputeRequest;
use App\Http\Requests\ReturnShipmentRequest;
use App\Http\Requests\SubmitReturnRequest;
use App\Models\CustomerReturn;
use App\Modules\Returns\Services\DisputeService;
use App\Modules\Returns\Services\ReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReturnController extends Controller
{
    public function __construct(
        private readonly ReturnService $returns,
        private readonly DisputeService $disputes
    ) {}

    public function index(Request $request): JsonResponse
    {
        $page = $this->returns->accessibleReturns($request->user())->paginate(15);

        return response()->json(['success' => true, 'data' => $page]);
    }

    public function store(SubmitReturnRequest $request, int $order): JsonResponse
    {
        $return = $this->returns->create(
            $request->user(),
            $order,
            $request->validated(),
            $request->file('evidence', [])
        );

        return response()->json([
            'success' => true,
            'message' => 'Return request submitted for vendor review.',
            'data' => $return,
        ], 201);
    }

    public function show(Request $request, CustomerReturn $return): JsonResponse
    {
        $return = $this->returns->accessibleReturns($request->user())
            ->whereKey($return->id)
            ->firstOrFail();

        return response()->json(['success' => true, 'data' => $return]);
    }

    public function cancel(Request $request, CustomerReturn $return): JsonResponse
    {
        $updated = $this->returns->cancel($return, $request->user());

        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function shipment(
        ReturnShipmentRequest $request,
        CustomerReturn $return
    ): JsonResponse {
        $data = $request->validated();
        $updated = $this->returns->submitShipment(
            $return,
            $request->user(),
            $data['carrier'],
            $data['tracking_number']
        );

        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function openDispute(
        CreateDisputeRequest $request,
        CustomerReturn $return
    ): JsonResponse {
        abort_unless((int) $return->customer_id === (int) $request->user()->id, 404);
        $dispute = $this->disputes->createCustomer(
            $request->user(),
            (int) $return->order_id,
            [
                ...$request->validated(),
                'return_id' => $return->id,
            ],
            $request->file('evidence', [])
        );

        return response()->json(['success' => true, 'data' => $dispute], 201);
    }

    public function createOrderDispute(
        CreateDisputeRequest $request,
        int $order
    ): JsonResponse {
        $dispute = $this->disputes->createCustomer(
            $request->user(),
            $order,
            $request->validated(),
            $request->file('evidence', [])
        );

        return response()->json(['success' => true, 'data' => $dispute], 201);
    }
}
