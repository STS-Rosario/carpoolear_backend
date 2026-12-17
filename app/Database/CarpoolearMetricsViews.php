<?php

namespace STS\Database;

use Illuminate\Support\Facades\DB;

/**
 * Tier B analytics schema: views in {@see METRICS_DATABASE} over the production app database.
 * No application code should read this schema at runtime.
 */
class CarpoolearMetricsViews
{
    public const METRICS_DATABASE = 'carpoolear_metrics';

    /**
     * Columns stripped from otherwise passthrough views (PII / secrets / free text).
     *
     * @return array<string, list<string>>
     */
    public static function excludedColumnsByTable(): array
    {
        return [
            'trips' => ['description', 'enc_path'],
            'payment_attempts' => ['payment_data'],
            'trip_passengers' => ['payment_info'],
            'campaign_donations' => ['name', 'comment'],
            'donation_payments' => ['external_reference'],
            'donation_subscriptions' => ['external_reference'],
        ];
    }

    /**
     * Base tables exposed as same-named views when present in the source database.
     *
     * @return list<string>
     */
    public static function viewTableNames(): array
    {
        return [
            'trips',
            'trip_searches',
            'trips_points',
            'trip_routes',
            'recurrent_trip_day',
            'rating',
            'user_visibility_trip',
            'trip_passengers',
            'payment_attempts',
            'donations',
            'donation_tiers',
            'donation_payments',
            'donation_subscriptions',
            'donation_subscription_charges',
            'donation_amount_adjustments',
            'active_users_per_month',
            'nodes_geo',
            'routes',
            'route_nodes',
            'campaigns',
            'campaign_milestones',
            'campaign_rewards',
            'campaign_donations',
            'badges',
            'user_badges',
            'car_brands',
            'car_models',
            'car_colors',
            'trip_contribution_overcharge_reports',
        ];
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $exclude
     * @return list<string>
     */
    public static function filterColumnNames(array $columns, array $exclude): array
    {
        if ($exclude === []) {
            return $columns;
        }

        $excludeSet = array_fill_keys($exclude, true);

        return array_values(array_filter(
            $columns,
            static fn (string $column): bool => ! isset($excludeSet[$column])
        ));
    }

    public static function apply(string $sourceDatabase): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $metricsDatabase = self::METRICS_DATABASE;
        $excludes = self::excludedColumnsByTable();

        DB::statement(
            'CREATE DATABASE IF NOT EXISTS `'.$metricsDatabase.'` '
            .'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );

        foreach (self::viewTableNames() as $table) {
            if (! self::sourceTableExists($sourceDatabase, $table)) {
                continue;
            }

            $columnList = self::buildSelectColumnList(
                $sourceDatabase,
                $table,
                $excludes[$table] ?? []
            );

            if ($columnList === '') {
                continue;
            }

            DB::statement(
                'CREATE OR REPLACE VIEW `'.$metricsDatabase.'`.`'.$table.'` AS '
                .'SELECT '.$columnList.' FROM `'.$sourceDatabase.'`.`'.$table.'`'
            );
        }
    }

    public static function revert(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $metricsDatabase = self::METRICS_DATABASE;

        $views = DB::table('information_schema.tables')
            ->where('TABLE_SCHEMA', $metricsDatabase)
            ->where('TABLE_TYPE', 'VIEW')
            ->orderBy('TABLE_NAME')
            ->pluck('TABLE_NAME');

        foreach ($views as $view) {
            DB::statement('DROP VIEW IF EXISTS `'.$metricsDatabase.'`.`'.$view.'`');
        }

        DB::statement('DROP DATABASE IF EXISTS `'.$metricsDatabase.'`');
    }

    /**
     * @param  list<string>  $exclude
     */
    private static function buildSelectColumnList(
        string $sourceDatabase,
        string $table,
        array $exclude
    ): string {
        $columns = DB::table('information_schema.columns')
            ->where('TABLE_SCHEMA', $sourceDatabase)
            ->where('TABLE_NAME', $table)
            ->orderBy('ORDINAL_POSITION')
            ->pluck('COLUMN_NAME')
            ->all();

        $columns = self::filterColumnNames($columns, $exclude);

        return implode(', ', array_map(
            static fn (string $column): string => '`'.$column.'`',
            $columns
        ));
    }

    private static function sourceTableExists(string $sourceDatabase, string $table): bool
    {
        return DB::table('information_schema.tables')
            ->where('TABLE_SCHEMA', $sourceDatabase)
            ->where('TABLE_NAME', $table)
            ->where('TABLE_TYPE', 'BASE TABLE')
            ->exists();
    }
}
