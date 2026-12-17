<?php

namespace App\OpenData\Writers;

/**
 * One format of the open data (item 203). A writer gets each table in turn: begin() with its definition from
 * App\OpenData\Tables, row() with the published values in the columns' order (scalars, null, and arrays for the
 * array and object columns), end() when the table is done, and finish() once at the end. files() names what it wrote,
 * relative to the target folder.
 */
interface TableWriter
{
    public function begin(array $table): void;

    /** @param  list<mixed>  $values */
    public function row(array $values): void;

    public function end(): void;

    public function finish(): void;

    /** @return list<string> */
    public function files(): array;
}
