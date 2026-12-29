<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class ParallelDatabase
{
    private const CONNECTIONS = ['mysql', 'db-ninja-01', 'db-ninja-02', 'db-ninja-03'];

    public static function configure(Application $app): void
    {
        if (empty($_SERVER['LARAVEL_PARALLEL_TESTING']) || !empty($_SERVER['LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES'])) {
            return;
        }

        // Workers and their PHP children need the right schema before providers boot.
        // The coordinator receives its tokens later, one per setUpProcess callback.
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $base = env('DB_DATABASE');
            if (!$app->environment('testing') || !$base || $base === ':memory:' ||
                !in_array(config('database.default'), self::CONNECTIONS, true)) {
                throw new RuntimeException('Parallel tests require APP_ENV=testing and a MySQL test database.');
            }

            $token = $_SERVER['TEST_TOKEN'] ?? null;
            self::useDatabase($token ? self::workerName($base, $token) : $base);
        });

        $app->booted(function (): void {
            if (ParallelTesting::token()) {
                // Prevent Laravel appending a second suffix for transactional tests.
                $options = clone ParallelTesting::getFacadeRoot();
                ParallelTesting::resolveOptionsUsing(
                    fn ($key) => $key === 'without_databases' ? true : $options->option($key)
                );

                return;
            }

            // Laravel still owns --recreate-databases and --drop-databases.
            ParallelTesting::setUpProcess(function ($token): void {
                $database = self::workerName(DB::getDatabaseName(), $token);
                if (!in_array($database, array_column(Schema::getSchemas(), 'name'), true)) {
                    Schema::createDatabase($database);
                }

                foreach (self::CONNECTIONS as $name) {
                    DB::purge($name);
                }
                self::useDatabase($database);

                // A test without DatabaseTransactions may be the first on this worker.
                foreach (['migrate', 'db:seed'] as $command) {
                    if (Artisan::call($command, ['--force' => true]) !== 0) {
                        throw new RuntimeException(Artisan::output());
                    }
                }
            });
        });
    }

    private static function workerName(string $base, int $token): string
    {
        return "{$base}_test_{$token}";
    }

    private static function useDatabase(string $database): void
    {
        // Numbered aliases may otherwise point at different servers or databases.
        $mysql = config('database.connections.mysql');
        $mysql['database'] = $database;

        foreach (self::CONNECTIONS as $name) {
            config(["database.connections.{$name}" => $mysql]);
        }
    }
}
