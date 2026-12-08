<?php

namespace STS\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use STS\Models\ManualIdentityValidation;
use STS\Models\PaymentAttempt;

class IncomeReportService
{
    private const MANUAL_CARPOOLEAR_SHARE = 0.25;

    private const PROJECT_SHARE_AFTER_STS = 0.90;

    /**
     * @return array{
     *     filters: array{from: string, to: string},
     *     lines: list<array{
     *         line: string,
     *         item_count: int|null,
     *         amount_cents: int,
     *         amount_ars: float,
     *         note: string
     *     }>
     * }
     */
    public function build(string $from, string $to): array
    {
        $fromAt = Carbon::parse($from)->startOfDay();
        $toAt = Carbon::parse($to)->endOfDay();

        $selladoUnitCents = (int) config('carpoolear.module_trip_creation_payment_amount_cents');
        $manualValidationCostCents = (int) config('carpoolear.manual_identity_validation_cost_cents');

        $sellado = $this->selladoTotals($fromAt, $toAt, $selladoUnitCents);
        $donationOnce = $this->donationOnceTotals($fromAt, $toAt);
        $club = $this->clubTotals($fromAt, $toAt);
        $manual = $this->manualValidationTotals($fromAt, $toAt, $manualValidationCostCents);

        $grossTotal = $sellado['amount_cents']
            + $donationOnce['amount_cents']
            + $club['amount_cents']
            + $manual['gross_amount_cents'];

        $carpoolearTotal = $this->projectShareCents($sellado['amount_cents'])
            + $this->projectShareCents($donationOnce['amount_cents'])
            + $this->projectShareCents($club['amount_cents'])
            + $manual['carpoolear_amount_cents'];

        $lines = [
            ...$this->grossAndProjectShareLines(
                'un_litro_sellado',
                'un_litro_sellado_carpoolear',
                $sellado['item_count'],
                $sellado['amount_cents']
            ),
            ...$this->grossAndProjectShareLines(
                'donation_once',
                'donation_once_carpoolear',
                $donationOnce['item_count'],
                $donationOnce['amount_cents']
            ),
            ...$this->grossAndProjectShareLines(
                'club_carpoolear',
                'club_carpoolear_neto',
                $club['item_count'],
                $club['amount_cents']
            ),
            $this->line('manual_identity_gross', $manual['item_count'], $manual['gross_amount_cents'], '100% cobrado'),
            $this->line(
                'manual_identity_carpoolear',
                $manual['item_count'],
                $manual['carpoolear_amount_cents'],
                '25% Carpoolear'
            ),
            $this->line('TOTAL_gross_collected', null, $grossTotal, 'Todas las líneas al 100% bruto'),
            $this->line(
                'TOTAL_carpoolear_earnings',
                null,
                $carpoolearTotal,
                'Sellado, donaciones y club al 90% + manual al 25%'
            ),
        ];

        return [
            'filters' => [
                'from' => $fromAt->toDateString(),
                'to' => Carbon::parse($to)->toDateString(),
            ],
            'lines' => $lines,
        ];
    }

    /**
     * @return array{item_count: int, amount_cents: int}
     */
    private function selladoTotals(Carbon $fromAt, Carbon $toAt, int $selladoUnitCents): array
    {
        $row = DB::selectOne(
            <<<'SQL'
            SELECT
                COUNT(DISTINCT trip_id) AS item_count,
                COALESCE(SUM(trip_amount_cents), 0) AS amount_cents
            FROM (
                SELECT
                    trip_id,
                    MAX(
                        CASE
                            WHEN amount_cents > 0 THEN amount_cents
                            WHEN JSON_EXTRACT(payment_data, '$.transaction_amount') IS NOT NULL
                                THEN ROUND(
                                    CAST(JSON_UNQUOTE(JSON_EXTRACT(payment_data, '$.transaction_amount')) AS DECIMAL(12,2)) * 100
                                )
                            ELSE ?
                        END
                    ) AS trip_amount_cents
                FROM payment_attempts
                WHERE payment_status = ?
                  AND trip_id IS NOT NULL
                  AND COALESCE(paid_at, created_at) BETWEEN ? AND ?
                GROUP BY trip_id
            ) t
            SQL,
            [
                $selladoUnitCents,
                PaymentAttempt::STATUS_COMPLETED,
                $fromAt->toDateTimeString(),
                $toAt->toDateTimeString(),
            ]
        );

        return [
            'item_count' => (int) ($row->item_count ?? 0),
            'amount_cents' => (int) ($row->amount_cents ?? 0),
        ];
    }

    /**
     * @return array{item_count: int, amount_cents: int}
     */
    private function donationOnceTotals(Carbon $fromAt, Carbon $toAt): array
    {
        $row = DB::table('donation_payments')
            ->where('status', 'approved')
            ->whereBetween('paid_at', [$fromAt, $toAt])
            ->selectRaw('COUNT(*) AS item_count, COALESCE(SUM(amount_cents), 0) AS amount_cents')
            ->first();

        return [
            'item_count' => (int) ($row->item_count ?? 0),
            'amount_cents' => (int) ($row->amount_cents ?? 0),
        ];
    }

    /**
     * @return array{item_count: int, amount_cents: int}
     */
    private function clubTotals(Carbon $fromAt, Carbon $toAt): array
    {
        $row = DB::table('donation_subscription_charges')
            ->where('status', 'approved')
            ->whereBetween('charged_at', [$fromAt, $toAt])
            ->selectRaw('COUNT(*) AS item_count, COALESCE(SUM(amount_cents), 0) AS amount_cents')
            ->first();

        return [
            'item_count' => (int) ($row->item_count ?? 0),
            'amount_cents' => (int) ($row->amount_cents ?? 0),
        ];
    }

    /**
     * @return array{item_count: int, gross_amount_cents: int, carpoolear_amount_cents: int}
     */
    private function manualValidationTotals(Carbon $fromAt, Carbon $toAt, int $manualValidationCostCents): array
    {
        $approvedStatuses = ManualIdentityValidation::approvedReviewStatusValues();
        $placeholders = implode(', ', array_fill(0, count($approvedStatuses), '?'));

        $row = DB::selectOne(
            <<<SQL
            SELECT
                COUNT(*) AS item_count,
                COUNT(*) * ? AS gross_amount_cents,
                ROUND(COUNT(*) * ? * ?) AS carpoolear_amount_cents
            FROM manual_identity_validations
            WHERE review_status IN ({$placeholders})
              AND reviewed_at BETWEEN ? AND ?
            SQL,
            array_merge(
                [
                    $manualValidationCostCents,
                    $manualValidationCostCents,
                    self::MANUAL_CARPOOLEAR_SHARE,
                ],
                $approvedStatuses,
                [$fromAt->toDateTimeString(), $toAt->toDateTimeString()]
            )
        );

        return [
            'item_count' => (int) ($row->item_count ?? 0),
            'gross_amount_cents' => (int) ($row->gross_amount_cents ?? 0),
            'carpoolear_amount_cents' => (int) ($row->carpoolear_amount_cents ?? 0),
        ];
    }

    private function projectShareCents(int $grossCents): int
    {
        return (int) round($grossCents * self::PROJECT_SHARE_AFTER_STS);
    }

    /**
     * @return list<array{line: string, item_count: int|null, amount_cents: int, amount_ars: float, note: string}>
     */
    private function grossAndProjectShareLines(
        string $grossLine,
        string $projectShareLine,
        int $itemCount,
        int $grossCents
    ): array {
        return [
            $this->line($grossLine, $itemCount, $grossCents, '100% cobrado'),
            $this->line(
                $projectShareLine,
                $itemCount,
                $this->projectShareCents($grossCents),
                '90% Carpoolear (10% STS)'
            ),
        ];
    }

    /**
     * @return array{
     *     line: string,
     *     item_count: int|null,
     *     amount_cents: int,
     *     amount_ars: float,
     *     note: string
     * }
     */
    private function line(string $line, ?int $itemCount, int $amountCents, string $note): array
    {
        return [
            'line' => $line,
            'item_count' => $itemCount,
            'amount_cents' => $amountCents,
            'amount_ars' => round($amountCents / 100, 2),
            'note' => $note,
        ];
    }
}
