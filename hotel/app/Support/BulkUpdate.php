<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Writes different values to many rows in one statement, where an update inside a loop would make one trip per row.
 */
final class BulkUpdate
{
    /** Rows per statement, well under the database's limit on bound values. */
    private const CHUNK = 500;

    /**
     * @param  array<string, string>  $columns  column => its database type, such as ['balance' => 'numeric(18,2)']
     * @param  array<int, array<string, mixed>>  $rows  row id => the value of every column
     * @param  array<string, mixed>  $same  columns that get one value on every row
     */
    public static function byId(string $table, array $columns, array $rows, array $same = []): void
    {
        foreach (array_chunk($rows, self::CHUNK, true) as $chunk) {
            $grammar = DB::connection()->getQueryGrammar();
            $sets = [];
            $bindings = [];

            foreach ($columns as $column => $type) {
                $cases = '';

                foreach ($chunk as $id => $values) {
                    $cases .= ' when '.(int) $id." then cast(? as {$type})";
                    $bindings[] = $values[$column];
                }

                $sets[] = $grammar->wrap($column)." = case id{$cases} end";
            }

            foreach ($same as $column => $value) {
                $sets[] = $grammar->wrap($column).' = ?';
                $bindings[] = $value;
            }

            $ids = implode(', ', array_map(intval(...), array_keys($chunk)));

            DB::update('update '.$grammar->wrapTable($table).' set '.implode(', ', $sets)." where id in ({$ids})", $bindings);
        }
    }
}
