<?php

namespace Tests\Unit\Database;

use STS\Database\CarpoolearMetricsViews;
use Tests\TestCase;

class CarpoolearMetricsViewsTest extends TestCase
{
    public function test_filter_column_names_removes_configured_excludes(): void
    {
        $columns = ['id', 'description', 'enc_path', 'trip_date'];

        $filtered = CarpoolearMetricsViews::filterColumnNames(
            $columns,
            CarpoolearMetricsViews::excludedColumnsByTable()['trips']
        );

        $this->assertSame(['id', 'trip_date'], $filtered);
    }

    public function test_view_table_names_include_payment_attempts_not_legacy_payments(): void
    {
        $tables = CarpoolearMetricsViews::viewTableNames();

        $this->assertContains('payment_attempts', $tables);
        $this->assertNotContains('payments', $tables);
    }

    public function test_excluded_columns_cover_sensitive_donation_and_campaign_fields(): void
    {
        $excludes = CarpoolearMetricsViews::excludedColumnsByTable();

        $this->assertSame(['name', 'comment'], $excludes['campaign_donations']);
        $this->assertSame(['external_reference'], $excludes['donation_payments']);
        $this->assertSame(['payment_data'], $excludes['payment_attempts']);
    }
}
