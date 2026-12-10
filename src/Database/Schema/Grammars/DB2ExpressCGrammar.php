<?php

namespace Easi\DB2\Database\Schema\Grammars;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Fluent;
use LogicException;

class DB2ExpressCGrammar extends DB2Grammar
{
    protected $modifiers = [
        'Nullable',
        'Default',
        'Generated',
        'StoredAs',
        'VirtualAs',
        'Increment',
        'StartWith',
        'Before',
        'ImplicitlyHidden',
    ];

    /**
     * Compile the query to determine if a given table exists.
     *
     * @param  string|null  $schema
     * @param  string  $table
     * @return string
     */
    public function compileTableExists($schema, $table): string
    {
        return sprintf(
            'select count(*) as "exists" from syspublic.all_tables where table_schema = upper(%s) and table_name = upper(%s)',
            $this->quoteString($schema ?? $this->connection->getDefaultSchema()),
            $this->quoteString($table)
        );
    }

    /**
     * Compile the query to determine the list of columns.
     *
     * @return string
     */
    public function compileColumnExists(): string
    {
        return 'select column_name from syspublic.all_ind_columns where table_schema = upper(?) and table_name = upper(?)';
    }

    /**
     * Get the SQL for a stored generated column modifier.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $column
     * @return string|null
     */
    protected function modifyStoredAs(Blueprint $blueprint, Fluent $column): ?string
    {
        if (is_null($column->storedAs)) {
            return null;
        }

        return ' generated always as (' . $this->getValue($column->storedAs) . ')';
    }

    /**
     * Db2 LUW has no virtual generated columns.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $column
     * @return string|null
     */
    protected function modifyVirtualAs(Blueprint $blueprint, Fluent $column): ?string
    {
        if (!is_null($column->virtualAs)) {
            throw new LogicException('Db2 LUW has no virtual generated columns, use storedAs()');
        }

        return null;
    }
}
