<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\AddCartItemRequest;
use App\Http\Requests\UpdateCartItemRequest;
use App\Modules\Cart\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CartController extends Controller
{
    public function __construct(
        protected CartService $cartService
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Cart retrieved successfully.',
            'data' => $this->cartService->getCart((int) $request->user()->id),
        ]);
    }

    public function addItem(AddCartItemRequest $request): JsonResponse
    {
        $data = $request->validated();
        $cart = $this->cartService->addItem(
            (int) $request->user()->id,
            (int) $data['product_id'],
            isset($data['product_variant_id']) ? (int) $data['product_variant_id'] : null,
            (int) ($data['quantity'] ?? 1)
        );

        return response()->json([
            'success' => true,
            'message' => 'Cart item added successfully.',
            'data' => $cart,
        ], 201);
    }

    public function updateItem(
        UpdateCartItemRequest $request,
        int $cartItem
    ): JsonResponse {
        $cart = $this->cartService->updateItem(
            (int) $request->user()->id,
            $cartItem,
            (int) $request->validated('quantity')
        );

        return response()->json([
            'success' => true,
            'message' => 'Cart item quantity updated successfully.',
            'data' => $cart,
        ]);
    }

    public function removeItem(Request $request, int $cartItem): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Cart item removed successfully.',
            'data' => $this->cartService->removeItem(
                (int) $request->user()->id,
                $cartItem
            ),
        ]);
    }

    public function clear(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Cart cleared successfully.',
            'data' => $this->cartService->clearCart((int) $request->user()->id),
        ]);
    }
}
