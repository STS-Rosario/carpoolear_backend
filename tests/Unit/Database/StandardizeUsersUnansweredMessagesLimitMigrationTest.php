<?php

namespace Tests\Unit\Database;

use Tests\TestCase;

class StandardizeUsersUnansweredMessagesLimitMigrationTest extends TestCase
{
    public function test_standardize_users_unanswered_messages_limit_migration_exists(): void
    {
        $path = database_path('migrations/2026_12_30_120000_standardize_users_unaswered_messages_limit.php');

        $this->assertFileExists($path);
    }
}
