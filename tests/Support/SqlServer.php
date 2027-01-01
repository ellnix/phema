<?php

declare(strict_types=1);

namespace Phema\Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * What SQL Server tests need beyond a fresh database: another collation, and
 * users that are not "sa".
 */
final class SqlServer
{
    private const string PASSWORD = 'Phema-password-2';

    public static function master(): Connection
    {
        config(['database.connections.phema_master' => Engines::connectionConfig('sqlsrv', 'master')]);

        return DB::connection('phema_master');
    }

    /**
     * A fresh database whose names follow this collation.
     */
    public static function collated(string $collation, string $which = 'a'): TestDatabase
    {
        $database = TestDatabase::fresh('sqlsrv', $which);
        self::run(self::master(), "alter database [{$database->name}] collate {$collation}");

        return $database;
    }

    /**
     * Runs the test with a login of this worktree, which has no rights but
     * those the test gives it, and drops it afterwards.
     *
     * @param  Closure(string, array<string, string>): void  $test  Gets its name and the connection settings of it.
     */
    public static function withLogin(Closure $test): void
    {
        $login = Engines::databaseName('a').'_login';
        self::dropLogin($login);
        self::run(self::master(), "create login [{$login}] with password = '".self::PASSWORD."'");

        try {
            $test($login, ['username' => $login, 'password' => self::PASSWORD]);
        } finally {
            self::dropLogin($login);
        }
    }

    /**
     * Sends a statement with names in it, which cannot be parameters.
     */
    public static function run(Connection $connection, string $sql): void
    {
        /** @var literal-string $sql */
        $connection->unprepared($sql);
    }

    private static function dropLogin(string $login): void
    {
        $master = self::master();

        // A login that is logged in cannot be dropped.
        foreach ($master->select('select session_id from sys.dm_exec_sessions where login_name = ?', [$login]) as $session) {
            $id = ((array) $session)['session_id'];
            assert(is_numeric($id));
            try {
                self::run($master, 'kill '.(int) $id);
            } catch (QueryException) {
                // It ended by itself. A session that stays makes the drop fail.
            }
        }

        self::run($master, "if suser_id(N'{$login}') is not null drop login [{$login}]");
    }
}
