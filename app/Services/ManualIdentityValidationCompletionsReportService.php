<?php

namespace STS\Services;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use STS\Models\ManualIdentityValidation;

class ManualIdentityValidationCompletionsReportService
{
    /**
     * @return array{filters: array{from: string, to: string}, rows: list<array{admin_id: int|null, admin_name: string, verifications_completed: int}>}
     */
    public function build(string $from, string $to): array
    {
        $fromDate = Carbon::parse($from)->startOfDay();
        $toDate = Carbon::parse($to)->endOfDay();

        $perAdmin = DB::table('manual_identity_validations as miv')
            ->join('users as admin', 'admin.id', '=', 'miv.reviewed_by')
            ->whereIn('miv.review_status', ManualIdentityValidation::approvedReviewStatusValues())
            ->whereNotNull('miv.reviewed_by')
            ->where('miv.reviewed_at', '>=', $fromDate)
            ->where('miv.reviewed_at', '<=', $toDate)
            ->groupBy('miv.reviewed_by', 'admin.name')
            ->select([
                'miv.reviewed_by as admin_id',
                'admin.name as admin_name',
                DB::raw('COUNT(*) as verifications_completed'),
            ])
            ->orderByDesc('verifications_completed')
            ->orderBy('admin.name')
            ->get();

        $total = $this->completedInRange($fromDate, $toDate)->count();

        $rows = $perAdmin->map(static function ($row) {
            return [
                'admin_id' => (int) $row->admin_id,
                'admin_name' => $row->admin_name,
                'verifications_completed' => (int) $row->verifications_completed,
            ];
        })->all();

        $rows[] = [
            'admin_id' => null,
            'admin_name' => 'TOTAL',
            'verifications_completed' => $total,
        ];

        return [
            'filters' => [
                'from' => $fromDate->toDateString(),
                'to' => Carbon::parse($to)->toDateString(),
            ],
            'rows' => $rows,
        ];
    }

    private function completedInRange(Carbon $fromDate, Carbon $toDate): Builder
    {
        return DB::table('manual_identity_validations')
            ->whereIn('review_status', ManualIdentityValidation::approvedReviewStatusValues())
            ->whereNotNull('reviewed_by')
            ->where('reviewed_at', '>=', $fromDate)
            ->where('reviewed_at', '<=', $toDate);
    }
}
