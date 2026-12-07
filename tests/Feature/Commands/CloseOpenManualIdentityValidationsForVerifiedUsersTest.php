<?php

namespace Tests\Feature\Commands;

use STS\Models\ManualIdentityValidation;
use STS\Models\User;
use STS\Services\IdentityVerificationOutcome;
use Tests\TestCase;

class CloseOpenManualIdentityValidationsForVerifiedUsersTest extends TestCase
{
    public function test_dry_run_counts_without_closing_manual_rows(): void
    {
        $user = User::factory()->create([
            'identity_validated' => true,
            'identity_validation_type' => 'manual',
            'identity_validated_at' => now(),
        ]);
        $open = ManualIdentityValidation::create([
            'user_id' => $user->id,
            'paid' => true,
            'paid_at' => now(),
            'submitted_at' => now(),
            'review_status' => ManualIdentityValidation::REVIEW_STATUS_PENDING,
        ]);

        $this->artisan('manual-identity-validations:close-for-verified-users', ['--dry-run' => true])
            ->expectsOutputToContain('Would close 1 open manual validation row(s) for 1 user(s).')
            ->assertSuccessful();

        $this->assertSame(ManualIdentityValidation::REVIEW_STATUS_PENDING, $open->fresh()->review_status);
        $this->assertDatabaseMissing('identity_verification_events', [
            'user_id' => $user->id,
            'name' => IdentityVerificationOutcome::NAME_CLOSED_AFTER_USER_VERIFIED,
            'related_id' => $open->id,
        ]);
    }

    public function test_command_closes_open_manual_for_verified_manual_user_with_event(): void
    {
        $user = User::factory()->create([
            'identity_validated' => true,
            'identity_validation_type' => 'manual',
            'identity_validated_at' => now(),
        ]);
        $open = ManualIdentityValidation::create([
            'user_id' => $user->id,
            'paid' => true,
            'paid_at' => now(),
            'submitted_at' => now(),
            'review_status' => ManualIdentityValidation::REVIEW_STATUS_PENDING,
        ]);

        $this->artisan('manual-identity-validations:close-for-verified-users')
            ->expectsOutputToContain('Closed 1 open manual validation row(s) for 1 user(s).')
            ->assertSuccessful();

        $this->assertSame(ManualIdentityValidation::REVIEW_STATUS_CLOSED, $open->fresh()->review_status);
        $this->assertDatabaseHas('identity_verification_events', [
            'user_id' => $user->id,
            'method' => 'manual',
            'name' => IdentityVerificationOutcome::NAME_CLOSED_AFTER_USER_VERIFIED,
            'related_id' => $open->id,
        ]);
    }

    public function test_command_uses_closed_after_mp_success_for_mercado_pago_verified_users(): void
    {
        $user = User::factory()->create([
            'identity_validated' => true,
            'identity_validation_type' => 'mercado_pago',
            'identity_validated_at' => now(),
        ]);
        $open = ManualIdentityValidation::create([
            'user_id' => $user->id,
            'paid' => true,
            'paid_at' => now(),
            'submitted_at' => now(),
            'review_status' => ManualIdentityValidation::REVIEW_STATUS_PENDING,
        ]);

        $this->artisan('manual-identity-validations:close-for-verified-users')
            ->expectsOutputToContain('Closed 1 open manual validation row(s) for 1 user(s).')
            ->assertSuccessful();

        $this->assertSame(ManualIdentityValidation::REVIEW_STATUS_CLOSED, $open->fresh()->review_status);
        $this->assertDatabaseHas('identity_verification_events', [
            'user_id' => $user->id,
            'method' => 'manual',
            'name' => IdentityVerificationOutcome::NAME_CLOSED_AFTER_MP_SUCCESS,
            'related_id' => $open->id,
        ]);
    }
}