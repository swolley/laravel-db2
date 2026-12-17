<?php

namespace Easi\DB2\Database\Schema;

use Easi\DB2\Database\Schema\Grammars\DB2ExpressCGrammar;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Fluent;
use LogicException;

/**
 * Class Blueprint
 *
 * @package Easi\DB2\Database\Schema
 */
class Blueprint extends \Illuminate\Database\Schema\Blueprint
{
    /**
     * The system name (short name) for the table, if one was specified.
     */
    public ?string $systemName = null;


    /**
     * The sequence number of reply list entries, once one has been reserved.
     *
     * @var int|null
     */
    private ?int $replyListSequenceNumber = null;

    /**
     * Get the sequence number of reply list entries.
     *
     * @return int
     *
     * @throws \LogicException when no sequence number has been reserved yet.
     */
    public function getReplyListSequenceNumber(): int
    {
        if ($this->replyListSequenceNumber === null) {
            throw new LogicException(
                'No reply list sequence number has been reserved; addReplyListEntry must be compiled first.'
            );
        }

        return $this->replyListSequenceNumber;
    }

    /**
     * Set the sequence number of reply list entries.
     *
     * @param int $replyListSequenceNumber
     * @return int
     */
    public function setReplyListSequenceNumber(int $replyListSequenceNumber): int
    {
        return $this->replyListSequenceNumber = $replyListSequenceNumber;
    }

    /**
     * Execute the blueprint against the database.
     *
     * On Db2 LUW an ON DELETE SET NULL foreign key that the server refuses with SQLSTATE 42915 (see
     * DB2ExpressCGrammar::isRefusedDeleteRule()) is created again in its emulated form, a key that is not
     * enforced plus triggers (see DB2ExpressCGrammar::compileSetNullEmulation()). The server decides: a key it
     * accepts stays a real one. Every other statement, and every other platform, runs as in Laravel.
     *
     * @return void
     */
    public function build(): void
    {
        if (! $this->grammar instanceof DB2ExpressCGrammar) {
            parent::build();

            return;
        }

        $statements = $this->toSql();
        $setNullForeignKeys = [];

        foreach ($this->commands as $command) {
            if (! $command->shouldBeSkipped && $this->grammar->isSetNullForeign($command)) {
                $setNullForeignKeys[$this->grammar->compileForeign($this, $command)] = $command;
            }
        }

        foreach ($statements as $statement) {
            try {
                $this->connection->statement($statement);
            } catch (QueryException $exception) {
                if (! isset($setNullForeignKeys[$statement]) || ! $this->grammar->isRefusedDeleteRule($exception)) {
                    throw $exception;
                }

                foreach ($this->grammar->compileSetNullEmulation($this, $setNullForeignKeys[$statement]) as $emulation) {
                    $this->connection->statement($emulation);
                }
            }
        }
    }

    /**
     * Get the raw SQL statements for the blueprint.
     *
     * @return array
     */
    public function toSql(): array
    {
        if ($this->connection->getConfig('allow_destructive_ddl_with_reply_list')) {
            $this->addReplyListEntryCommands($this->connection);
        }

        return parent::toSql();
    }

    /**
     * Add the commands that are necessary to DROP and Rename statements on IBMi.
     *
     * @param Connection $connection
     * @return void
     */
    protected function addReplyListEntryCommands(Connection $connection): void
    {
        $hasDropOrRename = false;

        foreach ($this->getCommands() as $command) {
            if (in_array($command->get('name'), ['dropColumn', 'renameColumn'], true)) {
                $hasDropOrRename = true;
                break;
            }
        }

        if ($hasDropOrRename) {
            array_unshift(
                $this->commands,
                $this->createCommand('addReplyListEntry'),
                $this->createCommand('changeJob')
            );

            $this->commands[] = $this->createCommand('removeReplyListEntry');
        }
    }

    /**
     * Specify a system name for the table.
     *
     * @param string $systemName
     */
    public function forSystemName(string $systemName): void
    {
        $this->systemName = $systemName;
    }

    /**
     * Specify a label for the table.
     *
     * @param string $label
     *
     * @return Fluent
     */
    public function label(string $label): Fluent
    {
        return $this->addCommand('label', compact('label'));
    }

    /**
     * Add a new column to the blueprint.
     *
     * @param  string $type
     * @param  string $name
     * @param  array $parameters
     *
     * @return \Illuminate\Database\Schema\ColumnDefinition
     */
    public function addColumn($type, $name, array $parameters = []): \Illuminate\Database\Schema\ColumnDefinition
    {
        return $this->addColumnDefinition(new ColumnDefinition(
            array_merge(compact('type', 'name'), $parameters)
        ));
    }

    /**
     * Add a new index command to the blueprint.
     *
     *
     * @param string $type
     * @param array|string $columns
     * @param string $index
     * @param null $algorithm
     * @param null $operatorClass
     * @return Fluent
     */
    protected function indexCommand($type, $columns, $index, $algorithm = null, $operatorClass = null): Fluent
    {
        $columns = (array) $columns;

        switch ($type) {
            case 'index':
                $indexSystem = false;
                if (is_null($index)) {
                    $index = $this->createIndexName($type, $columns);
                }

                return $this->addCommand($type, compact('index', 'indexSystem', 'columns'));
            default:
                break;
        }

        // If no name was specified for this index, we will create one using a basic
        // convention of the table name, followed by the columns, followed by an
        // index type, such as primary or index, which makes the index unique.
        if (is_null($index)) {
            $index = $this->createIndexName($type, $columns);
        }

        return $this->addCommand($type, compact('index', 'columns'));
    }

    /**
     * Create a new boolean column on the table.
     *
     * @param  string $column
     *
     * @return Fluent
     */
    public function boolean($column): Fluent
    {
        $prefix = $this->table;
        // Aucune utilité d'avoir le nom du schéma dans le préfixe de la contrainte check pour le type booléen
        $schemaTable = explode(".", $this->table);

        if (count($schemaTable) > 1) {
            $prefix = $schemaTable[1];
        }

        return $this->addColumn('boolean', $column, ['prefix' => $prefix]);
    }

    /**
     * Create a new numeric column on the table.
     *
     * @param string $column
     * @param int $total
     * @param int $places
     *
     * @return Fluent
     */
    public function numeric(string $column, int $total = 8, int $places = 2): Fluent
    {
        return $this->addColumn('numeric', $column, compact('total', 'places'));
    }

    public function synchro($index, $masterizable = false): void
    {

        $this->string('id_sync', 20)
             ->index($index);
        $this->string('hashcode', 32);

        if (true === $masterizable) {
            $this->boolean('data_master')
                 ->default(true);
        }
    }

    /**
     * @param string $index
     */
    public function dropSynchro(string $index): void
    {
        $this->dropColumn('id_sync', 'hashcode');
        $this->dropIndex($index);
    }
}
