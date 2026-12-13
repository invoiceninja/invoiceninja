<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

trait CreatesApplication
{
    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        ParallelDatabase::configure($app);

        // define('STDIN', fopen("php://stdin", "r"));

        $app->make(Kernel::class)->bootstrap();

        Hash::setRounds(4);
        Storage::fake('backup');

        return $app;
    }
}
