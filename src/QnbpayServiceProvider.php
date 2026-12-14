<?php

namespace CashierQnbpay;

use CashierCore\Cashier;
use Illuminate\Support\ServiceProvider;

class QnbpayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cashier-qnbpay.php', 'cashier-qnbpay');

        // The default connection; others resolve through Cashier::gateway('qnbpay:name') / Qnbpay::gateway('name').
        $this->app->bind(QnbpayGateway::class, fn ($app) => QnbpayGateway::make(QnbpayConfig::fromConfig($app['config']['cashier-qnbpay'])));
    }

    public function boot(): void
    {
        Cashier::extend('qnbpay', fn ($app, ?string $connection = null) => $connection === null
            ? $app->make(QnbpayGateway::class)
            : QnbpayGateway::make(QnbpayConfig::fromConfig($app['config']['cashier-qnbpay'], $connection)));

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cashier-qnbpay.php' => $this->app->configPath('cashier-qnbpay.php'),
            ], 'cashier-qnbpay-config');
        }
    }
}
