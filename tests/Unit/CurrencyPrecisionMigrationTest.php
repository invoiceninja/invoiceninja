<?php

namespace Tests\Unit;

use App\Models\Currency;
use App\Providers\StaticServiceProvider;
use Database\Seeders\CurrenciesSeeder;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/** Exercises the migration and real seeder using only an in-memory database/cache. */
class CurrencyPrecisionMigrationTest extends TestCase
{
    private Container $previous_container;
    private mixed $previous_facade_application;
    private mixed $previous_resolver;
    private bool $previous_unguarded;
    private Manager $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous_container = Container::getInstance();
        $this->previous_facade_application = Facade::getFacadeApplication();
        $this->previous_resolver = Model::getConnectionResolver();
        $this->previous_unguarded = Model::isUnguarded();
        $container = new Container();
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        $container->instance('cache', new Repository(new ArrayStore()));
        $this->database = new Manager($container);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->database->bootEloquent();
        $container->instance('db', $this->database->getDatabaseManager());
        $this->database->getConnection()->getSchemaBuilder()->create('currencies', function (Blueprint $table) {
            $table->increments('id');
            foreach (['name', 'code', 'symbol', 'thousand_separator', 'decimal_separator'] as $column) {
                $table->string($column)->default('');
            }
            $table->integer('precision');
            $table->boolean('swap_currency_symbol')->default(false);
        });
        (new StaticServiceProvider($container))->register();
    }

    protected function tearDown(): void
    {
        $this->database->getConnection()->disconnect();
        if ($this->previous_resolver) {
            Model::setConnectionResolver($this->previous_resolver);
        } else {
            Model::unsetConnectionResolver();
        }
        Model::unguard($this->previous_unguarded);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previous_facade_application);
        Container::setInstance($this->previous_container);
        parent::tearDown();
    }

    public function testMigrationIsSafeBeforeCurrenciesAreSeeded(): void
    {
        $this->migratePrecisions();
        $this->migratePrecisions();

        $this->assertSame(0, Currency::count());
    }

    public function testSeederPopulatesCorrectPrecisionsAfterAnEmptyMigration(): void
    {
        $this->assertTrue(app('currencies')->isEmpty());
        $this->migratePrecisions();
        // A process may resolve and cache the empty list between migration and seeding.
        $this->assertTrue(app('currencies')->isEmpty());
        (new CurrenciesSeeder())->run();

        foreach (['HUF' => 2, 'PKR' => 2, 'UGX' => 0, 'ISK' => 0] as $code => $precision) {
            $this->assertSame($precision, Currency::where('code', $code)->firstOrFail()->precision);
            $this->assertSame($precision, app('currencies')->firstWhere('code', $code)->precision);
        }
        $this->assertSame(Currency::count(), app('currencies')->count());
    }

    public function testMigrationUpdatesOnlyExistingRowsAndRefreshesCachedPrecisions(): void
    {
        $this->database->getConnection()->table('currencies')->insert([
            ['id' => 200, 'code' => 'HUF', 'precision' => 0, 'symbol' => 'Ft'],
            ['id' => 201, 'code' => 'PKR', 'precision' => 0, 'symbol' => 'Rs'],
            ['id' => 202, 'code' => 'UGX', 'precision' => 2, 'symbol' => 'USh'],
            ['id' => 203, 'code' => 'ISK', 'precision' => 0, 'symbol' => 'kr'],
            ['id' => 204, 'code' => 'USD', 'precision' => 2, 'symbol' => '$'],
        ]);
        $before = $this->database->getConnection()->table('currencies')->orderBy('id')->get()->toArray();
        $this->assertSame(0, app('currencies')->firstWhere('code', 'HUF')->precision);
        $this->assertTrue(Cache::has('currencies'));

        $this->migratePrecisions();
        $this->assertFalse(Cache::has('currencies'));
        $this->assertSame(2, app('currencies')->firstWhere('code', 'HUF')->precision);
        $this->assertSame(2, app('currencies')->firstWhere('code', 'PKR')->precision);
        $this->assertSame(0, app('currencies')->firstWhere('code', 'UGX')->precision);
        foreach ($before as $row) {
            $row->precision = ['HUF' => 2, 'PKR' => 2, 'UGX' => 0][$row->code] ?? $row->precision;
        }
        $this->assertEquals($before, $this->database->getConnection()->table('currencies')->orderBy('id')->get()->toArray());

        $this->migratePrecisions();
        $this->assertEquals($before, $this->database->getConnection()->table('currencies')->orderBy('id')->get()->toArray());
    }

    public function testPartiallySeededTableDoesNotCreateMissingCurrencies(): void
    {
        $this->database->getConnection()->table('currencies')->insert(['id' => 999, 'code' => 'PKR', 'precision' => 0]);
        $this->migratePrecisions();

        $this->assertSame(1, Currency::count());
        $this->assertSame(2, Currency::findOrFail(999)->precision);
    }

    private function migratePrecisions(): void
    {
        $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_11_29_003725_pkr_migration_for_currency_precision.php';
        $migration->up();
    }
}
