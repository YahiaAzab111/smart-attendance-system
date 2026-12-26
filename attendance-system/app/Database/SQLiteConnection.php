<?php

namespace App\Database;

use App\Support\SqliteUdfRegistrar;
use Illuminate\Database\SQLiteConnection as BaseSQLiteConnection;

class SQLiteConnection extends BaseSQLiteConnection
{
    /**
     * Ensure SQLite UDFs are registered whenever the write PDO is resolved.
     *
     * @return \PDO
     */
    public function getPdo()
    {
        $pdo = parent::getPdo();

        SqliteUdfRegistrar::register($pdo);

        return $pdo;
    }

    /**
     * Ensure SQLite UDFs are registered whenever the read PDO is resolved.
     *
     * @return \PDO
     */
    public function getReadPdo()
    {
        $pdo = parent::getReadPdo();

        SqliteUdfRegistrar::register($pdo);

        return $pdo;
    }
}
