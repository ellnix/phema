<?php

declare(strict_types=1);

namespace Phema\Translate;

use Phema\Model\Column;
use Phema\Model\Problem;
use Phema\Model\Table;

/**
 * Turns the columns of one engine into builder calls. An implementation is
 * constructed with the Connection as its only argument, to learn which server
 * it is for; one that does not care needs no constructor. It queries nothing
 * while translating.
 */
interface TypeMap
{
    /**
     * The complete chain for one column, or a Problem. Never a near match,
     * never a default case. $table is what remains after "ignore".
     *
     * The implementer guarantees that:
     * - the first call creates the column, using Blueprint's own method name.
     *   On an engine that reports signedness (MySQL, MariaDB) the reported
     *   type decides. On the others the translator switches an integer method
     *   of a foreign key column to its unsigned form, but only if following
     *   its references, through any number of tables, ends at a column that is
     *   printed as unsigned, as every "increments" method is;
     * - the following calls carry every other fact of the column, since the
     *   translator adds none. A fact that has no exact call makes the whole
     *   column a Problem;
     * - "increments" methods are only for unsigned keys and for engines that
     *   have no signedness, so a signed MySQL key chains integer() or
     *   bigInteger() and autoIncrement();
     * - a counting column (auto-increment or identity) that is the whole
     *   primary key otherwise uses an "increments" method;
     * - autoIncrement(), alone or through an "increments" method, is only on a
     *   column of the primary key: without a primary() line Laravel adds a
     *   primary key of its own. An auto-increment column outside the primary
     *   key is a Problem, as is one on MySQL or MariaDB that does not come
     *   first in that key;
     * - an identity column always chains generatedAs(), and autoIncrement()
     *   only if it is part of the primary key. generatedAs() alone declares no
     *   key, also on PostgreSQL.
     *
     * When the primary key is one column whose chain starts with an
     * "increments" method or has autoIncrement(), Laravel declares the key
     * itself and the translator prints no primary() line: SQLite would reject
     * the second one. It does print it for a composite key.
     *
     * The Problem has kind "column", the table's name and the column's name.
     *
     * A method that the installed Blueprint may lack (tsvector) is returned
     * like any other; the translator checks that it exists.
     *
     * @return list<Call>|Problem
     */
    public function column(Column $column, Table $table): array|Problem;
}
