<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            $table->unsignedTinyInteger('max_total_seats')->nullable()->after('total_seats');
        });

        DB::table('trips')->update([
            'max_total_seats' => DB::raw('total_seats'),
        ]);

        Schema::table('trips', function (Blueprint $table) {
            $table->unsignedTinyInteger('max_total_seats')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            $table->dropColumn('max_total_seats');
        });
    }
};
