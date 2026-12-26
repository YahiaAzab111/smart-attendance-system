<?php

namespace App\Support;

use Illuminate\Database\Connection;
use PDO;
use WeakMap;

class SqliteUdfRegistrar
{
    /**
     * Track PDO instances that have already received the UDF registrations
     * so repeated getPdo()/getReadPdo() calls are O(1) and old PDO instances
     * can be garbage-collected cleanly after reconnect/purge.
     *
     * @var WeakMap<object, true>|null
     */
    private static ?WeakMap $registeredPdos = null;

    /**
     * Register application SQLite UDFs on the given PDO instance once.
     */
    public static function register(mixed $pdo): bool
    {
        if (! is_object($pdo) || ! method_exists($pdo, 'sqliteCreateFunction')) {
            return false;
        }

        self::$registeredPdos ??= new WeakMap();

        if (isset(self::$registeredPdos[$pdo])) {
            return true;
        }

        $pdo->sqliteCreateFunction(
            'norm_ar_search',
            static fn (mixed $value): string => ArabicHelper::normalizeSearch((string) ($value ?? '')),
            1,
            PDO::SQLITE_DETERMINISTIC
        );

        $pdo->sqliteCreateFunction(
            'norm_univ_id',
            static fn (mixed $value): string => ArabicHelper::normalizeUniversityId((string) ($value ?? '')),
            1,
            PDO::SQLITE_DETERMINISTIC
        );

        self::$registeredPdos[$pdo] = true;

        return true;
    }

    /**
     * Check whether UDFs have already been registered for a given PDO instance.
     */
    public static function isRegistered(mixed $pdo): bool
    {
        if (! is_object($pdo) || self::$registeredPdos === null) {
            return false;
        }

        return isset(self::$registeredPdos[$pdo]);
    }

    /**
     * Determine whether the connection is a SQLite connection supporting UDFs.
     * Accessing getReadPdo() also guarantees centralized registration on SQLiteConnection.
     */
    public static function supports(Connection $connection): bool
    {
        if ($connection->getDriverName() !== 'sqlite') {
            return false;
        }

        return method_exists($connection->getReadPdo(), 'sqliteCreateFunction');
    }
}
