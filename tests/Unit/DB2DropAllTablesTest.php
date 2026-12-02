<?php

namespace Tests\Unit;

use Easi\DB2\Database\DB2Connection;
use LogicException;
use Tests\Unit\Helpers\FakePDO;

function makeSchemaConnection(FakePDO $pdo, string $driver = 'db2_ibmi_odbc'): DB2Connection
{
    return new DB2Connection($pdo, 'TESTDB', '', ['driver' => $driver, 'schema' => 'test']);
}

function fakeCatalog(): FakePDO
{
    $pdo = new FakePDO();
    $pdo->resultsByQuery = [
        'qsys2.syscst' => [
            (object) ['constraint_schema' => 'TEST', 'constraint_name' => 'orders_customer_fk', 'table_schema' => 'TEST', 'table_name' => 'orders'],
            (object) ['constraint_schema' => 'TEST', 'constraint_name' => 'products_parent_fk', 'table_schema' => 'TEST', 'table_name' => 'products'],
        ],
        "table_type in ('T', 'P')" => [
            (object) ['00001' => 'TEST.orders'],
            (object) ['00001' => 'TEST.customers'],
            (object) ['00001' => 'TEST.products'],
        ],
        "table_type = 'V'" => [
            (object) ['00001' => 'TEST.order_lines'],
            (object) ['00001' => 'TEST.product_stock'],
        ],
    ];

    return $pdo;
}

/** @return list<string> */
function executedStatements(FakePDO $pdo): array
{
    return array_values(array_filter(
        $pdo->preparedQueries,
        fn (string $sql): bool => str_starts_with($sql, 'alter table') || str_starts_with($sql, 'drop '),
    ));
}

it('drops foreign keys before any table', function () {
    $pdo = fakeCatalog();
    makeSchemaConnection($pdo)->getSchemaBuilder()->dropAllTables();

    $statements = executedStatements($pdo);

    expect($statements)->toHaveCount(5)
        ->and($statements[0])->toBe('alter table TEST.orders drop constraint orders_customer_fk')
        ->and($statements[1])->toBe('alter table TEST.products drop constraint products_parent_fk')
        ->and(array_slice($statements, 2))->each->toStartWith('drop table');
});

it('does not drop a view as a table', function () {
    $pdo = fakeCatalog();
    makeSchemaConnection($pdo)->getSchemaBuilder()->dropAllTables();

    $dropped = implode("\n", executedStatements($pdo));

    expect($dropped)->not->toContain('order_lines')
        ->and($dropped)->not->toContain('product_stock');

    $tableQuery = collect($pdo->preparedQueries)->first(fn (string $sql): bool => str_contains($sql, 'qsys2.systables'));
    expect($tableQuery)->toContain("'T'")->toContain("'P'")->not->toContain("'V'");
});

it('drops every view of the schema', function () {
    $pdo = fakeCatalog();
    makeSchemaConnection($pdo)->getSchemaBuilder()->dropAllViews();

    expect(executedStatements($pdo))->toBe([
        'drop view TEST.order_lines',
        'drop view TEST.product_stock',
    ]);
});

it('reads the catalog of the default schema only', function () {
    $pdo = fakeCatalog();
    makeSchemaConnection($pdo)->getSchemaBuilder()->dropAllTables();
    makeSchemaConnection($pdo)->getSchemaBuilder()->dropAllViews();

    $catalogReads = array_filter($pdo->bound, fn (array $entry): bool => str_contains($entry[0], 'qsys2.'));

    expect($catalogReads)->not->toBeEmpty();
    foreach ($catalogReads as [, $values]) {
        expect($values)->toBe(['TEST']);
    }
});

it('reads the catalog whatever case PDO gives the column names', function () {
    $pdo = new FakePDO();
    $pdo->resultsByQuery = [
        'qsys2.syscst' => [
            (object) ['CONSTRAINT_SCHEMA' => 'TEST', 'CONSTRAINT_NAME' => 'orders_customer_fk', 'TABLE_SCHEMA' => 'TEST', 'TABLE_NAME' => 'orders'],
        ],
        "table_type in ('T', 'P')" => [
            (object) ['TABLE_NAME' => 'TEST.orders'],
        ],
        "table_type = 'V'" => [
            (object) ['VIEW_NAME' => 'TEST.order_lines'],
        ],
    ];

    $schema = makeSchemaConnection($pdo)->getSchemaBuilder();
    $schema->dropAllTables();
    $schema->dropAllViews();

    expect(executedStatements($pdo))->toBe([
        'alter table TEST.orders drop constraint orders_customer_fk',
        'drop table TEST.orders',
        'drop view TEST.order_lines',
    ]);
});

it('leaves the Db2 for i catalog views and system tables of the schema alone', function () {
    $pdo = fakeCatalog();
    $schema = makeSchemaConnection($pdo)->getSchemaBuilder();
    $schema->dropAllTables();
    $schema->dropAllViews();

    $tableQuery = collect($pdo->preparedQueries)->first(fn (string $sql): bool => str_contains($sql, "table_type in ('T', 'P')"));
    $viewQuery = collect($pdo->preparedQueries)->first(fn (string $sql): bool => str_contains($sql, "table_type = 'V'"));

    expect($tableQuery)->toContain("system_table = 'N'")
        ->and($viewQuery)->toContain('qsys2.systables')
        ->and($viewQuery)->toContain("system_table = 'N'")
        ->and($viewQuery)->not->toContain('qsys2.sysviews');
});

it('reads the Db2 for i catalog on both IBM i drivers', function (string $driver) {
    $pdo = fakeCatalog();
    $schema = makeSchemaConnection($pdo, $driver)->getSchemaBuilder();
    $schema->dropAllTables();
    $schema->dropAllViews();

    expect(executedStatements($pdo))->toHaveCount(7)
        ->and(executedStatements($pdo)[0])->toBe('alter table TEST.orders drop constraint orders_customer_fk');
})->with(['db2_ibmi_odbc', 'db2_ibmi_ibm']);

it('keeps the information_schema table list and drops no foreign key on z/OS and Db2 LUW', function (string $driver) {
    $pdo = new FakePDO();
    $pdo->resultsByQuery = [
        'information_schema.tables' => [
            (object) ['00001' => 'TEST.orders'],
        ],
    ];

    makeSchemaConnection($pdo, $driver)->getSchemaBuilder()->dropAllTables();

    $tableQuery = collect($pdo->preparedQueries)->first(fn (string $sql): bool => str_contains($sql, 'information_schema.tables'));

    expect($tableQuery)->toContain("table_type = 'BASE TABLE'")
        ->and(implode("\n", $pdo->preparedQueries))->not->toContain('qsys2.')
        ->and(executedStatements($pdo))->toBe(['drop table TEST.orders']);
})->with(['db2_zos_odbc', 'db2_expressc_odbc']);

it('leaves dropAllViews unsupported on z/OS and Db2 LUW', function (string $driver) {
    $pdo = new FakePDO();

    expect(fn () => makeSchemaConnection($pdo, $driver)->getSchemaBuilder()->dropAllViews())
        ->toThrow(LogicException::class, 'This database driver does not support dropping all views.')
        ->and($pdo->preparedQueries)->toBe([]);
})->with(['db2_zos_odbc', 'db2_expressc_odbc']);
