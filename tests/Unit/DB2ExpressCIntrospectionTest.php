<?php

namespace Tests\Unit;

use Easi\DB2\Database\DB2Connection;
use Tests\Unit\Helpers\FakePDO;

function luwConnection(): DB2Connection
{
    $connection = new DB2Connection(new FakePDO(), 'TESTDB', '', ['driver' => 'db2_expressc_odbc', 'schema' => 'shop']);
    $connection->getSchemaBuilder();

    return $connection;
}

function luwGrammar(): object
{
    return luwConnection()->getSchemaGrammar();
}

describe('Db2 LUW catalog queries', function () {
    it('checks a table exists in SYSCAT.TABLES, base tables only', function () {
        $sql = strtolower(luwGrammar()->compileTableExists('shop', 'products'));

        expect($sql)->toContain('from syscat.tables')
            ->and($sql)->toContain("type = 't'")
            ->and($sql)->toContain("tabname = 'products'")
            ->and($sql)->not->toContain('qsys2.')->and($sql)->not->toContain('syspublic.');
    });

    it('checks a column exists in SYSCAT.COLUMNS', function () {
        $sql = strtolower(luwGrammar()->compileColumnExists());

        expect($sql)->toContain('syscat.columns')
            ->and($sql)->toContain('tabschema = ?')
            ->and($sql)->toContain('tabname = ?')
            ->and($sql)->not->toContain('qsys2.')->and($sql)->not->toContain('syspublic.');
    });

    it('lists schemas from SYSCAT.SCHEMATA', function () {
        $sql = strtolower(luwGrammar()->compileSchemas());

        expect($sql)->toContain('syscat.schemata')
            ->and($sql)->not->toContain('qsys2.')->and($sql)->not->toContain('syspublic.');
    });

    it('lists base tables from SYSCAT.TABLES', function () {
        $sql = strtolower(luwGrammar()->compileTables(null));

        expect($sql)->toContain('syscat.tables')->and($sql)->toContain("type = 't'")
            ->and($sql)->not->toContain('qsys2.')->and($sql)->not->toContain('syspublic.');
    });

    it('lists views from SYSCAT.VIEWS', function () {
        $sql = strtolower(luwGrammar()->compileViews('shop'));

        expect($sql)->toContain('syscat.views')->and($sql)->toContain('"definition"')
            ->and($sql)->not->toContain('qsys2.')->and($sql)->not->toContain('syspublic.');
    });

    it('reads columns from SYSCAT.COLUMNS in ordinal order', function () {
        $sql = strtolower(luwGrammar()->compileColumns('shop', 'products'));

        expect($sql)->toContain('syscat.columns')->and($sql)->toContain('order by colno')
            ->and($sql)->not->toContain('qsys2.')->and($sql)->not->toContain('syspublic.');
    });

    it('reads indexes from SYSCAT.INDEXES with SYSCAT.INDEXCOLUSE', function () {
        $sql = strtolower(luwGrammar()->compileIndexes('shop', 'products'));

        expect($sql)->toContain('syscat.indexes')->and($sql)->toContain('syscat.indexcoluse')
            ->and($sql)->not->toContain('qsys2.')->and($sql)->not->toContain('syspublic.');
    });

    it('reads foreign keys from SYSCAT.REFERENCES with SYSCAT.KEYCOLUSE', function () {
        $sql = strtolower(luwGrammar()->compileForeignKeys('shop', 'order_lines'));

        expect($sql)->toContain('syscat.references')->and($sql)->toContain('syscat.keycoluse')
            ->and($sql)->not->toContain('qsys2.')->and($sql)->not->toContain('syspublic.');
    });

    it('upper-cases the configured schema in every catalog query', function () {
        $grammar = luwGrammar();

        foreach ([
            $grammar->compileSchemas(),
            $grammar->compileTables(null),
            $grammar->compileViews(null),
            $grammar->compileColumns(null, 'products'),
            $grammar->compileIndexes(null, 'products'),
            $grammar->compileForeignKeys(null, 'order_lines'),
            $grammar->compileTableExists(null, 'products'),
        ] as $sql) {
            expect($sql)->toContain("'SHOP'");
        }
    });

    it('maps LUW rule codes to the words Laravel expects', function () {
        $sql = strtolower(luwGrammar()->compileForeignKeys('shop', 'order_lines'));

        expect($sql)->toContain("when 'c' then 'cascade'")
            ->and($sql)->toContain("when 'n' then 'set null'")
            ->and($sql)->toContain("when 'r' then 'restrict'")
            ->and($sql)->toContain("when 'a' then 'no action'");
    });

    it('processes LUW columns into the standard shape', function () {
        $columns = luwConnection()->getPostProcessor()->processColumns([
            (object) [
                'name' => 'ID', 'type_name' => 'INTEGER', 'length' => 4, 'numeric_scale' => 0,
                'is_nullable' => 'N', 'column_default' => null, 'has_default' => 'N',
                'is_identity' => 'YES', 'comment' => null,
            ],
            (object) [
                'name' => 'PRICE', 'type_name' => 'DECIMAL', 'length' => 9, 'numeric_scale' => 2,
                'is_nullable' => 'Y', 'column_default' => '0', 'has_default' => 'Y',
                'is_identity' => 'NO', 'comment' => 'Unit price',
            ],
        ]);

        expect($columns[0]['nullable'])->toBeFalse()
            ->and($columns[0]['default'])->toBeNull()
            ->and($columns[0]['auto_increment'])->toBeTrue()
            ->and($columns[1]['nullable'])->toBeTrue()
            ->and($columns[1]['default'])->toBe('0')
            ->and($columns[1]['auto_increment'])->toBeFalse()
            ->and($columns[1]['type'])->toBe('decimal(9,2)');
    });
});
