<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Models\Dispute;
use App\Modules\Returns\Services\DisputeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DisputeController extends Controller
{
    public function __construct(private readonly DisputeService $disputes) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->disputes->accessibleDisputes($request->user(), 'customer')->paginate(15),
        ]);
    }

    public function show(Request $request, Dispute $dispute): JsonResponse
    {
        $dispute = $this->disputes->accessibleDisputes($request->user(), 'customer')
            ->whereKey($dispute->id)
            ->firstOrFail();

        return response()->json(['success' => true, 'data' => $dispute]);
    }
}
