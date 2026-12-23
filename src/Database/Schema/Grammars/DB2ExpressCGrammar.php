<?php

namespace Easi\DB2\Database\Schema\Grammars;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Fluent;
use LogicException;

/**
 * Schema grammar for Db2 for Linux, UNIX and Windows (LUW).
 *
 * The introspection queries read the SYSCAT catalog views and return the same column
 * aliases and value forms as the Db2 for i queries of the parent grammar, so the
 * processor needs no LUW branch. LUW keeps one-letter codes (NULLS Y/N, IDENTITY Y/N,
 * UNIQUERULE P/U/D, DELETERULE A/C/N/R), translated here with CASE.
 *
 * Nullable text columns (REMARKS, DEFAULT) are wrapped in coalesce(): through unixODBC the
 * public driver's libdb2.so (built without ODBC64) returns a corrupt length for a NULL
 * varchar, and the processor reads an empty string back as "no value". The pdo_odbc
 * ibm-db2 build the README recommends does not need it.
 */
class DB2ExpressCGrammar extends DB2Grammar
{
    /**
     * The SQLSTATE the triggers of an emulated SET NULL foreign key raise for a key with no parent row.
     *
     * Db2 refuses SIGNAL with the 23503 of an enforced key (SQL0435N); 7F503 lies in a class left to applications.
     */
    public const SET_NULL_EMULATION_SQLSTATE = '7F503';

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
            'select count(*) as "exists" from syscat.tables where tabschema = %s and tabname = %s'
            . " and type = 'T'",
            $this->quoteString(strtoupper($schema ?? $this->connection->getDefaultSchema())),
            $this->quoteString(strtoupper($table))
        );
    }

    /**
     * Compile the query to determine the list of columns.
     *
     * @return string
     */
    public function compileColumnExists(): string
    {
        return 'select colname as column_name from syscat.columns where tabschema = ? and tabname = ? order by colno';
    }

    /**
     * Compile the query to determine the schemas.
     *
     * @return string
     */
    public function compileSchemas(): string
    {
        return sprintf(
            'select schemaname as "name", case when schemaname = %s then 1 else 0 end as "default" '
            . 'from syscat.schemata order by schemaname',
            $this->quoteString(strtoupper($this->connection->getDefaultSchema()))
        );
    }

    /**
     * Compile the query to determine the base tables.
     *
     * @param  string|string[]|null  $schema
     * @return string
     */
    public function compileTables($schema): string
    {
        return 'select tabname as "name", tabschema as "schema", coalesce(remarks, \'\') as "comment" '
            . 'from syscat.tables where ' . $this->compileCatalogSchemaClause($schema, 'tabschema')
            . " and type = 'T' order by tabschema, tabname";
    }

    /**
     * Compile the query to determine the views.
     *
     * @param  string|string[]|null  $schema
     * @return string
     */
    public function compileViews($schema): string
    {
        return 'select viewname as "name", viewschema as "schema", text as "definition" '
            . 'from syscat.views where ' . $this->compileCatalogSchemaClause($schema, 'viewschema')
            . ' order by viewschema, viewname';
    }

    /**
     * Compile the query to determine the columns of a table.
     *
     * LUW reports CHAR as CHARACTER, mapped back to the short name the processor expects.
     *
     * @param  string|null  $schema
     * @param  string  $table
     * @return string
     */
    public function compileColumns($schema, $table): string
    {
        return sprintf(
            "select colname as \"name\", case typename when 'CHARACTER' then 'CHAR' else typename end as \"type_name\", "
            . 'length as "length", scale as "numeric_scale", nulls as "is_nullable", '
            . "coalesce(default, '') as \"column_default\", "
            . "case when default is not null then 'Y' else 'N' end as \"has_default\", "
            . "case identity when 'Y' then 'YES' else 'NO' end as \"is_identity\", coalesce(remarks, '') as \"comment\" "
            . 'from syscat.columns where %s and tabname = %s order by colno',
            $this->compileCatalogSchemaClause($schema, 'tabschema'),
            $this->quoteString(strtoupper($table))
        );
    }

    /**
     * Compile the query to determine the indexes of a table.
     *
     * Each row is one key column. LUW backs primary keys and unique constraints with an index,
     * so SYSCAT.INDEXES alone covers them: "kind" is P for the primary key index and I otherwise,
     * "is_unique" is U for a unique index and D when duplicates are allowed. INCLUDE columns
     * (COLORDER I) are not part of the key and are skipped.
     *
     * @param  string|null  $schema
     * @param  string  $table
     * @return string
     */
    public function compileIndexes($schema, $table): string
    {
        return sprintf(
            'select i.indname as "name", k.colname as "column_name", k.colseq as "ordinal_position", '
            . "case i.uniquerule when 'P' then 'P' else 'I' end as \"kind\", "
            . "case when i.uniquerule in ('P', 'U') then 'U' else 'D' end as \"is_unique\" "
            . 'from syscat.indexes i join syscat.indexcoluse k on k.indschema = i.indschema and k.indname = i.indname '
            . "where %s and i.tabname = %s and k.colorder <> 'I' "
            . 'order by i.indname, k.colseq',
            $this->compileCatalogSchemaClause($schema, 'i.tabschema'),
            $this->quoteString(strtoupper($table))
        );
    }

    /**
     * Compile the query to determine the foreign keys of a table.
     *
     * The referencing columns come from SYSCAT.KEYCOLUSE; the referenced columns from the
     * columns of the parent key constraint named by SYSCAT.REFERENCES.REFKEYNAME, matched by position.
     *
     * @param  string|null  $schema
     * @param  string  $table
     * @return string
     */
    public function compileForeignKeys($schema, $table): string
    {
        return sprintf(
            'select r.constname as "name", fk.colname as "column_name", fk.colseq as "ordinal_position", '
            . 'r.reftabschema as "foreign_schema", r.reftabname as "foreign_table", pk.colname as "foreign_column", '
            . "case r.updaterule when 'A' then 'NO ACTION' when 'R' then 'RESTRICT' else 'NO ACTION' end as \"update_rule\", "
            . "case r.deleterule when 'C' then 'CASCADE' when 'N' then 'SET NULL' when 'R' then 'RESTRICT' when 'A' then 'NO ACTION' else 'NO ACTION' end as \"delete_rule\" "
            . 'from syscat.references r '
            . 'join syscat.keycoluse fk on fk.constname = r.constname and fk.tabschema = r.tabschema and fk.tabname = r.tabname '
            . 'join syscat.keycoluse pk on pk.constname = r.refkeyname and pk.tabschema = r.reftabschema '
            . 'and pk.tabname = r.reftabname and pk.colseq = fk.colseq '
            . 'where %s and r.tabname = %s '
            . 'order by r.constname, fk.colseq',
            $this->compileCatalogSchemaClause($schema, 'r.tabschema'),
            $this->quoteString(strtoupper($table))
        );
    }

    /**
     * Compile the SQL needed to retrieve all base table names of a Db2 LUW schema.
     *
     * Reads SYSCAT.TABLES, since LUW has no information_schema. One binding: the schema, upper-case.
     *
     * @return string
     */
    public function compileGetAllTables(): string
    {
        return 'select rtrim(tabschema) || \'.\' || rtrim(tabname)
                from syscat.tables
                where tabschema = ? and type = \'T\'';
    }

    /**
     * Compile the SQL needed to retrieve all view names of a Db2 LUW schema.
     *
     * One binding: the schema, upper-case.
     *
     * @return string
     */
    public function compileGetAllLuwViews(): string
    {
        return 'select rtrim(tabschema) || \'.\' || rtrim(tabname)
                from syscat.tables
                where tabschema = ? and type = \'V\'';
    }

    /**
     * Compile the SQL needed to retrieve all foreign keys of a Db2 LUW schema.
     *
     * One binding: the schema, upper-case.
     *
     * @return string
     */
    public function compileGetAllLuwForeignKeys(): string
    {
        return 'select rtrim(tabschema) as table_schema,
                       rtrim(tabname) as table_name,
                       rtrim(constname) as constraint_name
                from syscat.references
                where tabschema = ?';
    }

    /**
     * Compile the SQL needed to retrieve all triggers of a Db2 LUW schema.
     *
     * Validity is not filtered: dropping a table leaves its triggers in the catalog as inoperative, and they must go too.
     * One binding: the schema, upper-case.
     *
     * @return string
     */
    public function compileGetAllLuwTriggers(): string
    {
        return 'select rtrim(trigschema) as trigger_schema,
                       rtrim(trigname) as trigger_name
                from syscat.triggers
                where trigschema = ?';
    }

    /**
     * Compile a drop trigger statement.
     *
     * @param string $schema
     * @param string $trigger
     *
     * @return string
     */
    public function compileDropTrigger(string $schema, string $trigger): string
    {
        return 'drop trigger ' . $this->wrapValue($schema) . '.' . $this->wrapValue($trigger);
    }

    /**
     * Compile a unique key command.
     *
     * LUW refuses a unique constraint over a nullable column (SQL0542N), which Db2 for i accepts. When the
     * blueprint declares one of the key columns nullable, the key becomes a unique index, which takes
     * nullable columns. LUW counts nulls as equal values in a unique index; EXCLUDE NULL KEYS leaves out the
     * rows whose key is all null, so a single nullable column takes any number of nulls as on the other
     * servers, while a row with a null beside a value still meets the other rows. Otherwise the key stays
     * a unique constraint, the only form a foreign key can reference on LUW (SQL0573N).
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return string
     */
    public function compileUnique(Blueprint $blueprint, Fluent $command): string
    {
        if (!$this->hasNullableColumn($blueprint, $command->columns)) {
            return parent::compileUnique($blueprint, $command);
        }

        return preg_replace('/^create index /', 'create unique index ', $this->compileIndex($blueprint, $command))
            . ' exclude null keys';
    }

    /**
     * Compile a drop unique key command.
     *
     * The key is a unique constraint or a unique index (see compileUnique()), which LUW drops with different
     * statements. The compound statement looks the name up in SYSCAT.TABCONST and runs the matching one.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return string
     */
    public function compileDropUnique(Blueprint $blueprint, Fluent $command): string
    {
        $table = $this->wrapTable($blueprint);
        $segments = explode('.', $this->connection->getTablePrefix() . $blueprint->getTable());
        $schema = count($segments) > 1 ? $this->quoteString(strtoupper($segments[0])) : 'current schema';
        $index = $command->index;

        return sprintf(
            'begin if exists (select 1 from syscat.tabconst where tabschema = %s and tabname = %s and constname = %s) '
            . 'then execute immediate %s; else execute immediate %s; end if; end',
            $schema,
            $this->quoteString(strtoupper(end($segments))),
            $this->quoteString(strtoupper($index)),
            $this->quoteString("alter table {$table} drop unique {$index}"),
            $this->quoteString($this->compileDropIndex($blueprint, $command))
        );
    }

    /**
     * Tell whether a foreign key command sets the referencing columns to null when the parent row is deleted.
     *
     * @param  Fluent  $command
     * @return bool
     */
    public function isSetNullForeign(Fluent $command): bool
    {
        return $command->name === 'foreign'
            && is_string($command->onDelete)
            && strtolower(trim($command->onDelete)) === 'set null';
    }

    /**
     * Tell whether a query exception is LUW refusing the delete rule of a foreign key.
     *
     * SQLSTATE 42915 is the family of delete-rule conflicts LUW checks and Db2 for i does not: a self-referencing
     * SET NULL on a table another table's delete cascades into (SQL20255N), a SET NULL key closing a delete cycle
     * (SQL20254N), and the like. A key that is not enforced takes part in no delete rule, so each one of them is
     * lifted by the emulation.
     *
     * @param  QueryException  $exception
     * @return bool
     */
    public function isRefusedDeleteRule(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '42915';
    }

    /**
     * Compile the emulation of an ON DELETE SET NULL foreign key that LUW refuses.
     *
     * The key is declared NOT ENFORCED with NO ACTION, so it documents the link and takes part in no delete rule.
     * Three AFTER triggers do the work of the enforced key: after a parent row is deleted, the children that pointed
     * at it are set to null; after a child row is inserted, or its key columns updated, a key with no parent row
     * fails the statement with SQLSTATE {@see self::SET_NULL_EMULATION_SQLSTATE}. AFTER triggers run once the
     * statement has written all its rows, so, as with an enforced key, a statement may insert a parent and its
     * children together, or a row that is its own parent. A BEFORE DELETE trigger may not update another row
     * (SQL0797N), and the AFTER DELETE trigger could not run beside an enforced key, which is checked first.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return list<string>
     */
    public function compileSetNullEmulation(Blueprint $blueprint, Fluent $command): array
    {
        $declared = clone $command;
        $declared->onDelete = 'no action';
        $foreignKey = parent::compileForeign($blueprint, $declared) . ' not enforced';
        $command->index = $declared->index;

        $child = $this->wrapTable($blueprint);
        $parent = $this->wrapTable($command->on);
        $columns = array_map(fn ($column) => $this->wrap($column), (array) $command->columns);
        $references = array_map(fn ($column) => $this->wrap($column), (array) $command->references);
        $names = $this->setNullEmulationTriggerNames($command->index);
        $schema = $this->setNullEmulationTriggerSchema($blueprint);

        $nulls = implode(', ', array_map(fn ($column) => "{$column} = null", $columns));
        $deletedParent = implode(' and ', array_map(
            fn ($column, $reference) => "{$column} = o.{$reference}",
            $columns,
            $references
        ));
        $missingParent = sprintf(
            '%s and not exists (select 1 from %s where %s)',
            implode(' and ', array_map(fn ($column) => "n.{$column} is not null", $columns)),
            $parent,
            implode(' and ', array_map(fn ($column, $reference) => "{$reference} = n.{$column}", $columns, $references))
        );
        $signal = sprintf(
            "signal sqlstate '%s' set message_text = %s",
            self::SET_NULL_EMULATION_SQLSTATE,
            $this->quoteString(substr("Foreign key {$command->index}: no parent row in " . $command->on, 0, 70))
        );

        return [
            $foreignKey,
            "create or replace trigger {$schema}{$names['delete']} after delete on {$parent} referencing old as o for each row "
            . "update {$child} set {$nulls} where {$deletedParent}",
            "create or replace trigger {$schema}{$names['insert']} after insert on {$child} referencing new as n for each row "
            . "when ({$missingParent}) {$signal}",
            "create or replace trigger {$schema}{$names['update']} after update of " . implode(', ', $columns)
            . " on {$child} referencing new as n for each row when ({$missingParent}) {$signal}",
        ];
    }

    /**
     * Get the names of the three triggers that emulate a SET NULL foreign key, derived from the key name.
     *
     * A name that would pass the 128 characters of a Db2 identifier is cut and given a hash of the full key name,
     * so two long keys that share their first characters still get distinct triggers.
     *
     * @param  string  $foreignKey
     * @return array{delete: string, insert: string, update: string}
     */
    public function setNullEmulationTriggerNames(string $foreignKey): array
    {
        $suffixLength = 7;
        $base = $foreignKey;

        if (strlen($base) + $suffixLength > 128) {
            $base = substr($base, 0, 128 - $suffixLength - 9) . '_' . substr(sha1(strtoupper($foreignKey)), 0, 8);
        }

        return [
            'delete' => $base . '_SN_DEL',
            'insert' => $base . '_SN_INS',
            'update' => $base . '_SN_UPD',
        ];
    }

    /**
     * Compile a drop foreign key command.
     *
     * A key that was emulated (see compileSetNullEmulation()) leaves three triggers behind, which a compound
     * statement drops when they exist; for any other key it finds none.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return array<int, string>
     */
    public function compileDropForeign(Blueprint $blueprint, Fluent $command): array
    {
        $dropForeign = parent::compileDropForeign($blueprint, $command);
        $schema = $this->setNullEmulationTriggerSchema($blueprint);
        $catalogSchema = $schema === '' ? 'current schema' : $this->quoteString(strtoupper(rtrim($schema, '.')));
        $drops = '';

        foreach ($this->setNullEmulationTriggerNames($command->index) as $trigger) {
            $drops .= sprintf(
                ' if exists (select 1 from syscat.triggers where trigschema = %s and trigname = %s) then execute immediate %s; end if;',
                $catalogSchema,
                $this->quoteString(strtoupper($trigger)),
                $this->quoteString("drop trigger {$schema}{$trigger}")
            );
        }

        return [$dropForeign, 'begin' . $drops . ' end'];
    }

    /**
     * Get the schema prefix ("schema.") of the emulation triggers: the schema of a qualified table, else none.
     *
     * @param  Blueprint  $blueprint
     * @return string
     */
    protected function setNullEmulationTriggerSchema(Blueprint $blueprint): string
    {
        $segments = explode('.', $this->connection->getTablePrefix() . $blueprint->getTable());

        return count($segments) > 1 ? $segments[0] . '.' : '';
    }

    /**
     * Whether the blueprint declares one of the given columns nullable.
     *
     * @param  Blueprint  $blueprint
     * @param  array<int, string>  $columns
     * @return bool
     */
    protected function hasNullableColumn(Blueprint $blueprint, array $columns): bool
    {
        foreach ($blueprint->getColumns() as $column) {
            if ($column->nullable && in_array($column->name, $columns, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compile a drop column command.
     *
     * On LUW a dropped column leaves the table reorg-pending: until it is reorganised, LUW refuses inserts, deletes,
     * new indexes and most other access to it with SQL0668N reason code 7. A REORG TABLE through SYSPROC.ADMIN_CMD
     * follows the drop, so the table is usable again by the next statement. Consecutive drop column commands of a
     * blueprint (dropColumn() called more than once, dropTimestamps() beside dropSoftDeletes()) share one REORG,
     * after the last of them; a command of another kind after a drop finds the table reorganised.
     *
     * ADMIN_CMD commits the open unit of work before the REORG starts, so a drop column cannot be rolled back with
     * the statements that ran before it, inside a migration transaction or not.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return array<int, string>
     */
    public function compileDropColumn(Blueprint $blueprint, Fluent $command): array
    {
        $statements = (array) parent::compileDropColumn($blueprint, $command);

        if (!$this->nextCommandDropsColumns($blueprint, $command)) {
            $statements[] = $this->compileReorgTable($blueprint);
        }

        return $statements;
    }

    /**
     * Compile the REORG of the blueprint's table through SYSPROC.ADMIN_CMD.
     *
     * The table is named as the other statements of the blueprint name it: a table without a schema is
     * reorganised in the current schema, as it was altered there.
     *
     * @param  Blueprint  $blueprint
     * @return string
     */
    public function compileReorgTable(Blueprint $blueprint): string
    {
        return "CALL SYSPROC.ADMIN_CMD('REORG TABLE " . str_replace("'", "''", $this->wrapTable($blueprint)) . "')";
    }

    /**
     * Whether the blueprint drops columns of the table again before it runs a command of another kind.
     *
     * A dropped index does not end the run: LUW drops an index of a reorg-pending table, so the indexes a
     * rollback drops between its columns share the REORG after the last column.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return bool
     */
    protected function nextCommandDropsColumns(Blueprint $blueprint, Fluent $command): bool
    {
        $commands = $blueprint->getCommands();
        $position = array_search($command, $commands, true);

        if ($position === false) {
            return false;
        }

        foreach (array_slice($commands, $position + 1) as $next) {
            if ($next->shouldBeSkipped || (!$next instanceof ColumnDefinition && $next->name === 'dropIndex')) {
                continue;
            }

            return !$next instanceof ColumnDefinition && $next->name === 'dropColumn';
        }

        return false;
    }

    /**
     * Compile an add column command.
     *
     * LUW refuses to add a NOT NULL column without a default (SQL0193N), even to an empty table, where
     * the other servers fill the existing rows with the default of the type. The column is added
     * WITH DEFAULT, which fills the rows the same way, and the default is dropped again so the column
     * ends up as declared. Dropping a default leaves the table usable, with no REORG pending. A column
     * whose type already brings a default (a NOT NULL date, time or timestamp) is added as it is.
     *
     * @param  Blueprint  $blueprint
     * @param  Fluent  $command
     * @return array|string
     */
    public function compileAdd(Blueprint $blueprint, Fluent $command): array|string
    {
        $column = $command->column;

        if ($column->nullable || !is_null($column->default) || $column->autoIncrement
            || !is_null($column->storedAs) || !is_null($column->generated)
            || preg_match('/\bdefault\b/i', $this->getType($column)) === 1) {
            return parent::compileAdd($blueprint, $command);
        }

        $table = $this->wrapTable($blueprint);

        return [
            parent::compileAdd($blueprint, $command) . ' with default',
            'alter table ' . $table . ' alter column ' . $this->wrap($column) . ' drop default',
        ];
    }

    /**
     * Create the column definition for a timestamp type, also used by dateTime().
     *
     * A bare TIMESTAMP is TIMESTAMP(6) on LUW, so a CURRENT TIMESTAMP default stores microseconds while the
     * values Laravel binds stop at the second of the date format: a row written a moment ago compares as later
     * than now() within the same second. The column takes the precision of the blueprint (0 unless asked
     * otherwise), as on the other servers; a blueprint with no precision keeps the server's.
     *
     * @param  Fluent  $column
     * @return string
     */
    protected function typeTimestamp(Fluent $column): string
    {
        $type = is_null($column->precision) ? 'timestamp' : 'timestamp(' . (int) $column->precision . ')';

        return $column->nullable ? $type : $type . ' default current_timestamp';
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
