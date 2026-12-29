<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Unit;

use App\Libraries\MultiDB;
use Tests\TestCase;

/**
 *
 *   App\Libraries\MultiDB
 *
 * On single database installs the default connection must never change: the db-ninja-0x connections
 * point to the same database, but a second connection cannot see uncommitted writes of the first one.
 */
class MultiDBSingleDatabaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('ninja.db.multi_db_enabled')) {
            $this->markTestSkipped('Single database installs only');
        }
    }

    public function testSetDbKeepsDefaultConnection(): void
    {
        $default = config('database.default');

        foreach (MultiDB::getDbs() as $db) {
            MultiDB::setDB($db);

            $this->assertSame($default, config('database.default'));
        }
    }
}
