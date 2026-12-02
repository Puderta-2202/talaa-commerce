<?php

namespace App\Modules\Vendor\Services;

use App\Models\Role;
use App\Models\User;
use App\Models\SellerApplication;
use App\Models\SellerApplicationReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SellerApplicationService
{
    /**
     * Submit a seller application.
     */
    public function submit(User $user, array $data): SellerApplication
    {
        return DB::transaction(function () use ($user, $data) {

            $existingApplication = SellerApplication::where('user_id', $user->id)
                ->whereIn('status', ['pending', 'under_review'])
                ->exists();

            if ($existingApplication) {
                throw ValidationException::withMessages([
                    'application' => 'You already have an active seller application.',
                ]);
            }

            $application = SellerApplication::create([
                'user_id' => $user->id,
                'business_name' => $data['business_name'],
                'business_type' => $data['business_type'],
                'description' => $data['description'] ?? null,
                'business_email' => $data['business_email'] ?? null,
                'business_phone' => $data['business_phone'] ?? null,
                'business_website' => $data['business_website'] ?? null,
                'status' => 'pending',
                'submitted_at' => now(),
            ]);

            SellerApplicationReview::create([
                'seller_application_id' => $application->id,
                'reviewer_id' => null,
                'action' => 'submitted',
                'notes' => 'Seller application submitted.',
            ]);

            return $application->load(['documents', 'reviews']);
        });
    }

    /**
     * Approve a seller application.
     */
    public function approve(
        SellerApplication $application,
        User $reviewer,
        ?string $notes = null
    ): SellerApplication {
        return DB::transaction(function () use ($application, $reviewer, $notes) {

            $application = SellerApplication::whereKey($application->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($application->status, ['pending', 'under_review'])) {
                throw ValidationException::withMessages([
                    'application' => 'This application cannot be approved.',
                ]);
            }

            $vendorRole = Role::where('name', 'vendor')->firstOrFail();

            // Preserve existing roles, including Customer.
            $application->user->roles()->syncWithoutDetaching([
                $vendorRole->id,
            ]);

            $application->update([
                'status' => 'approved',
                'reviewed_at' => now(),
                'rejection_reason' => null,
            ]);

            SellerApplicationReview::create([
                'seller_application_id' => $application->id,
                'reviewer_id' => $reviewer->id,
                'action' => 'approved',
                'notes' => $notes,
            ]);

            return $application->fresh([
                'user.roles',
                'documents',
                'reviews.reviewer',
            ]);
        });
    }

    /**
     * Reject a seller application.
     */
    public function reject(
        SellerApplication $application,
        User $reviewer,
        string $reason
    ): SellerApplication {
        return DB::transaction(function () use ($application, $reviewer, $reason) {

            $application = SellerApplication::whereKey($application->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($application->status, ['pending', 'under_review'])) {
                throw ValidationException::withMessages([
                    'application' => 'This application cannot be rejected.',
                ]);
            }

            $application->update([
                'status' => 'rejected',
                'rejection_reason' => $reason,
                'reviewed_at' => now(),
            ]);

            SellerApplicationReview::create([
                'seller_application_id' => $application->id,
                'reviewer_id' => $reviewer->id,
                'action' => 'rejected',
                'notes' => $reason,
            ]);

            return $application->fresh([
                'user',
                'documents',
                'reviews.reviewer',
            ]);
        });
    }
}
