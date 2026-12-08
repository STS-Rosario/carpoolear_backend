<?php

namespace Tests\Feature\Http;

use STS\Http\Middleware\UserAdmin;
use STS\Models\ManualIdentityValidation;
use STS\Models\User;
use Tests\TestCase;

class ManualIdentityValidationCompletionsReportApiTest extends TestCase
{
    private const URL = 'api/admin/manual-identity-validation-completions-report';

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => true])->saveQuietly();

        return $user->fresh();
    }

    private function actingAsAdmin(User $admin): void
    {
        $this->actingAs($admin, 'api');
        $this->withoutMiddleware(UserAdmin::class);
    }

    private function approvedValidation(
        User $endUser,
        User $reviewer,
        string $reviewedAt
    ): ManualIdentityValidation {
        return ManualIdentityValidation::create([
            'user_id' => $endUser->id,
            'paid' => true,
            'paid_at' => $reviewedAt,
            'submitted_at' => $reviewedAt,
            'review_status' => ManualIdentityValidation::REVIEW_STATUS_APPROVED,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => $reviewedAt,
        ]);
    }

    public function test_report_groups_approved_manual_reviews_by_admin_with_total_row(): void
    {
        $actingAdmin = $this->admin();
        $this->actingAsAdmin($actingAdmin);

        $reviewerA = User::factory()->create(['name' => 'Reviewer A']);
        $reviewerB = User::factory()->create(['name' => 'Reviewer B']);
        $endUser = User::factory()->create();

        $this->approvedValidation($endUser, $reviewerA, '2026-07-05 10:00:00');
        $this->approvedValidation(User::factory()->create(), $reviewerA, '2026-07-15 12:00:00');
        $this->approvedValidation(User::factory()->create(), $reviewerB, '2026-07-20 08:00:00');

        ManualIdentityValidation::create([
            'user_id' => User::factory()->create()->id,
            'paid' => true,
            'paid_at' => '2026-07-10 10:00:00',
            'submitted_at' => '2026-07-10 10:00:00',
            'review_status' => ManualIdentityValidation::REVIEW_STATUS_REJECTED,
            'reviewed_by' => $reviewerA->id,
            'reviewed_at' => '2026-07-10 10:00:00',
        ]);

        ManualIdentityValidation::create([
            'user_id' => User::factory()->create()->id,
            'paid' => true,
            'paid_at' => '2026-08-01 00:00:00',
            'submitted_at' => '2026-08-01 00:00:00',
            'review_status' => 'approve',
            'reviewed_by' => $reviewerA->id,
            'reviewed_at' => '2026-08-01 00:00:00',
        ]);

        $response = $this->getJson(self::URL.'?from=2026-07-01&to=2026-07-31')->assertOk();

        $response->assertJson([
            'filters' => [
                'from' => '2026-07-01',
                'to' => '2026-07-31',
            ],
            'rows' => [
                ['admin_id' => $reviewerA->id, 'admin_name' => 'Reviewer A', 'verifications_completed' => 2],
                ['admin_id' => $reviewerB->id, 'admin_name' => 'Reviewer B', 'verifications_completed' => 1],
                ['admin_id' => null, 'admin_name' => 'TOTAL', 'verifications_completed' => 3],
            ],
        ]);
    }
}
