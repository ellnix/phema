<?php

declare(strict_types=1);

use Phema\Read\MySqlDefinition;

/*
 * No server writes a clause nobody knows yet, so these definitions are written
 * by hand.
 */
$definition = new MySqlDefinition(<<<'SQL'
    CREATE TABLE `t` (
      `plain` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
      `new` varchar(5) CHARACTER SET latin1 COLLATE latin1_bin DEFAULT 'a) SPARKLY' SPARKLY COMMENT 'DEFAULT \'',
      `run` int /*!90100 SHINY=3 */ DEFAULT ((`plain` + 1)),
      `ignored` int DEFAULT NULL /* `foo`='1' */,
      PRIMARY KEY (`plain`),
      KEY `k` (`new`(3),(lower(`new`))) USING BTREE FLOATING,
      CONSTRAINT `f` FOREIGN KEY (`run`) REFERENCES `p` (`id`) ON DELETE SET NULL DEFERRED,
      SORTED BY (`new`)
    ) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 SPARKLE=1 STATS_PERSISTENT=1 COMMENT='ENGINE=x' UNION=(`a`,`b`)
    SQL);

it('names every clause of a column that nothing accounts for', function () use ($definition) {
    $columns = $definition->columns();

    expect(array_map($definition->unknownInColumn(...), $columns))->toBe([
        'plain' => [],
        'new' => ['SPARKLY'],
        'run' => ['SHINY=3'],
        'ignored' => ['/* `foo`=\'1\' */'],
    ]);
});

it('names the unknown clauses of keys, constraints, lines and table options', function () use ($definition) {
    expect($definition->unknownInKey($definition->keys()['k']))->toBe(['FLOATING'])
        ->and($definition->unknownInConstraint($definition->constraints()['f']))->toBe(['DEFERRED'])
        ->and($definition->unknownLines())->toBe(['  SORTED BY (`new`)'])
        ->and($definition->unknownTableOptions(['stats_persistent']))->toBe(['sparkle', 'union']);
});

it('finds a literal default and not one inside a string', function () use ($definition) {
    expect($definition->literalDefault('new'))->toBe("'a) SPARKLY'")
        ->and($definition->literalDefault('run'))->toBeNull()
        ->and($definition->hasDefault('new'))->toBeTrue()
        ->and($definition->hasDefault('plain'))->toBeFalse();
});
