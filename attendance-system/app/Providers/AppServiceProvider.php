<?php

namespace App\Providers;

use App\Database\SQLiteConnection;
use App\Services\BackupService;
use Illuminate\Database\Connection;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Connection::resolverFor('sqlite', static function ($connection, $database, $prefix, $config) {
            return new SQLiteConnection($connection, $database, $prefix, $config);
        });

        $this->app->singleton(BackupService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // SQLite PRAGMAs (foreign_keys, busy_timeout, journal_mode) are applied lazily
        // by SQLiteConnector via config/database.php on each new PDO connection, and UDFs
        // are attached lazily in App\Database\SQLiteConnection without boot-time DB locks.
    }
}
