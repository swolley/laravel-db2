<?php

namespace Easi\DB2\Database\Schema\Grammars;

class DB2ExpressCGrammar extends DB2Grammar
{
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
}
