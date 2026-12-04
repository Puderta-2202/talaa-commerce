<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DisputeEvidence;
use App\Models\ReturnEvidence;
use App\Modules\Order\Services\OrderAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EvidenceController extends Controller
{
    public function __construct(private readonly OrderAccessService $orderAccess) {}

    public function returnEvidence(Request $request, ReturnEvidence $evidence): StreamedResponse
    {
        $return = $evidence->customerReturn()->firstOrFail();
        $this->authorizeCase(
            $request,
            (int) $return->customer_id,
            (int) $return->store_id,
            'returns.view'
        );

        return Storage::disk($evidence->disk)->download(
            $evidence->path,
            $evidence->original_name,
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']
        );
    }

    public function disputeEvidence(Request $request, DisputeEvidence $evidence): StreamedResponse
    {
        $dispute = $evidence->dispute()->firstOrFail();
        $this->authorizeCase(
            $request,
            (int) $dispute->customer_id,
            (int) $dispute->store_id,
            'disputes.view'
        );

        return Storage::disk($evidence->disk)->download(
            $evidence->path,
            $evidence->original_name,
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']
        );
    }

    private function authorizeCase(
        Request $request,
        int $customerId,
        int $storeId,
        string $permission
    ): void {
        $user = $request->user();
        if ((int) $user->id === $customerId) {
            return;
        }

        abort_unless(
            $user->hasPermission($permission)
                && $this->orderAccess->canAccessStore($user, $storeId),
            404
        );
    }
}
