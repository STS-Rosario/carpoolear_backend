<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $default = (int) config('carpoolear.default_unaswered_messages_limit', 8);

        DB::table('users')->update(['unaswered_messages_limit' => $default]);

        Schema::table('users', function (Blueprint $table) use ($default) {
            $table->integer('unaswered_messages_limit')->default($default)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->integer('unaswered_messages_limit')->nullable()->default(null)->change();
        });
    }
};
