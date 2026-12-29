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
     * never a default case.
     *
     * The implementer guarantees that:
     * - the first call creates the column, using Blueprint's own method name,
     *   so that the translator can switch an integer method to its unsigned
     *   form for a column referencing an auto-increment column;
     * - the following calls carry every other fact of the column, since the
     *   translator adds none. A fact that has no exact call makes the whole
     *   column a Problem;
     * - a counting column (auto-increment or identity) that is the whole
     *   primary key is created with an "increments" method. Such a method
     *   declares the key, so the translator prints no primary() line exactly
     *   when the first call is one. Any other auto-increment column chains
     *   autoIncrement(), and the translator prints the primary() line.
     *
     * The Problem has kind "column", the table's name and the column's name.
     *
     * @return list<Call>|Problem
     */
    public function column(Column $column, Table $table): array|Problem;
}
