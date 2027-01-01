<?php

declare(strict_types=1);

namespace Phema\Load;

use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Database\Schema\ForeignKeyDefinition;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Fluent;
use LogicException;
use PDO;
use Phema\PdoParser;
use Phema\SqlText;
use RuntimeException;
use Stringable;
use Throwable;
use UnitEnum;

use function Illuminate\Support\enum_value;

/**
 * Adapts a dumped schema to what each engine can execute safely.
 */
final class LoadBlueprint extends Blueprint
{
    /** The commands whose clause a MySQL or MariaDB create statement can carry. */
    private const array INDEX_COMMANDS = ['unique', 'index', 'fulltext', 'spatialindex', 'vectorindex'];

    private static ?PendingKeys $pending = null;

    /** @var list<ForeignKeyDefinition> */
    private array $foreignKeys = [];

    /**
     * Foreign keys wait until every table exists, except where SQLite requires
     * them in the CREATE TABLE statement itself. MySQL and MariaDB may get them
     * back into theirs, see build().
     *
     * @param  string|list<string>  $columns
     */
    public function foreign($columns, $name = null): ForeignKeyDefinition
    {
        $foreign = parent::foreign($columns, $name);

        if ($this->connection->getDriverName() === 'sqlite') {
            return $foreign;
        }

        array_pop($this->commands);
        $this->foreignKeys[] = $foreign;

        return $foreign;
    }

    public function build(): void
    {
        try {
            $this->writeAsStrings();
            $this->escapeMySqlStrings();
            $this->writeSqlServerStrings();
            $this->replaceRestrict();
            $this->encloseDefaults();

            $statements = $this->toSql();
            $keyed = null;

            $creates = $this->creating() && in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true);

            if ($creates && ! $this->needsItsOwnStatements()) {
                [$statements, $keyed] = $this->inOneStatement($statements);
            }

            $inline = $this->send($statements, $keyed, $creates);

            if ($creates) {
                $this->rememberHashIndexes();
            }

            foreach ($this->foreignKeys as $foreign) {
                self::pending()->keys[] = new PendingKey($this->connection, $this->getTable(), $foreign, $inline);
            }
        } catch (Throwable $exception) {
            throw LoadFailed::forTable($this->table, $this->connection->getDriverName(), $exception);
        }
    }

    /**
     * Where one statement would not end as several do, a table is built as
     * before. An index that stays "using hash" serves no foreign key, so keys
     * have to be made while it does not, see restoreHashIndexes(). A key that
     * an earlier table has waiting is one the server judges as the indexes
     * arrive, with rules that are its own.
     */
    private function needsItsOwnStatements(): bool
    {
        // Asked for every table, so that the first answer comes before any is created.
        // A dry run does not ask: it gets no answers, and needs one to lower a name such as "Défauts".
        $awaited = ! self::pending()->dryRun && self::pending()->awaits($this->connection, $this->getTable());

        foreach ($this->commands as $command) {
            if (in_array($command->get('name'), ['primary', 'unique', 'index'], true)
                && strcasecmp($this->asString($command->get('algorithm')), 'hash') === 0) {
                return true;
            }
        }

        // A table named with its database is not one that can be looked up here.
        return $awaited || str_contains($this->getTable(), '.');
    }

    private function rememberHashIndexes(): void
    {
        if (! $this->connection instanceof MySqlConnection || ! $this->connection->isMaria()) {
            return;
        }

        $hashes = array_values(array_filter($this->commands, fn (Fluent $command): bool => $command->get('name') === 'unique'
            && strcasecmp($this->asString($command->get('algorithm')), 'hash') === 0));

        if ($hashes !== []) {
            $restore = new self($this->connection, $this->getTable());
            $restore->commands = $hashes;
            self::pending()->hashes[] = $restore;
        }
    }

    /**
     * MariaDB drops "using hash" from a unique index at every later ALTER TABLE:
     * for the next index, a comment or a foreign key. So the hash indexes of a
     * table are made once more, all in one statement, after everything else.
     *
     * With foreign_key_checks on, the server refuses where a key needs one of
     * them. With the checks off it would drop that key without a word.
     *
     * @throws LoadFailed
     */
    private function restoreHashIndexes(): void
    {
        $add = "alter table {$this->grammar->wrapTable($this)} ";
        $drops = [];
        $adds = [];
        $names = [];

        try {
            foreach ($this->commands as $command) {
                $name = $this->asString($command->get('index'));
                $drop = $this->grammar instanceof MySqlGrammar ? $this->asString($this->grammar->compileDropUnique($this, new Fluent(['index' => $name]))) : '';
                $sql = $this->grammar instanceof MySqlGrammar ? $this->asString($this->grammar->compileUnique($this, $command)) : '';

                if (! str_starts_with($drop, $add) || ! str_starts_with($sql, $add)) {
                    throw new LogicException('Phema does not know how this Laravel version writes an index.');
                }

                $names[] = $name;
                $drops[] = substr($drop, strlen($add));
                $adds[] = substr($sql, strlen($add));
            }

            $statement = $add.implode(', ', [...$drops, ...$adds]);
            $this->refuseWhatLeavesItsPlace();

            if (PdoParser::misreads($this->connection, $statement) || $this->emulatesPrepares()) {
                $this->refuseWhatEndsAStatement();
            }

            $this->withChecksOn(fn () => $this->execute($statement));
        } catch (Throwable $exception) {
            throw LoadFailed::forHashIndexes($this->getTable(), $names, $exception);
        }
    }

    /**
     * @param  Closure(): void  $work
     */
    private function withChecksOn(Closure $work): void
    {
        if (! in_array($this->connection->scalar('select @@session.foreign_key_checks', [], false), [0, '0'], true)) {
            $work();

            return;
        }

        $this->connection->statement('set session foreign_key_checks = 1');

        try {
            $work();
        } finally {
            $this->connection->statement('set session foreign_key_checks = 0');
        }
    }

    /**
     * MySQL and MariaDB rebuild a table's definition for every ALTER TABLE, so
     * the indexes go into the create statement. So do the foreign keys where
     * each has an index to use: otherwise the server makes one, and names and
     * picks it by what is there at that moment.
     *
     * @param  array<mixed>  $statements  Laravel's, the create statement first.
     * @return array{array<mixed>, ?string} The statements with the indexes folded in, and a create statement that also has the keys.
     */
    private function inOneStatement(array $statements): array
    {
        /** @var list<string> $statements */
        $separate = $statements;
        $add = "alter table {$this->grammar->wrapTable($this)} add ";
        $clauses = [];
        $covering = $this->primaryColumns();

        foreach ($this->commands as $command) {
            $kind = strtolower($this->asString($command->get('name')));

            // Those with an algorithm or a lock of their own stay the statements they are.
            if (! in_array($kind, self::INDEX_COMMANDS, true) || $command->get('inplace') || $command->get('lock')) {
                continue;
            }

            $method = 'compile'.ucfirst($kind);

            if (! method_exists($this->grammar, $method)) {
                continue;
            }

            $sql = $this->grammar->{$method}($this, $command);
            $position = array_search($sql, $statements, true);

            if (! is_string($sql) || $position === false || ! str_starts_with($sql, $add)) {
                throw new LogicException('Phema does not know how this Laravel version writes an index.');
            }

            array_splice($statements, $position, 1);
            $clauses[] = substr($sql, strlen($add));

            if ($kind === 'unique' || $kind === 'index') {
                $covering[] = $this->plainColumns($command->get('columns'));
            }
        }

        $statements[0] = $this->withClauses($statements[0], $clauses);

        // Sent unprepared, a whole statement has to meet the rules for a ";",
        // which the parts it is made of need not.
        if (PdoParser::misreads($this->connection, $statements[0])) {
            return [$separate, null];
        }

        $keys = [];

        foreach ($this->foreignKeys as $foreign) {
            if (! $this->covers($covering, $this->plainColumns($foreign->get('columns')))
                || ! $this->checkable($foreign)) {
                return [$statements, null];
            }

            $sql = $this->grammar->compileForeign($this, $foreign);

            if (! str_starts_with($sql, $add)) {
                throw new LogicException('Phema does not know how this Laravel version writes a foreign key.');
            }

            $keys[] = substr($sql, strlen($add));
        }

        $keyed = $keys === [] ? null : $this->withClauses($statements[0], $keys);

        return [$statements, $keyed === null || PdoParser::misreads($this->connection, $keyed) ? null : $keyed];
    }

    /**
     * @param  list<list<string>>  $indexes  The columns of each.
     * @param  list<string>  $columns
     */
    private function covers(array $indexes, array $columns): bool
    {
        foreach ($indexes as $index) {
            if (array_slice($index, 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the check after the load can see the key's target: it looks at
     * the tables of the current database.
     */
    private function checkable(ForeignKeyDefinition $foreign): bool
    {
        return ! str_contains($this->asString($foreign->get('on')), '.');
    }

    /**
     * @param  list<string>  $clauses
     */
    private function withClauses(string $create, array $clauses): string
    {
        if ($clauses === []) {
            return $create;
        }

        // What Laravel writes after the closing parenthesis, taken from a table without columns.
        $empty = new Blueprint($this->connection, $this->getTable());
        [$empty->temporary, $empty->charset, $empty->collation, $empty->engine] = [$this->temporary, $this->charset, $this->collation, $this->engine];
        $head = ($this->temporary ? 'create temporary' : 'create')." table {$this->grammar->wrapTable($this)} (";
        $bare = $this->grammar instanceof MySqlGrammar ? $this->grammar->compileCreate($empty, new Fluent(['name' => 'create'])) : '';
        $tail = str_starts_with($bare, "{$head})") ? substr($bare, strlen($head)) : null;

        if ($tail === null || ! str_starts_with($create, $head) || ! str_ends_with($create, $tail)) {
            throw new LogicException('Phema does not know how this Laravel version creates a table.');
        }

        return substr($create, 0, -strlen($tail)).', '.implode(', ', $clauses).$tail;
    }

    /**
     * @return list<list<string>> The primary key's columns, or nothing.
     */
    private function primaryColumns(): array
    {
        foreach ($this->commands as $command) {
            if ($command->get('name') === 'primary') {
                return [$this->plainColumns($command->get('columns'))];
            }
        }

        // Without a command, Laravel makes an auto increment column the primary key.
        foreach ($this->getAddedColumns() as $column) {
            if ($column->get('autoIncrement')) {
                return [$this->plainColumns($column->get('name'))];
            }
        }

        return [];
    }

    /**
     * Column names, which MySQL and MariaDB compare without case. An expression
     * ends the list: it is no column a foreign key could use.
     *
     * @return list<string>
     */
    private function plainColumns(mixed $columns): array
    {
        $names = [];

        foreach (is_array($columns) ? $columns : [$columns] as $column) {
            if (! is_string($column)) {
                break;
            }

            $names[] = mb_strtolower($column);
        }

        return $names;
    }

    private function asString(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * Prepared, as Laravel sends them, except where PDO would rewrite one:
     * that one goes unprepared, which also runs whatever follows a ";".
     * Emulated prepares do the same. The grammar quotes strings and names, but
     * copies expressions, so there those must not be able to end a statement.
     *
     * @param  array<mixed>  $statements  Compiled by Laravel's grammar.
     * @param  ?string  $keyed  The first of them with the table's foreign keys in it.
     * @param  bool  $creates  Whether the first of them creates a MySQL or MariaDB table.
     * @return bool Whether that one made the table.
     */
    private function send(array $statements, ?string $keyed, bool $creates): bool
    {
        /** @var list<string> $statements */
        $unprepared = array_map(fn (string $sql): bool => PdoParser::misreads($this->connection, $sql), $statements);

        $this->refuseGeneratedColumns();
        $this->refuseUnquotedEnumNames();
        $this->refuseBackslashesInJsonPaths();
        $this->refuseWhatLeavesItsPlace();

        // SQL Server needs no ";" between statements, so only an expression's place protects.
        if ($this->connection->getDriverName() !== 'sqlsrv' && (in_array(true, $unprepared, true) || $this->emulatesPrepares())) {
            $this->refuseWhatEndsAStatement();
        }

        if (self::pending()->dryRun) {
            return false;
        }

        $this->ensureExtensionsExist();

        $inline = $keyed !== null && $this->createUnchecked($keyed);

        foreach ($statements as $number => $statement) {
            if ($number > 0 || ! $creates) {
                $this->execute($statement);
            } elseif (! $inline) {
                $this->createTable($statement);
            }
        }

        return $inline;
    }

    /**
     * A key an earlier create statement made can be wrong in a way the server
     * only says when it gets to the table the key names. Such keys are taken
     * out again, to be added at the end, where the server says it of them.
     */
    private function createTable(string $sql): void
    {
        try {
            $this->execute($sql);
        } catch (QueryException $exception) {
            $fold = self::pending()->names($this->connection)->fold(...);
            $waiting = array_filter(self::pending()->keys, fn (PendingKey $key): bool => $key->inline
                && $key->connection->getName() === $this->connection->getName()
                && $fold($key->target()) === $fold($this->getTable()));

            if ($waiting === []) {
                throw $exception;
            }

            foreach ($waiting as $key) {
                // An engine without foreign keys kept none to drop.
                if (MySqlKeyCheck::keeps($key)) {
                    self::dropForeignKey($key);
                }

                $key->inline = false;
            }

            $this->execute($sql);
        }
    }

    private function execute(string $sql): void
    {
        /** @var literal-string $sql */
        PdoParser::misreads($this->connection, $sql)
            ? $this->connection->unprepared($sql)
            : $this->connection->statement($sql);
    }

    /**
     * With foreign_key_checks on, a key could only name a table that exists
     * already. A statement the server refuses even so leaves nothing behind, and
     * its keys are then added afterwards, where the server says what is wrong
     * with them. A caller who has the checks off gets no keys in creates, and
     * so none of the refusals that come with verifying them.
     */
    private function createUnchecked(string $sql): bool
    {
        if (in_array($this->connection->scalar('select @@session.foreign_key_checks', [], false), [0, '0'], true)) {
            return false;
        }

        $this->connection->statement('set session foreign_key_checks = 0');

        try {
            $this->execute($sql);

            return true;
        } catch (QueryException) {
            return false;
        } finally {
            $this->connection->statement('set session foreign_key_checks = 1');
        }
    }

    /**
     * Whether PDO puts the values in itself and sends the text as one query,
     * which also runs whatever follows a ";". SQLite's driver has no such mode.
     */
    private function emulatesPrepares(): bool
    {
        return $this->connection->getDriverName() !== 'sqlite'
            && (bool) $this->connection->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES);
    }

    private function refuseWhatEndsAStatement(): void
    {
        $remedy = PHP_VERSION_ID < 80400
            ? 'It can be loaded on PHP 8.4 or later without emulated prepares.'
            : 'It can be loaded without emulated prepares.';

        foreach ($this->copied() as [$where, $sql, $kind]) {
            // An enum's values are known to stay between their quotes, where a ";" is only text.
            if ($kind !== 'value' && str_contains($sql, ';')) {
                throw new RuntimeException("{$where} has a \";\", which could run as a statement of its own. {$remedy}");
            }
        }
    }

    /**
     * The grammar writes a default bare, where "lower('x') check (1 = 0)" would
     * constrain the column. In parentheses it can only be a value. One that
     * does not stay in its place is left as it is, to be refused.
     */
    private function encloseDefaults(): void
    {
        $driver = $this->connection->getDriverName();

        foreach ($this->getColumns() as $column) {
            $default = $column->get('default');

            if (! $default instanceof Expression) {
                continue;
            }

            $sql = (string) $default->getValue($this->grammar);

            // SQL Server stores every default in parentheses, so there all of them can have theirs.
            if (SqlText::refusal($sql, $driver) === null && ($driver === 'sqlsrv' || ! SqlText::isBareDefault($sql, $driver))) {
                $column->set('default', $this->enclosed($sql));
            }
        }
    }

    /**
     * Laravel puts any object into the SQL as the string it turns into, and an
     * enum as its value. Made that here, they are checked and escaped as one.
     */
    private function writeAsStrings(): void
    {
        $text = fn (mixed $value): mixed => $value instanceof Stringable && ! $value instanceof Expression ? (string) $value : $value;

        foreach ([...$this->getColumns(), ...$this->getCommands(), ...$this->foreignKeys] as $definition) {
            foreach ($definition->getAttributes() as $key => $given) {
                $value = $key === 'default' && $given instanceof UnitEnum ? enum_value($given) : $given;
                $value = is_array($value) ? array_map($text, $value) : $text($value);

                if ($value !== $given) {
                    $definition->set((string) $key, $value);
                }
            }
        }
    }

    /**
     * Laravel quotes a default without N, and it would pass through the code
     * page of the database. As an expression it is also held to what SQL
     * Server would lose from a string.
     */
    private function writeSqlServerStrings(): void
    {
        if ($this->connection->getDriverName() !== 'sqlsrv') {
            return;
        }

        foreach ($this->getColumns() as $column) {
            $default = $column->get('default');

            if (is_string($default) && preg_match('/[^\x00-\x7F]|\\\\[\r\n]/', $default) === 1) {
                $column->set('default', $this->enclosed("N'".str_replace("'", "''", $default)."'"));
            }
        }
    }

    /**
     * SQL Server has no "restrict". Its "no action" is checked when the
     * statement ends, which for a row means the same.
     */
    private function replaceRestrict(): void
    {
        if ($this->connection->getDriverName() !== 'sqlsrv') {
            return;
        }

        foreach ($this->commands as $command) {
            foreach (['onDelete', 'onUpdate'] as $action) {
                if ($command->get('name') === 'foreign' && strcasecmp($this->asString($command->get($action)), 'restrict') === 0) {
                    $command->set($action, 'no action');
                }
            }
        }
    }

    /**
     * Laravel's grammar for SQL Server ignores storedAs() and virtualAs() and
     * would create an ordinary column, which stays empty.
     */
    private function refuseGeneratedColumns(): void
    {
        if ($this->connection->getDriverName() !== 'sqlsrv') {
            return;
        }

        foreach ($this->getColumns() as $column) {
            if (array_filter(['storedAs', 'virtualAs', 'storedAsJson', 'virtualAsJson'], fn (string $key): bool => $column->get($key) !== null) !== []) {
                throw new RuntimeException("Laravel cannot write the generated column [{$this->asString($column->get('name'))}] on SQL Server.");
            }
        }
    }

    private function enclosed(string $sql): Expression
    {
        return new class("({$sql})") implements Expression
        {
            public function __construct(private readonly string $sql) {}

            public function getValue(Grammar $grammar): string
            {
                return $this->sql;
            }
        };
    }

    /**
     * Expressions, and whatever else the grammar writes as it is, must stay in
     * the place they are written to: the target may read them differently from
     * the database they come from. This needs no ";" to matter, since a string
     * that ends early lets the rest close the column list and comment out what
     * follows.
     */
    private function refuseWhatLeavesItsPlace(): void
    {
        $driver = $this->connection->getDriverName();

        foreach ($this->copied() as [$where, $sql, $kind]) {
            $reason = match ($kind) {
                'expression' => SqlText::refusal($sql, $driver),
                'name' => SqlText::isName($sql) ? null : 'is not a plain name',
                'number' => is_numeric($sql) ? null : 'is not a number',
                // Laravel's own for a vector index, or a plain name.
                'operator' => SqlText::isName($sql) || preg_match('/^M=\d+ DISTANCE=(?:cosine|euclidean)$/D', $sql) === 1
                    ? null : 'is not an operator class',
                'update' => preg_match('/^current_timestamp(?:\(\d*\))?$/iD', $sql) === 1 ? null : 'is not CURRENT_TIMESTAMP',
                'value' => SqlText::quotes($sql, $driver) ? null : 'does not stay between the quotes Laravel puts around it',
                'action' => in_array(strtolower($sql), ['cascade', 'restrict', 'set null', 'set default', 'no action'], true) ? null : 'is not a foreign key action',
            };

            if ($reason !== null) {
                throw new RuntimeException("{$where} {$reason}, so this database could read it differently from the one it was dumped from.");
            }
        }
    }

    /**
     * Laravel writes an enum column's name into its check between double
     * quotes as it is. SQLite would even run the part before a ";" and drop
     * the rest of the table without a word.
     */
    private function refuseUnquotedEnumNames(): void
    {
        $driver = $this->connection->getDriverName();

        foreach ($this->getColumns() as $column) {
            $name = $column->get('name');

            if ($column->get('type') === 'enum' && is_string($name) && str_contains($name, '"') && in_array($driver, ['pgsql', 'sqlite', 'sqlsrv'], true)) {
                throw new RuntimeException("Laravel cannot write the enum column [{$name}], whose name has a double quote.");
            }
        }
    }

    /**
     * Laravel puts the path of storedAsJson() and virtualAsJson() between
     * quotes, where MySQL and MariaDB take a backslash for an escape, and the
     * column would silently read another key.
     */
    private function refuseBackslashesInJsonPaths(): void
    {
        if (! in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach ($this->getColumns() as $column) {
            foreach (['storedAsJson', 'virtualAsJson'] as $key) {
                $path = $this->asString($column->get($key));

                // Without "->" Laravel writes it as the SQL it is.
                if (str_contains($path, '->') && str_contains($path, '\\')) {
                    throw new RuntimeException("[{$this->asString($column->get('name'))}] ({$key}) has a backslash in a JSON path, which Laravel does not escape.");
                }
            }
        }
    }

    /**
     * What the grammar writes into the SQL as it is: expressions, the names and
     * numbers it does not quote and the values of an enum. Foreign keys that
     * wait for the other tables are included.
     *
     * @return list<array{string, string, 'expression'|'name'|'number'|'operator'|'update'|'value'|'action'}> What it is, the text and how it is written.
     */
    private function copied(): array
    {
        $copied = [];

        foreach (['engine' => $this->engine, 'charset' => $this->charset, 'collation' => $this->collation] as $option => $value) {
            if ($value !== null) {
                $copied[] = ["The table's {$option}", $value, 'name'];
            }
        }

        foreach ([...$this->getColumns(), ...$this->getCommands(), ...$this->foreignKeys] as $definition) {
            $name = $definition->get('name');
            $name = $name !== null && is_string($name) ? $name : (is_string($index = $definition->get('index')) ? $index : '');
            $type = $definition->get('type');

            foreach ($definition->getAttributes() as $key => $value) {
                $key = (string) $key;

                foreach (is_array($value) ? $value : [$value] as $part) {
                    $expression = $part instanceof Expression;

                    if ($expression) {
                        $part = $part->getValue($this->grammar);
                    }

                    if (! is_string($part) && ! $expression) {
                        continue;
                    }

                    $kind = match (true) {
                        // A foreign key's is an action, a column's the time of the change.
                        $key === 'onUpdate' => $definition instanceof ForeignKeyDefinition ? 'action' : 'update',
                        $key === 'onDelete' => 'action',
                        // What PostgreSQL converts the values of a changed column with.
                        $key === 'using' => 'expression',
                        in_array($key, ['storedAs', 'virtualAs', 'storedAsJson', 'virtualAsJson', 'generatedAs', 'definition', 'expression'], true) => 'expression',
                        in_array($key, ['collation', 'charset', 'algorithm', 'language', 'subtype', 'lock'], true) => 'name',
                        in_array($key, ['length', 'precision', 'total', 'places', 'srid', 'dimensions'], true) => 'number',
                        // A column's first counter value, which MySQL gets in a statement of its own.
                        in_array($key, ['from', 'startingValue'], true) && $definition instanceof ColumnDefinition => 'number',
                        $expression => 'expression',
                        $key === 'operatorClass' => 'operator',
                        $key === 'allowed' && ($type === 'enum' || $type === 'set') => 'value',
                        default => null,
                    };

                    if ($kind !== null && $part !== '') {
                        $copied[] = ["[{$name}] ({$key})", (string) $part, $kind];
                    }
                }
            }
        }

        return $copied;
    }

    /**
     * Adds the keys that no create statement made, then checks those that one
     * did make, which the server hardly looked at, and puts back what adding
     * them took from the indexes.
     *
     * @throws LoadFailed
     */
    public static function finishKeys(): void
    {
        $pending = self::pending();

        foreach ($pending->keys as $key) {
            if (! $key->inline) {
                self::addForeignKey($key);
            }
        }

        $inline = [];

        foreach ($pending->keys as $key) {
            if ($key->inline) {
                $inline[$key->connection->getName()][] = $key;
            }
        }

        foreach ($inline as $keys) {
            try {
                $failures = (new MySqlKeyCheck($pending->names($keys[0]->connection), $keys))->failures();
            } catch (QueryException $exception) {
                $failures = [$exception->getMessage()];
            }

            if ($failures !== []) {
                throw LoadFailed::forForeignKeys($failures);
            }
        }

        foreach ($pending->hashes as $blueprint) {
            $blueprint->restoreHashIndexes();
        }

        self::$pending = null;
    }

    public static function addForeignKey(PendingKey $key): void
    {
        $blueprint = new self($key->connection, $key->table);
        $blueprint->commands = [$key->definition];
        $blueprint->build();
    }

    public static function dropForeignKey(PendingKey $key): void
    {
        $blueprint = new self($key->connection, $key->table);
        $blueprint->dropForeign($key->name());
        $blueprint->build();
    }

    /**
     * Suspend an outer load while a nested definition runs.
     */
    public static function suspendPending(PendingKeys $next = new PendingKeys): PendingKeys
    {
        $pending = self::pending();
        self::$pending = $next;

        return $pending;
    }

    public static function restorePending(PendingKeys $pending): void
    {
        self::$pending = $pending;
    }

    private static function pending(): PendingKeys
    {
        return self::$pending ??= new PendingKeys;
    }

    private function ensureExtensionsExist(): void
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return;
        }

        $extensions = [];

        foreach ($this->getAddedColumns() as $column) {
            $extension = match ($column->get('type')) {
                'vector' => 'vector',
                'geometry', 'geography' => 'postgis',
                default => null,
            };

            if ($extension !== null) {
                $extensions[$extension] = true;
            }
        }

        foreach (array_keys($extensions) as $extension) {
            $name = $this->grammar->wrap($extension);
            $this->connection->statement("create extension if not exists {$name}");
        }
    }

    /**
     * MySQL consumes backslashes in SQL strings, unlike the file's PHP value.
     * Column comments are left to Laravel, which escapes them itself.
     */
    private function escapeMySqlStrings(): void
    {
        if (! in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach ($this->getColumns() as $column) {
            $default = $column->get('default');

            if (is_string($default)) {
                $column->set('default', str_replace('\\', '\\\\', $default));
            }

            // Those of enum() and set(), in which the file has only the quotes doubled.
            $allowed = $column->get('allowed');

            if (is_array($allowed)) {
                $column->set('allowed', array_map(
                    fn (mixed $value): mixed => is_string($value) ? str_replace('\\', '\\\\', $value) : $value,
                    $allowed,
                ));
            }
        }

        foreach ($this->commands as $command) {
            $comment = $command->get('comment');

            if ($command->get('name') === 'tableComment' && is_string($comment)) {
                $command->set('comment', str_replace('\\', '\\\\', $comment));
            }
        }
    }
}
