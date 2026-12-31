<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Fluent;
use Phema\Load\Loader;
use Phema\Load\LoadFailed;
use Phema\Tests\Support\Engines;
use Phema\Tests\Support\FakeSchema;
use Phema\Tests\Support\MySql;

/*
 * MySQL and MariaDB get a table's indexes and foreign keys in its create
 * statement, with the checks off. A load must still end as it would have with
 * each added afterwards.
 */

/**
 * @return list<string> What a load sent.
 */
function inlineLoad(MySqlConnection $connection, Closure $definition, array $migrations = []): array
{
    $sent = [];
    $listening = true;
    $connection->listen(function (QueryExecuted $query) use (&$sent, &$listening): void {
        if ($listening) {
            $sent[] = $query->sql;
        }
    });

    try {
        app(Loader::class)->load($connection, new FakeSchema($definition, $migrations));
    } finally {
        $listening = false;
    }

    return $sent;
}

function inlineChecks(MySqlConnection $connection): int
{
    return (int) $connection->scalar('select @@session.foreign_key_checks', [], false);
}

/**
 * @return list<string> Every foreign key as "table.name>target".
 */
function inlineKeys(MySqlConnection $connection): array
{
    $rows = $connection->select(
        'select concat(table_name, ".", constraint_name, ">", referenced_table_name) as k '
        .'from information_schema.referential_constraints where constraint_schema = database() order by 1'
    );

    return array_column(array_map(fn (object $row): array => (array) $row, $rows), 'k');
}

function inlineParents(): void
{
    Schema::create('parents', function (Blueprint $table): void {
        $table->id();
        $table->string('code', 20);
        $table->unique('code');
    });
}

/** A child written before its parent, as a dump orders tables by name. */
function inlineChildren(): void
{
    Schema::create('children', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('parent_id');
        $table->unsignedBigInteger('older_id')->nullable();
        $table->string('name', 50);
        $table->index('parent_id', 'by_parent');
        $table->index('older_id', 'by_older');
        $table->index('name', 'by_name');
        $table->foreign('parent_id', 'child_parent')->references('id')->on('parents')->cascadeOnDelete();
        $table->foreign('older_id', 'child_older')->references('id')->on('children')->nullOnDelete();
    });
}

foreach (MySql::variants() as $variant) {
    test("{$variant}: a table is created with its indexes and keys in one statement", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $sent = inlineLoad($a, function (): void {
                inlineChildren();
                inlineParents();
            });

            $schema = array_values(preg_grep('/^(create|alter) table `(children|parents)`/', $sent) ?: []);

            expect($schema)->toHaveCount(2)
                ->and($schema[0])->toContain('`by_parent`', '`by_name`', '`child_parent`', '`child_older`')
                ->and($schema[1])->toContain('`parents_code_unique`')
                ->and(inlineKeys($a))->toBe(['children.child_older>children', 'children.child_parent>parents'])
                ->and(inlineChecks($a))->toBe(1);
        });
    });

    test("{$variant}: keys and indexes work with a table prefix", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $prefixed = MySql::onPrefix($a, 'pre_');
            $sent = inlineLoad($prefixed, function (): void {
                inlineChildren();
                inlineParents();
            });

            expect(preg_grep('/^alter table/', $sent))->toBe([])
                ->and(inlineKeys($prefixed))->toBe(['pre_children.child_older>pre_children', 'pre_children.child_parent>pre_parents']);
        });
    });

    test("{$variant}: a key that needs an index of its own is added afterwards", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $sent = inlineLoad($a, function (): void {
                inlineParents();
                Schema::create('children', function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->foreign('parent_id', 'child_parent')->references('id')->on('parents');
                });
            });

            expect(implode("\n", $sent))->toContain('alter table `children` add constraint `child_parent`')
                ->and(MySql::snapshotOfTable($a, 'children'))->toContain('KEY `child_parent` (`parent_id`)');
        });
    });

    test("{$variant}: a key on an index the server made for an earlier key loads as before", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            // What the server says when each key is added by itself.
            $b->statement('create table hubs (id bigint unsigned primary key, parent_id bigint unsigned)');
            $b->statement('create table spokes (id bigint unsigned primary key, hub_parent bigint unsigned, key by_hub (hub_parent))');
            $b->statement('alter table hubs add constraint hub_self foreign key (parent_id) references hubs (id)');
            $accepted = rescue(fn () => $b->statement('alter table spokes add constraint spoke_hub foreign key (hub_parent) references hubs (parent_id)'), false, false);

            $load = fn () => inlineLoad($a, function (): void {
                Schema::create('hubs', function (Blueprint $table): void {
                    $table->unsignedBigInteger('id')->primary();
                    $table->unsignedBigInteger('parent_id')->nullable();
                    $table->foreign('parent_id', 'hub_self')->references('id')->on('hubs');
                });
                Schema::create('spokes', function (Blueprint $table): void {
                    $table->unsignedBigInteger('id')->primary();
                    $table->unsignedBigInteger('hub_parent')->nullable();
                    $table->index('hub_parent', 'by_hub');
                    $table->foreign('hub_parent', 'spoke_hub')->references('parent_id')->on('hubs');
                });
            });

            if ($accepted === false) {
                expect($load)->toThrow(LoadFailed::class, 'table [spokes]');
            } else {
                $load();
                expect(inlineKeys($a))->toBe(['hubs.hub_self>hubs', 'spokes.spoke_hub>hubs']);
            }

            expect(inlineChecks($a))->toBe(1);
        });
    });

    test("{$variant}: a key on an index that is not unique ends as the server has it", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            // MySQL 8.0 takes it and names no index for it; 8.4 refuses it.
            $b->statement('create table hubs (id bigint unsigned primary key, code int, key by_code (code))');
            $b->statement('create table spokes (id bigint unsigned primary key, code int, key by_code (code))');
            $accepted = rescue(fn () => $b->statement('alter table spokes add constraint spoke_hub foreign key (code) references hubs (code)'), false, false);

            $load = fn () => inlineLoad($a, function (): void {
                foreach (['spokes', 'hubs'] as $name) {
                    Schema::create($name, function (Blueprint $table) use ($name): void {
                        $table->unsignedBigInteger('id')->primary();
                        $table->integer('code')->nullable();
                        $table->index('code', 'by_code');

                        if ($name === 'spokes') {
                            $table->foreign('code', 'spoke_hub')->references('code')->on('hubs');
                        }
                    });
                }
            });

            if ($accepted === false) {
                expect($load)->toThrow(LoadFailed::class, 'table [spokes]');
            } else {
                $load();
                expect(inlineKeys($a))->toBe(['spokes.spoke_hub>hubs']);
            }
        });
    });

    test("{$variant}: a key the server takes only unchecked fails the load, which keeps the tables", function (Closure $definition, string $key) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) use ($definition, $key) {
            expect(fn () => inlineLoad($a, $definition, ['2024_01_01_000000_keys']))
                ->toThrow(LoadFailed::class, "[{$key}]");

            expect(Schema::connection($a->getName())->hasTable('children'))->toBeTrue()
                ->and(Schema::connection($a->getName())->hasTable('migrations'))->toBeFalse()
                ->and(inlineChecks($a))->toBe(1);
        });
    })->with([
        'the target never comes' => [function (): void {
            inlineChildren();
        }, 'children.child_parent'],
        'the target keeps no keys' => [function (): void {
            inlineChildren();
            Schema::create('parents', function (Blueprint $table): void {
                $table->engine('MyISAM');
                $table->id();
            });
        }, 'children.child_parent'],
    ]);

    test("{$variant}: a key that does not fit a later table is reported for its own table", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            expect(fn () => inlineLoad($a, function (): void {
                inlineChildren();
                Schema::create('parents', function (Blueprint $table): void {
                    $table->unsignedBigInteger('other')->primary();
                });
            }))->toThrow(LoadFailed::class, 'table [children]');

            expect(Schema::connection($a->getName())->hasTable('parents'))->toBeTrue()
                ->and(inlineChecks($a))->toBe(1);
        });
    });

    test("{$variant}: the message of a failed check says what stays", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            expect(fn () => inlineLoad($a, inlineChildren(...)))
                ->toThrow(LoadFailed::class, 'The tables were created and stay, and no migrations were recorded.');
        });
    });

    test("{$variant}: a key that does not fit an existing table fails as before", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            expect(fn () => inlineLoad($a, function (): void {
                Schema::create('parents', function (Blueprint $table): void {
                    $table->unsignedInteger('id')->primary();
                });
                inlineChildren();
            }))->toThrow(LoadFailed::class, 'table [children]');

            expect(inlineChecks($a))->toBe(1);
        });
    });

    test("{$variant}: a dangling key of a table that was there is not left broken", function (string $column) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) use ($column) {
            $a->statement('set session foreign_key_checks = 0');
            $a->statement("create table orphans (id int primary key, parent_id {$column}, constraint orphan_parent foreign key (parent_id) references parents (id))");
            $a->statement('set session foreign_key_checks = 1');

            // The new table has no key of its own.
            expect(fn () => inlineLoad($a, inlineParents(...)))->toThrow(LoadFailed::class);
            expect(inlineChecks($a))->toBe(1);
        });
    })->with(['int', 'varchar(20)']);

    test("{$variant}: a fitting dangling key of a table that was there loads", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('set session foreign_key_checks = 0');
            $a->statement('create table orphans (id int primary key, parent_id bigint unsigned, constraint orphan_parent foreign key (parent_id) references parents (id))');
            $a->statement('set session foreign_key_checks = 1');

            inlineLoad($a, inlineParents(...));

            expect(inlineKeys($a))->toBe(['orphans.orphan_parent>parents']);
        });
    });

    test("{$variant}: a caller with the checks off keeps them off and is not checked", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('set session foreign_key_checks = 0');

            $sent = inlineLoad($a, inlineChildren(...), ['2024_01_01_000000_keys']);

            expect(implode("\n", preg_grep('/^create table `children`/', $sent) ?: []))
                ->toContain('`by_parent`')->not->toContain('foreign key')
                ->and($sent)->not->toContain('set session foreign_key_checks = 1')
                ->and(inlineChecks($a))->toBe(0)
                ->and(inlineKeys($a))->toBe(['children.child_older>children', 'children.child_parent>parents'])
                ->and($a->table('migrations')->count())->toBe(1);
        });
    });

    test("{$variant}: an index written in an unknown way stops the load", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->setSchemaGrammar(new class($a) extends MySqlGrammar
            {
                public function compileIndex(Blueprint $blueprint, Fluent $command): string
                {
                    return "create index {$this->wrap($command->index)} on {$this->wrapTable($blueprint)} ({$this->columnize($command->columns)})";
                }
            });

            expect(fn () => inlineLoad($a, inlineChildren(...)))
                ->toThrow(LoadFailed::class, 'how this Laravel version writes an index');
            expect(Schema::connection($a->getName())->hasTable('children'))->toBeFalse();
        });
    });
}

foreach (Engines::only('mariadb')->run as $engine) {
    foreach (['mariadb', 'maria-on-mysql'] as $variant) {
        test("{$variant}: cascading into a column that may be null is refused as before", function () use ($variant) {
            MySql::onDatabases($variant, function (MySqlConnection $a) {
                expect(fn () => inlineLoad($a, function (): void {
                    Schema::create('children', function (Blueprint $table): void {
                        $table->id();
                        $table->integer('code');
                        $table->index('code', 'by_code');
                        $table->foreign('code', 'child_parent')->references('code')->on('parents')->cascadeOnUpdate();
                    });
                    Schema::create('parents', function (Blueprint $table): void {
                        $table->id();
                        $table->integer('code')->nullable();
                        $table->unique('code');
                    });
                }))->toThrow(LoadFailed::class, '[children.child_parent]: it cascades updates');
            });
        });
    }
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: inline keys")->skip($reason);
}
