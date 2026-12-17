<?php

use Illuminate\Database\Migrations\Migration;
use STS\Database\CarpoolearMetricsViews;

return new class extends Migration
{
    public function up(): void
    {
        $sourceDatabase = (string) config('database.connections.mysql.database');

        CarpoolearMetricsViews::apply($sourceDatabase);
    }

    public function down(): void
    {
        CarpoolearMetricsViews::revert();
    }
};
