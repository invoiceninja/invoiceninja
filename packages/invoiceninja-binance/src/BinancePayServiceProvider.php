<?php

namespace IpSistemas\BinancePay;

use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class BinancePayServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // Register package views in global view finder so Invoice Ninja's render() helper resolves them.
        View::addLocation(__DIR__ . '/../resources/views');
    }
}
