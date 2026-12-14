<?php

namespace STS\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use STS\Models\PaymentAttempt;
use STS\Models\Trip;
use STS\Models\User;

class ClubCarpoolearSelladoWaiverService
{
    public function waiveRecentUnpaidSelladoTrips(User $user, ?Carbon $now = null): int
    {
        $now = $now ?? now();
        $since = $now->copy()->subHours(24);

        $trips = Trip::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', $since)
            ->where('needs_sellado', true)
            ->where('state', '!=', Trip::STATE_READY)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('payment_attempts')
                    ->whereColumn('payment_attempts.trip_id', 'trips.id')
                    ->where('payment_attempts.payment_status', PaymentAttempt::STATUS_COMPLETED);
            })
            ->get();

        $waivedCount = 0;
        $friendTripAlertService = app(FriendTripAlertService::class);

        foreach ($trips as $trip) {
            PaymentAttempt::query()->create([
                'trip_id' => $trip->id,
                'user_id' => $trip->user_id,
                'payment_id' => 'club_carpoolear_waiver:'.$trip->id,
                'payment_status' => PaymentAttempt::STATUS_COMPLETED,
                'amount_cents' => 0,
                'paid_at' => $now,
                'payment_data' => [
                    'source' => 'club_carpoolear_waiver',
                    'transaction_amount' => 0,
                ],
            ]);

            $trip->setStateReady()->save();
            $friendTripAlertService->notifyIfVisible($trip->fresh());
            $waivedCount++;
        }

        return $waivedCount;
    }
}
