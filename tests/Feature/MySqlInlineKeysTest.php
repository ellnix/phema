<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\DB;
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
 * @param  list<string>  $migrations
 * @return list<string> What a load sent.
 */
function inlineLoad(MySqlConnection $connection, Closure $definition, array $migrations = []): array
{
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        app(Loader::class)->load($connection, new FakeSchema($definition, $migrations));
    } finally {
        $connection->disableQueryLog();
    }

    return array_map(strval(...), array_column($connection->getQueryLog(), 'query'));
}

/**
 * @param  list<string>  $statements
 */
function inlineSent(array $statements, string $start): string
{
    return implode("\n", array_filter($statements, fn (string $sql): bool => str_starts_with($sql, $start)));
}

function inlineChecks(MySqlConnection $connection): int
{
    return in_array($connection->scalar('select @@session.foreign_key_checks', [], false), [1, '1'], true) ? 1 : 0;
}

/**
 * @return list<string> Every foreign key as "table.name>target".
 */
function inlineKeys(MySqlConnection $connection): array
{
    $keys = [];

    foreach ($connection->select(
        'select concat(table_name, ".", constraint_name, ">", referenced_table_name) as k '
        .'from information_schema.referential_constraints where constraint_schema = database() order by 1'
    ) as $row) {
        $key = is_object($row) ? (get_object_vars($row)['k'] ?? null) : null;
        $keys[] = is_string($key) ? $key : '';
    }

    return $keys;
}

/** A not null column that cascades from a column of a later table that may be null. */
function inlineCascade(string $column, string $referenced): Closure
{
    return function () use ($column, $referenced): void {
        Schema::create('children', function (Blueprint $table) use ($column, $referenced): void {
            $table->id();
            $table->integer('code');
            $table->index('code', 'by_code');
            $table->foreign($column, 'child_parent')->references($referenced)->on('parents')->cascadeOnUpdate();
        });
        Schema::create('parents', function (Blueprint $table): void {
            $table->id();
            $table->integer('code')->nullable();
            $table->unique('code');
        });
    };
}

/** A table that was there, with a key that waits for a column of another type. */
function inlineOrphan(MySqlConnection $connection, string $target): void
{
    $connection->statement('set session foreign_key_checks = 0');
    $connection->statement("create table orphans (id int primary key, parent_id varchar(20), constraint orphan_parent foreign key (parent_id) references {$target} (id))");
    $connection->statement('set session foreign_key_checks = 1');
}

/** A table whose own key would take it into one create statement. */
function inlineSelfKeyed(string $name): Closure
{
    return function () use ($name): void {
        Schema::create($name, function (Blueprint $table) use ($name): void {
            $table->id();
            $table->unsignedBigInteger('older_id')->nullable();
            $table->index('older_id', 'by_older');
            $table->foreign('older_id', 'parent_older')->references('id')->on($name);
        });
    };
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

            expect(inlineSent($sent, 'alter table'))->toBe('')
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

    test("{$variant}: a dangling key of a table that was there is not left broken", function (string $column, bool $selfKey) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) use ($column, $selfKey) {
            $a->statement('set session foreign_key_checks = 0');
            $a->statement("create table orphans (id int primary key, parent_id {$column}, constraint orphan_parent foreign key (parent_id) references parents (id))");
            $a->statement('set session foreign_key_checks = 1');

            // With a key of its own the new table is created with the checks off.
            expect(fn () => inlineLoad($a, function () use ($selfKey): void {
                Schema::create('parents', function (Blueprint $table) use ($selfKey): void {
                    $table->id();
                    $table->unsignedBigInteger('older_id')->nullable();
                    $table->index('older_id', 'by_older');

                    if ($selfKey) {
                        $table->foreign('older_id', 'parent_older')->references('id')->on('parents');
                    }
                });
            }))->toThrow(LoadFailed::class);
            expect(inlineChecks($a))->toBe(1);
        });
    })->with(['int', 'varchar(20)'])->with(['no key of its own' => false, 'a key of its own' => true]);

    test("{$variant}: a table that keeps no keys loads with them as before", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            inlineLoad($a, function (): void {
                Schema::create('children', function (Blueprint $table): void {
                    $table->engine('MyISAM');
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->index('parent_id', 'by_parent');
                    $table->foreign('parent_id', 'child_parent')->references('id')->on('parents');
                });
                inlineParents();
            });

            expect(inlineKeys($a))->toBe([]);
        });
    });

    test("{$variant}: a key that was there and waits for a later index is refused as before", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->statement('set session foreign_key_checks = 0');
            $a->statement('create table orphans (id int primary key, code int not null, key by_code (code), constraint orphan_parent foreign key (code) references parents (code) on update cascade)');
            $a->statement('set session foreign_key_checks = 1');

            // The server will not create the table before the index is there.
            expect(fn () => inlineLoad($a, function (): void {
                Schema::create('parents', function (Blueprint $table): void {
                    $table->unsignedBigInteger('id')->primary();
                    $table->integer('code')->nullable();
                    $table->unique('code');
                });
            }))->toThrow(LoadFailed::class, 'table [parents]');
        });
    });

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

            $create = inlineSent($sent, 'create table `children`');

            expect(str_contains($create, '`by_parent`'))->toBeTrue()
                ->and(str_contains($create, 'foreign key'))->toBeFalse()
                ->and(inlineSent($sent, 'set session foreign_key_checks'))->toBe('')
                ->and(inlineChecks($a))->toBe(0)
                ->and(inlineKeys($a))->toBe(['children.child_older>children', 'children.child_parent>parents'])
                ->and($a->table('migrations')->count())->toBe(1);
        });
    });

    test("{$variant}: a dump declares the index the server made for a key, so the key loads inline", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement('create table parents (id bigint unsigned auto_increment primary key)');
            $a->statement('create table children (id bigint unsigned auto_increment primary key, parent_id bigint unsigned, constraint child_parent foreign key (parent_id) references parents (id))');

            $b->flushQueryLog();
            $b->enableQueryLog();
            [$first, $second] = MySql::roundTrip($a, $b);
            $create = inlineSent(array_map(strval(...), array_column($b->getQueryLog(), 'query')), 'create table `children`');

            expect($first)->toContain("index(['parent_id'], 'child_parent')")
                ->and($second)->toBe($first)
                ->and(str_contains($create, 'constraint `child_parent` foreign key'))->toBeTrue();
        });
    });

    test("{$variant}: tables of another current database than the configured one are checked", function (Closure $definition) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) use ($definition) {
            // The load makes its tables here, not in the database the config names.
            $a->statement('use `'.$b->getDatabaseName().'`');

            expect(fn () => inlineLoad($a, $definition))->toThrow(LoadFailed::class, '[children.child_parent]');
        });
    })->with([
        'the target never comes' => [function (): void {
            inlineChildren();
        }],
        'the target keeps no keys' => [function (): void {
            inlineChildren();
            Schema::create('parents', function (Blueprint $table): void {
                $table->engine('MyISAM');
                $table->id();
            });
        }],
    ]);

    test("{$variant}: a key whose table the file renames or drops fails the load", function (Closure $then) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) use ($then) {
            expect(fn () => inlineLoad($a, function () use ($then): void {
                inlineChildren();
                $then();
            }, ['2024_01_01_000000_keys']))->toThrow(LoadFailed::class, '[children.child_parent]');

            expect(Schema::connection($a->getName())->hasTable('migrations'))->toBeFalse();
        });
    })->with([
        'renamed' => [fn () => Schema::rename('children', 'others')],
        'dropped' => [fn () => Schema::drop('children')],
    ]);

    test("{$variant}: a hash unique index of a table with a comment survives a dump and load", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            // MariaDB makes it a btree at the next ALTER, so nothing may follow it. MySQL has no hash index to lose.
            $a->statement("create table parents (id bigint unsigned primary key, code int null, unique by_code (code) using hash) comment 'hello'");

            [$first, $second] = MySql::roundTrip($a, $b);

            expect($second)->toBe($first)
                ->and(MySql::snapshotOfTable($b, 'parents'))->toBe(MySql::snapshotOfTable($a, 'parents'));
        });
    });

    test("{$variant}: a key that spells its target otherwise ends as the server has it", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            // The server takes the target's spelling, but only from a table that exists.
            $b->statement('create table parents (id bigint unsigned primary key, Code int null, unique by_code (Code))');
            $b->statement('create table children (id bigint unsigned primary key, code int null, key ix (code))');
            $b->statement('alter table children add constraint child_parent foreign key (code) references parents (CODE)');

            inlineLoad($a, function (): void {
                Schema::create('children', function (Blueprint $table): void {
                    $table->unsignedBigInteger('id')->primary();
                    $table->integer('code')->nullable();
                    $table->index('code', 'ix');
                    $table->foreign('code', 'child_parent')->references('CODE')->on('parents');
                });
                Schema::create('parents', function (Blueprint $table): void {
                    $table->unsignedBigInteger('id')->primary();
                    $table->integer('Code')->nullable();
                    $table->unique('Code', 'by_code');
                });
            });

            expect(MySql::snapshotOfTable($a, 'children'))->toBe(MySql::snapshotOfTable($b, 'children'));
        });
    });

    test("{$variant}: a missing target is found out, however the table is named", function (string $prefix, string $table) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) use ($prefix, $table) {
            $connection = $prefix === '' ? $a : MySql::onPrefix($a, $prefix);
            $name = str_replace('{other}', $b->getDatabaseName(), $table);

            expect(fn () => inlineLoad($connection, function () use ($name): void {
                Schema::create($name, function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->index('parent_id', 'by_parent');
                    $table->foreign('parent_id', 'child_parent')->references('id')->on('nowhere');
                });
            }))->toThrow(LoadFailed::class);
        });
    })->with([
        'with a prefix' => ['pre_', 'children'],
        'with its database' => ['', '{other}.children'],
        // Where the server folds names it lowercases "İ" to "i", which PHP does not.
        'with letters PHP lowercases otherwise' => ['', 'İçocuk'],
    ]);

    test("{$variant}: a key into a table named with its database ends as when added afterwards", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $other = $b->getDatabaseName();

            // The target comes later, so a create statement would keep "ID" as written.
            inlineLoad($a, function () use ($other): void {
                Schema::create('children', function (Blueprint $table) use ($other): void {
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->index('parent_id', 'by_parent');
                    $table->foreign('parent_id', 'child_parent')->references('ID')->on("{$other}.parents");
                });
                Schema::create("{$other}.parents", function (Blueprint $table): void {
                    $table->id();
                });
            });

            expect(MySql::snapshotOfTable($a, 'children'))->toContain("REFERENCES `{$other}`.`parents` (`id`)");
        });
    });

    test("{$variant}: a table named with its database gets its keys", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $other = $b->getDatabaseName();

            inlineLoad($a, function () use ($other): void {
                Schema::create("{$other}.parents", function (Blueprint $table): void {
                    $table->id();
                });
                // The server looks for an unqualified target beside the table.
                Schema::create("{$other}.children", function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->index('parent_id', 'by_parent');
                    $table->foreign('parent_id', 'child_parent')->references('id')->on('parents');
                });
            });

            expect(inlineKeys($b))->toBe(['children.child_parent>parents']);
        });
    });

    test("{$variant}: good keys load into another current database than the configured one", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement('use `'.$b->getDatabaseName().'`');

            inlineLoad($a, function (): void {
                inlineChildren();
                inlineParents();
            });

            expect(inlineKeys($b))->toHaveCount(2);
        });
    });

    test("{$variant}: a later table that does not fit is reported, however the key names it", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            // "PARENTS" is the table only where the server folds names.
            $folded = ! in_array($a->scalar('select @@lower_case_table_names'), [0, '0'], true);

            expect(fn () => inlineLoad($a, function (): void {
                Schema::create('children', function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->index('parent_id', 'by_parent');
                    $table->foreign('parent_id', 'child_parent')->references('id')->on('PARENTS');
                });
                Schema::create('parents', function (Blueprint $table): void {
                    $table->unsignedInteger('id')->primary();
                });
            }))->toThrow(LoadFailed::class, $folded ? 'table [children]' : '[children.child_parent]');
        });
    });

    test("{$variant}: a key that spells a target column in other letters ends as the server has it", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            // PHP's strtolower() leaves "İ" alone, MySQL takes "i" for it, MariaDB does not.
            $b->statement('create table parents (`key` bigint unsigned primary key, `İ` bigint unsigned not null, unique by_i (`İ`))');
            $b->statement('create table children (id bigint unsigned primary key, code bigint unsigned not null, key by_code (code))');
            $accepted = rescue(fn () => $b->statement('alter table children add constraint child_parent foreign key (code) references parents (i)'), false, false);

            $load = fn () => inlineLoad($a, function (): void {
                Schema::create('children', function (Blueprint $table): void {
                    $table->unsignedBigInteger('id')->primary();
                    $table->unsignedBigInteger('code');
                    $table->index('code', 'by_code');
                    $table->foreign('code', 'child_parent')->references('i')->on('parents');
                });
                Schema::create('parents', function (Blueprint $table): void {
                    $table->unsignedBigInteger('key')->primary();
                    $table->unsignedBigInteger('İ');
                    $table->unique('İ', 'by_i');
                });
            });

            if ($accepted === false) {
                expect($load)->toThrow(LoadFailed::class, 'child_parent');
            } else {
                $load();
                expect(MySql::snapshotOfTable($a, 'children'))->toBe(MySql::snapshotOfTable($b, 'children'));
            }
        });
    });

    test("{$variant}: a key between tables PHP would lowercase otherwise ends as the server has it", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            // MariaDB with folded names cannot add this key at all.
            $b->statement('create table `Çİ` (id bigint unsigned primary key)');
            $b->statement('create table `İÇ` (id bigint unsigned primary key, parent_id bigint unsigned null, key by_parent (parent_id))');
            $accepted = rescue(fn () => $b->statement('alter table `İÇ` add constraint child_parent foreign key (parent_id) references `Çİ` (id)'), false, false);

            $load = fn () => inlineLoad($a, function (): void {
                Schema::create('İÇ', function (Blueprint $table): void {
                    $table->unsignedBigInteger('id')->primary();
                    $table->unsignedBigInteger('parent_id')->nullable();
                    $table->index('parent_id', 'by_parent');
                    $table->foreign('parent_id', 'child_parent')->references('id')->on('Çİ');
                });
                Schema::create('Çİ', function (Blueprint $table): void {
                    $table->unsignedBigInteger('id')->primary();
                });
            });

            if ($accepted === false) {
                expect($load)->toThrow(LoadFailed::class);
            } else {
                $load();
                expect(MySql::translate($a)->problems)->toBe([])
                    ->and(inlineKeys($a))->toBe(inlineKeys($b));
            }
        });
    });

    test("{$variant}: a good key of a table PHP would lowercase otherwise loads", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            inlineLoad($a, function (): void {
                Schema::create('İçocuk', function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->index('parent_id', 'by_parent');
                    $table->foreign('parent_id', 'child_parent')->references('id')->on('parents');
                });
                inlineParents();
            });

            expect(inlineKeys($a))->toHaveCount(1);
        });
    });

    test("{$variant}: a failing table keeps its own error beside a waiting table without keys", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            expect(fn () => inlineLoad($a, function (): void {
                Schema::create('children', function (Blueprint $table): void {
                    $table->engine('MyISAM');
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->index('parent_id', 'by_parent');
                    $table->foreign('parent_id', 'child_parent')->references('id')->on('parents');
                });
                Schema::create('parents', function (Blueprint $table): void {
                    $table->id();
                    $table->integer('code');
                    $table->index('code', 'twice');
                    $table->index('id', 'twice');
                });
            }))->toThrow(LoadFailed::class, 'Duplicate key name');
        });
    });

    test("{$variant}: an index with a lock of its own is added by itself", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            inlineLoad($a, function (): void {
                Schema::create('children', function (Blueprint $table): void {
                    $table->id();
                    $table->integer('code');
                    $table->index('code', 'by_code')->lock('none');
                });
            });

            expect(MySql::snapshotOfTable($a, 'children'))->toContain('KEY `by_code` (`code`)');
        });
    });

    test("{$variant}: only a primary, unique or plain index lets a key into the create statement", function (string $index, bool $inline) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) use ($index, $inline) {
            $sent = inlineLoad($a, function () use ($index): void {
                Schema::create('parents', function (Blueprint $table): void {
                    $table->string('code', 20)->primary();
                });
                Schema::create('children', function (Blueprint $table) use ($index): void {
                    $table->string('code', 20);
                    $table->{$index}('code');
                    $table->foreign('code', 'child_parent')->references('code')->on('parents');
                });
            });

            expect(str_contains(inlineSent($sent, 'create table `children`'), 'foreign key'))->toBe($inline)
                ->and(inlineKeys($a))->toBe(['children.child_parent>parents']);
        });
    })->with(['primary' => ['primary', true], 'unique' => ['unique', true], 'full-text' => ['fullText', false]]);

    test("{$variant}: a temporary table with a key fails as before", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            expect(fn () => inlineLoad($a, function (): void {
                inlineParents();
                Schema::create('children', function (Blueprint $table): void {
                    $table->temporary();
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->index('parent_id', 'by_parent');
                    $table->foreign('parent_id', 'child_parent')->references('id')->on('parents');
                });
            }))->toThrow(LoadFailed::class, 'table [children]');
        });
    });

    test("{$variant}: a check that cannot run fails the load", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->beforeExecuting(function (string $query) use ($a): void {
                if (str_contains($query, 'unique_constraint_name')) {
                    throw new QueryException((string) $a->getName(), $query, [], new RuntimeException('gone'));
                }
            });

            expect(fn () => inlineLoad($a, function (): void {
                inlineChildren();
                inlineParents();
            }, ['2024_01_01_000000_keys']))->toThrow(LoadFailed::class, 'could not verify');

            expect(Schema::connection($a->getName())->hasTable('migrations'))->toBeFalse();
        });
    });

    test("{$variant}: the catalog is read where the tables were written", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $name = (string) $a->getName();
            config([
                "database.connections.{$name}.read" => ['database' => $b->getDatabaseName()],
                "database.connections.{$name}.write" => ['database' => $a->getDatabaseName()],
            ]);
            DB::purge($name);
            $split = MySql::connection($name);

            inlineLoad($split, function (): void {
                inlineChildren();
                inlineParents();
            });

            expect(inlineKeys($a))->toHaveCount(2);
        });
    });

    test("{$variant}: a name PDO would misread keeps the create statement as it was", function (string $name) use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) use ($name) {
            $sent = inlineLoad($a, function () use ($name): void {
                inlineParents();
                Schema::create('children', function (Blueprint $table) use ($name): void {
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->index('parent_id', $name === 'index' ? 'by?parent' : 'by_parent');
                    $table->foreign('parent_id', $name === 'key' ? 'child?parent' : 'child_parent')->references('id')->on('parents');
                });
            });
            $create = inlineSent($sent, 'create table `children`');

            expect(str_contains($create, '?'))->toBe(PHP_VERSION_ID >= 80400)
                ->and(inlineKeys($a))->toHaveCount(1);
        });
    })->with(['index', 'key']);

    test("{$variant}: a waiting key of the wrong type is found with a table prefix", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $prefixed = MySql::onPrefix($a, 'pre_');
            inlineOrphan($prefixed, 'pre_parents');

            expect(fn () => inlineLoad($prefixed, inlineSelfKeyed('parents')))->toThrow(LoadFailed::class);
        });
    });

    test("{$variant}: a waiting key of another database is found", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            inlineOrphan($b, '`'.$a->getDatabaseName().'`.parents');

            expect(fn () => inlineLoad($a, inlineSelfKeyed('parents')))->toThrow(LoadFailed::class);
        });
    });

    test("{$variant}: a waiting key that names the table in other letters ends as the server has it", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            // It waits for "Parents" only where the server folds names.
            inlineOrphan($b, 'parents');
            $accepted = rescue(fn () => $b->statement('create table Parents (id bigint unsigned primary key)'), false, false);
            inlineOrphan($a, 'parents');

            $load = fn () => inlineLoad($a, inlineSelfKeyed('Parents'));

            if ($accepted === false) {
                expect($load)->toThrow(LoadFailed::class);
            } else {
                $load();
                expect(inlineKeys($a))->toHaveCount(2);
            }
        });
    });

    test("{$variant}: the keys of every connection a file writes to are checked", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            expect(fn () => inlineLoad($a, function () use ($b): void {
                inlineChildren();
                inlineParents();
                Schema::connection($b->getName())->create('strays', function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('parent_id');
                    $table->index('parent_id', 'by_parent');
                    $table->foreign('parent_id', 'stray_parent')->references('id')->on('nowhere');
                });
            }))->toThrow(LoadFailed::class, '[strays.stray_parent]');
        });
    });

    test("{$variant}: a key is not answered by the same key of the configured database", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a, MySqlConnection $b) {
            $a->statement('create table parents (id bigint unsigned primary key)');
            $a->statement('create table children (id bigint unsigned primary key, parent_id bigint unsigned, key by_parent (parent_id), constraint child_parent foreign key (parent_id) references parents (id))');
            $a->statement('use `'.$b->getDatabaseName().'`');

            expect(fn () => inlineLoad($a, inlineChildren(...)))->toThrow(LoadFailed::class, '[children.child_parent]');
        });
    });

    test("{$variant}: an index written in an unknown way stops the load", function () use ($variant) {
        MySql::onDatabases($variant, function (MySqlConnection $a) {
            $a->setSchemaGrammar(new class($a) extends MySqlGrammar
            {
                /**
                 * @param  Fluent<string, mixed>  $command
                 */
                public function compileIndex(Blueprint $blueprint, Fluent $command): string
                {
                    return "create index by_name on {$this->wrapTable($blueprint)} (name)";
                }
            });

            expect(fn () => inlineLoad($a, inlineChildren(...)))
                ->toThrow(LoadFailed::class, 'how this Laravel version writes an index');
            expect(Schema::connection($a->getName())->hasTable('children'))->toBeFalse();
        });
    });
}

foreach (Engines::only('mysql')->run as $engine) {
    test("{$engine}: a cascade into a nullable column is not added a second time", function () {
        MySql::onDatabases('mysql', function (MySqlConnection $a) {
            $sent = inlineLoad($a, inlineCascade('code', 'code'));

            expect(inlineSent($sent, 'alter table'))->toBe('')
                ->and(inlineKeys($a))->toBe(['children.child_parent>parents']);
        });
    });
}

foreach (Engines::only('mariadb')->run as $engine) {
    foreach (['mariadb', 'maria-on-mysql'] as $variant) {
        test("{$variant}: a key that only a hash index could serve fails the load and stays", function (bool $checks) use ($variant) {
            MySql::onDatabases($variant, function (MySqlConnection $a) use ($checks) {
                $a->statement('set session foreign_key_checks = '.($checks ? 1 : 0));

                expect(fn () => inlineLoad($a, function (): void {
                    inlineParents();
                    Schema::create('children', function (Blueprint $table): void {
                        $table->id();
                        $table->unsignedBigInteger('parent_id');
                        $table->unique('parent_id', 'by_parent', 'hash');
                        $table->foreign('parent_id', 'child_parent')->references('id')->on('parents');
                    });
                }, ['2024_01_01_000000_keys']))->toThrow(LoadFailed::class, 'unique indexes [by_parent] of table [children] "using hash"');

                // With the checks off, the server would drop the key to make the index.
                expect(inlineKeys($a))->toBe(['children.child_parent>parents'])
                    ->and(Schema::connection($a->getName())->hasTable('migrations'))->toBeFalse()
                    ->and(inlineChecks($a))->toBe($checks ? 1 : 0);
            });
        })->with(['checks on' => true, 'checks off' => false]);

        test("{$variant}: a key that references a column with only a hash index fails the load", function (bool $childFirst, bool $later) use ($variant) {
            MySql::onDatabases($variant, function (MySqlConnection $a) use ($childFirst, $later) {
                $parent = fn () => Schema::create('parents', function (Blueprint $table) use ($later): void {
                    $table->id();
                    $table->integer('code');
                    $table->integer('other');
                    $table->unique('code', 'by_code', 'hash');

                    // A later index makes a btree of the hash for a while, so that the key can be added.
                    if ($later) {
                        $table->index('other', 'by_other');
                    }
                });
                $child = fn () => Schema::create('children', function (Blueprint $table): void {
                    $table->id();
                    $table->integer('code');
                    $table->index('code', 'ix');
                    $table->foreign('code', 'child_parent')->references('code')->on('parents');
                });

                expect(fn () => inlineLoad($a, function () use ($childFirst, $parent, $child): void {
                    foreach ($childFirst ? [$child, $parent] : [$parent, $child] as $create) {
                        $create();
                    }
                }, ['2024_01_01_000000_keys']))->toThrow(LoadFailed::class);

                expect(Schema::connection($a->getName())->hasTable('migrations'))->toBeFalse()
                    ->and(inlineChecks($a))->toBe(1);
            });
        })->with(['child first' => true, 'parent first' => false])->with(['hash last' => false, 'an index after the hash' => true]);

        test("{$variant}: hash indexes with a lock of their own are restored too", function () use ($variant) {
            MySql::onDatabases($variant, function (MySqlConnection $a) {
                inlineLoad($a, function (): void {
                    Schema::create('children', function (Blueprint $table): void {
                        $table->id();
                        $table->integer('x');
                        $table->integer('y');
                        $table->unique('x', 'ux', 'hash')->lock('default');
                        $table->unique('y', 'uy', 'hash')->lock('default');
                    });
                });

                expect(substr_count(MySql::snapshotOfTable($a, 'children'), 'USING HASH'))->toBe(2);
            });
        });

        test("{$variant}: cascading into a column that may be null is refused as before", function (string $column, string $referenced) use ($variant) {
            MySql::onDatabases($variant, function (MySqlConnection $a) use ($column, $referenced) {
                expect(fn () => inlineLoad($a, inlineCascade($column, $referenced)))
                    ->toThrow(LoadFailed::class, '[children.child_parent]');
            });
        })->with([
            'spelt as declared' => ['code', 'code'],
            'spelt in another case' => ['CODE', 'Code'],
        ]);
    }
}

foreach (Engines::only('mariadb')->run as $engine) {
    test("{$engine}: a cascade into a nullable column ends as the server has it", function (string $onDelete, bool $strict) {
        MySql::onDatabases('mariadb', function (MySqlConnection $a, MySqlConnection $b) use ($onDelete) {
            // Whether MariaDB takes it depends on the delete rule and on the sql_mode.
            $b->statement('create table parents (id bigint unsigned primary key, code int null, unique by_code (code))');
            $b->statement('create table children (id bigint unsigned primary key, code int not null, key ix (code))');
            $accepted = rescue(fn () => $b->statement("alter table children add constraint child_parent foreign key (code) references parents (code) {$onDelete} on update cascade"), false, false);

            $load = fn () => inlineLoad($a, function () use ($onDelete): void {
                Schema::create('children', function (Blueprint $table) use ($onDelete): void {
                    $table->unsignedBigInteger('id')->primary();
                    $table->integer('code');
                    $table->index('code', 'ix');
                    $foreign = $table->foreign('code', 'child_parent')->references('code')->on('parents')->cascadeOnUpdate();

                    if ($onDelete !== '') {
                        $foreign->onDelete(substr($onDelete, strlen('on delete ')));
                    }
                });
                Schema::create('parents', function (Blueprint $table): void {
                    $table->unsignedBigInteger('id')->primary();
                    $table->integer('code')->nullable();
                    $table->unique('code', 'by_code');
                });
            });

            if ($accepted === false) {
                expect($load)->toThrow(LoadFailed::class, '[children.child_parent]');
            } else {
                $load();
                expect(MySql::snapshotOfTable($a, 'children'))->toBe(MySql::snapshotOfTable($b, 'children'));
            }
        }, ['strict' => $strict]);
    })->with(['none' => '', 'cascade' => 'on delete cascade', 'restrict' => 'on delete restrict', 'no action' => 'on delete no action'])
        ->with(['strict' => true, 'loose' => false]);

    test("{$engine}: without strict mode, a cascade the server takes there loads", function () {
        MySql::onDatabases('mariadb', function (MySqlConnection $a) {
            inlineLoad($a, inlineCascade('code', 'code'));

            expect(inlineKeys($a))->toBe(['children.child_parent>parents']);
        }, ['strict' => false]);
    });
}

foreach (Engines::only('mysql', 'mariadb')->skip as $engine => $reason) {
    test("{$engine}: inline keys")->skip($reason);
}
