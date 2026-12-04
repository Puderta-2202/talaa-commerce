<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAddressRequest;
use App\Http\Requests\UpdateAddressRequest;
use App\Models\Address;
use App\Modules\Address\Services\AddressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AddressController extends Controller
{
    public function __construct(
        protected AddressService $addressService
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Addresses retrieved successfully.',
            'data' => $this->addressService
                ->listForUser((int) $request->user()->id)
                ->map(fn (Address $address) => $this->present($address)),
        ]);
    }

    public function store(StoreAddressRequest $request): JsonResponse
    {
        $address = $this->addressService->createForUser(
            (int) $request->user()->id,
            $request->validated()
        );

        return response()->json([
            'success' => true,
            'message' => 'Address created successfully.',
            'data' => $this->present($address),
        ], 201);
    }

    public function show(Request $request, int $address): JsonResponse
    {
        $address = $this->addressService->findForUser(
            (int) $request->user()->id,
            $address
        );

        return response()->json([
            'success' => true,
            'message' => 'Address retrieved successfully.',
            'data' => $this->present($address),
        ]);
    }

    public function update(UpdateAddressRequest $request, int $address): JsonResponse
    {
        $address = $this->addressService->updateForUser(
            (int) $request->user()->id,
            $address,
            $request->validated()
        );

        return response()->json([
            'success' => true,
            'message' => 'Address updated successfully.',
            'data' => $this->present($address),
        ]);
    }

    public function destroy(Request $request, int $address): JsonResponse
    {
        $this->addressService->deleteForUser(
            (int) $request->user()->id,
            $address
        );

        return response()->json([
            'success' => true,
            'message' => 'Address deleted successfully.',
            'data' => null,
        ]);
    }

    public function makeDefault(Request $request, int $address): JsonResponse
    {
        $address = $this->addressService->makeDefault(
            (int) $request->user()->id,
            $address
        );

        return response()->json([
            'success' => true,
            'message' => 'Default address updated successfully.',
            'data' => $this->present($address),
        ]);
    }

    private function present(Address $address): array
    {
        return [
            'id' => $address->id,
            'recipient_name' => $address->recipient_name,
            'phone' => $address->phone,
            'label' => $address->label,
            'country_code' => $address->country_code,
            'province' => $address->province,
            'city' => $address->city,
            'district' => $address->district,
            'village' => $address->village,
            'postal_code' => $address->postal_code,
            'address_detail' => $address->address_detail,
            'notes' => $address->notes,
            'is_default' => $address->is_default,
            'created_at' => $address->created_at,
            'updated_at' => $address->updated_at,
        ];
    }
}
