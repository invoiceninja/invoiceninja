<?php

namespace Tests;

define('LARAVEL_START', microtime(true));

use Illuminate\Database\Eloquent\Model;
use App\Utils\Traits\AppSetup;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;
    use AppSetup;

    protected function setUp(): void
    {
        // Eloquent shares the mass assignment guard across tests in a worker.
        Model::reguard();
        parent::setUp();
    }

}
