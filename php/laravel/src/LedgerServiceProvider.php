<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Laravel;

use Illuminate\Support\ServiceProvider;
use OpenAccountingBlock\Ledger;

/**
 * Wires the ledger into a Laravel application: reads config/ledger.php, binds one Ledger as a singleton, and listens
 * to the event classes named in the config. Needs illuminate/support, which the host application already has.
 */
final class LedgerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/ledger.php', 'ledger');
        $this->app->singleton(Ledger::class, function ($app) {
            $c = $app['config']->get('ledger');
            return new Ledger((string) $c['dsn']);
        });
        $this->app->singleton(DocumentListener::class, function ($app) {
            return new DocumentListener($app->make(Ledger::class), $app['config']->get('ledger.company'));
        });
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../config/ledger.php' => $this->app->configPath('ledger.php')], 'ledger-config');
        foreach ((array) $this->app['config']->get('ledger.events', []) as $event) {
            $this->app['events']->listen($event, [DocumentListener::class, 'handle']);
        }
    }
}
