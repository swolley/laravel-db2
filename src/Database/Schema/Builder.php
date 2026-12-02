<?php

namespace Easi\DB2\Database\Schema;

use Closure;
use Easi\DB2\Database\DB2Connection;
use Easi\DB2\Database\Schema\Grammars\DB2Grammar;
use Illuminate\Database\Schema\Blueprint;
use LogicException;

/**
 * Class Builder
 *
 * @package Easi\DB2\Database\Schema
 *
 * @property DB2Connection $connection
 * @property DB2Grammar $grammar
 */
class Builder extends \Illuminate\Database\Schema\Builder
{
    /**
     * Get the column listing for a given table.
     *
     * @param string $table
     *
     * @return array
     */
    public function getColumnListing($table): array
    {
        $sql = $this->grammar->compileColumnExists();
        $schemaTable = explode('.', $table);

        if (count($schemaTable) > 1) {
            $schema = $schemaTable[0];
            $table = $schemaTable[1];
        } else {
            $schema = $this->connection->getDefaultSchema();
            $table = $this->connection->getTablePrefix() . $table;
        }

        $results = $this->connection->select($sql, [
            strtoupper($schema),
            strtoupper($table),
        ]);

        return array_values(array_map(function($r) {
            return strtolower(trim((string) $r->column_name));
        }, $results));
    }

    /**
     * Execute the blueprint to build / modify the table.
     *
     * @param Blueprint $blueprint
     */
    protected function build(Blueprint $blueprint): void
    {
        $schemaTable = explode(".", $blueprint->getTable());

        if (count($schemaTable) > 1) {
            $this->connection->setCurrentSchema($schemaTable[0]);
        }

        $blueprint->build();
        $this->connection->resetCurrentSchema();
    }

    /**
     * Create a new command set with a Closure.
     *
     * @param string $table
     * @param Closure|null $callback
     *
     * @return Blueprint
     */
    protected function createBlueprint($table, ?Closure $callback = null): Blueprint
    {
        $connection = $this->connection;

        if (isset($this->resolver)) {
            return call_user_func($this->resolver, $table, $callback);
        }

        return new \Easi\DB2\Database\Schema\Blueprint($connection, $table, $callback);
    }

    /**
     * Get all the table names for the database.
     *
     * @return array
     */
    public function getAllTables(): array
    {
        $list = $this->connection->select(
            $this->grammar->compileGetAllTables(),
            [strtoupper($this->connection->getDefaultSchema())]
        );
        return array_map(fn ($tableObject): string => $this->firstColumn($tableObject), $list);
    }

    /**
     * Drop all tables from the database.
     *
     * @return void
     *
     * @throws LogicException
     */
    public function dropAllTables(): void
    {
        $schema = $this->connection->getDefaultSchema();

        // Foreign keys first, so that table order and self-references do not matter.
        $foreignKeys = $this->connection->select($this->grammar->compileGetAllForeignKeys(), [$schema]);
        foreach ($foreignKeys as $foreignKey) {
            $foreignKey = array_change_key_case((array) $foreignKey, CASE_LOWER);
            $this->connection->statement($this->grammar->compileDropConstraint(
                $foreignKey['table_schema'],
                $foreignKey['table_name'],
                $foreignKey['constraint_name']
            ));
        }

        $tables = $this->getAllTables();
        foreach ($tables as $table)
        {
            $this->drop($table);
        }
    }

    /**
     * Drop all views from the default schema.
     *
     * @return void
     */
    public function dropAllViews(): void
    {
        $views = $this->connection->select(
            $this->grammar->compileGetAllViews(),
            [$this->connection->getDefaultSchema()]
        );

        foreach ($views as $view) {
            $this->connection->statement($this->grammar->compileDropView($this->firstColumn($view)));
        }
    }

    /**
     * Read the only column of a catalog row.
     *
     * Db2 for i names an unaliased expression `00001`, and PDO::ATTR_CASE may change the case of an alias,
     * so the value is taken by position rather than by name.
     *
     * @param  object|array  $row
     * @return string
     */
    private function firstColumn(object|array $row): string
    {
        $values = array_values((array) $row);

        return (string) $values[0];
    }
}
