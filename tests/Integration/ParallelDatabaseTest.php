<?php

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Tests\TestCase;

// Deliberately omit DatabaseTransactions. Committing tests need isolation too.
class ParallelDatabaseTest extends TestCase
{
    public function testAllMysqlConnectionsUseTheWorkersSeededDatabase(): void
    {
        if (!ParallelTesting::token() || empty($_SERVER['LARAVEL_PARALLEL_TESTING']) ||
            !empty($_SERVER['LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES'])) {
            $this->markTestSkipped('Requires php artisan test --parallel with databases enabled.');
        }

        $expected = env('DB_DATABASE').'_test_'.ParallelTesting::token();
        foreach (['mysql', 'db-ninja-01', 'db-ninja-02', 'db-ninja-03'] as $connection) {
            $this->assertSame($expected, DB::connection($connection)->scalar('SELECT DATABASE()'), $connection);
        }

        $this->assertTrue(DB::table('countries')->exists());
    }
}
