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
        $sql = $this->isIbmi() ? $this->grammar->compileGetAllIbmiTables() : $this->grammar->compileGetAllTables();
        $list = $this->connection->select($sql, [$this->catalogSchema()]);
        return array_map(fn ($tableObject): string => $this->firstColumn($tableObject), $list);
    }

    /**
     * Drop all tables from the database.
     *
     * On Db2 for i and Db2 LUW the foreign keys are dropped first, so that table order and self-references do not matter.
     * On LUW the triggers of the schema go before the tables too, since a table drop leaves them inoperative in the catalog.
     * The other platforms keep the plain table loop.
     *
     * @return void
     *
     * @throws LogicException
     */
    public function dropAllTables(): void
    {
        if ($this->isIbmi()) {
            $this->dropAllIbmiForeignKeys();
        }

        if ($this->isLuw()) {
            $this->dropAllLuwForeignKeys();
            $this->dropAllLuwTriggers();
        }

        $tables = $this->getAllTables();
        foreach ($tables as $table)
        {
            $this->drop($table);
        }
    }

    /**
     * Drop every foreign key of the default schema, reading the Db2 for i catalog.
     *
     * @return void
     */
    private function dropAllIbmiForeignKeys(): void
    {
        $foreignKeys = $this->connection->select(
            $this->grammar->compileGetAllIbmiForeignKeys(),
            [$this->connection->getDefaultSchema()]
        );

        foreach ($foreignKeys as $foreignKey) {
            $foreignKey = array_change_key_case((array) $foreignKey, CASE_LOWER);
            $this->connection->statement($this->grammar->compileDropConstraint(
                $foreignKey['table_schema'],
                $foreignKey['table_name'],
                $foreignKey['constraint_name']
            ));
        }
    }

    /**
     * Drop every foreign key of the default schema, reading SYSCAT.
     *
     * @return void
     */
    private function dropAllLuwForeignKeys(): void
    {
        $foreignKeys = $this->connection->select($this->grammar->compileGetAllLuwForeignKeys(), [$this->catalogSchema()]);

        foreach ($foreignKeys as $foreignKey) {
            $foreignKey = array_change_key_case((array) $foreignKey, CASE_LOWER);
            $this->connection->statement($this->grammar->compileDropConstraint(
                $foreignKey['table_schema'],
                $foreignKey['table_name'],
                $foreignKey['constraint_name']
            ));
        }
    }

    /**
     * Drop every trigger of the default schema, valid or not, reading SYSCAT.
     *
     * @return void
     */
    private function dropAllLuwTriggers(): void
    {
        $triggers = $this->connection->select($this->grammar->compileGetAllLuwTriggers(), [$this->catalogSchema()]);

        foreach ($triggers as $trigger) {
            $trigger = array_change_key_case((array) $trigger, CASE_LOWER);
            $this->connection->statement($this->grammar->compileDropTrigger(
                $trigger['trigger_schema'],
                $trigger['trigger_name']
            ));
        }
    }

    /**
     * Drop all views from the default schema.
     *
     * Supported on Db2 for i and Db2 LUW; the other platforms keep Laravel's LogicException.
     *
     * @return void
     *
     * @throws LogicException
     */
    public function dropAllViews(): void
    {
        if (! $this->isIbmi() && ! $this->isLuw()) {
            parent::dropAllViews();

            return;
        }

        $views = $this->connection->select(
            $this->isLuw() ? $this->grammar->compileGetAllLuwViews() : $this->grammar->compileGetAllIbmiViews(),
            [$this->catalogSchema()]
        );

        foreach ($views as $view) {
            $this->connection->statement($this->grammar->compileDropView($this->firstColumn($view)));
        }
    }

    /**
     * Tell whether the connection reaches Db2 for i, whose QSYS2 catalog the drop queries read.
     *
     * @return bool
     */
    private function isIbmi(): bool
    {
        return in_array($this->connection->getConfig('driver'), ['db2_ibmi_odbc', 'db2_ibmi_ibm'], true);
    }

    /**
     * Tell whether the connection reaches Db2 LUW, whose SYSCAT catalog the drop queries read.
     *
     * @return bool
     */
    private function isLuw(): bool
    {
        return $this->connection->getConfig('driver') === 'db2_expressc_odbc';
    }

    /**
     * Get the schema to bind to a catalog query. Db2 LUW stores catalog names upper-case.
     *
     * @return string
     */
    private function catalogSchema(): string
    {
        $schema = $this->connection->getDefaultSchema();

        return $this->isLuw() ? strtoupper($schema) : $schema;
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
