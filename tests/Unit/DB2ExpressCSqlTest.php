<?php

namespace Tests\Unit;

use Easi\DB2\Database\DB2Connection;
use Easi\DB2\Database\Schema\Blueprint;
use LogicException;
use Tests\Unit\Helpers\FakePDO;

function expressCTestConnection(string $driver = 'db2_expressc_odbc'): DB2Connection
{
    $connection = new DB2Connection(new FakePDO(), 'TESTDB', '', [
        'driver' => $driver,
        'schema' => 'test',
    ]);

    $connection->useDefaultSchemaGrammar();

    return $connection;
}

it('truncates LUW tables with immediate', function () {
    $connection = expressCTestConnection();

    expect($connection->getQueryGrammar()->compileTruncate($connection->table('products')))
        ->toBe(['truncate table products immediate' => []]);
});

it('keeps the plain truncate on IBM i', function () {
    foreach (['db2_ibmi_odbc', 'db2_ibmi_ibm'] as $driver) {
        $connection = expressCTestConnection($driver);

        expect($connection->getQueryGrammar()->compileTruncate($connection->table('products')))
            ->toBe(['truncate table products' => []]);
    }
});

it('compiles a stored generated column on LUW', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'order_lines', function (Blueprint $table) {
        $table->create();
        $table->integer('total')->storedAs('price * quantity');
    });

    expect($blueprint->toSql()[0])->toContain('generated always as (price * quantity)');
});

it('refuses a virtual generated column on LUW', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'order_lines', function (Blueprint $table) {
        $table->create();
        $table->integer('total')->virtualAs('price * quantity');
    });

    $blueprint->toSql();
})->throws(LogicException::class, 'Db2 LUW has no virtual generated columns, use storedAs()');

it('adds a not null column without default through a dropped system default on LUW', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'customers', function (Blueprint $table) {
        $table->string('sku');
    });

    expect($blueprint->toSql())->toBe([
        'alter table customers add column sku varchar(255) not null with default',
        'alter table customers alter column sku drop default',
    ]);
});

it('adds a nullable, defaulted or generated column on LUW as it is', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'customers', function (Blueprint $table) {
        $table->string('note')->nullable();
        $table->integer('rank')->default(0);
        $table->integer('total')->storedAs('rank * 2');
    });

    expect($blueprint->toSql())->toBe([
        'alter table customers add column note varchar(255)',
        'alter table customers add column rank int not null default 0',
        'alter table customers add column total int not null generated always as (rank * 2)',
    ]);
});

it('keeps the plain not null column addition on IBM i', function () {
    $connection = expressCTestConnection('db2_ibmi_odbc');

    $blueprint = new Blueprint($connection, 'customers', function (Blueprint $table) {
        $table->string('sku');
    });

    expect($blueprint->toSql())->toBe(['alter table customers add column sku varchar(255) not null']);
});

it('adds an identity column on LUW without a default', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'customers', function (Blueprint $table) {
        $table->increments('id');
    });

    expect($blueprint->toSql())->toHaveCount(1)
        ->and($blueprint->toSql()[0])->not->toContain('with default');
});

it('adds a not null timestamp on LUW with the default its type brings', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'customers', function (Blueprint $table) {
        $table->timestamp('valid_from');
        $table->date('born_on');
    });

    expect($blueprint->toSql())->toBe([
        'alter table customers add column valid_from timestamp(0) default current_timestamp not null',
        'alter table customers add column born_on date default current_date not null',
    ]);
});

it('gives a LUW timestamp the precision of the blueprint', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'orders', function (Blueprint $table) {
        $table->create();
        $table->timestamp('placed_at');
        $table->dateTime('shipped_at')->nullable();
        $table->timestamp('paid_at', 6)->nullable();
        $table->softDeletes();
    });

    expect($blueprint->toSql()[0])->toBe(
        'create table orders (placed_at timestamp(0) default current_timestamp not null, shipped_at timestamp(0), '
        . 'paid_at timestamp(6), deleted_at timestamp(0))'
    );
});

it('keeps the timestamp of the server default precision on LUW when the blueprint sets none', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'orders', function (Blueprint $table) {
        $table->create();
        $table->addColumn('timestamp', 'placed_at', ['precision' => null])->nullable();
    });

    expect($blueprint->toSql()[0])->toBe('create table orders (placed_at timestamp)');
});

it('keeps the plain timestamp on IBM i', function () {
    $connection = expressCTestConnection('db2_ibmi_odbc');

    $blueprint = new Blueprint($connection, 'orders', function (Blueprint $table) {
        $table->create();
        $table->timestamp('placed_at')->nullable();
    });

    expect($blueprint->toSql()[0])->toContain('placed_at timestamp)');
});

it('compiles a unique key over a nullable column as a unique index on LUW', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'products', function (Blueprint $table) {
        $table->create();
        $table->string('sku');
        $table->timestamp('deleted_at')->nullable();
        $table->unique(['sku', 'deleted_at'], 'products_sku_unique');
        $table->unique(['id', 'sku'], 'products_ids_unique');
    });

    expect(array_slice($blueprint->toSql(), 1))->toBe([
        'create unique index products_sku_unique on products(sku, deleted_at) exclude null keys',
        'alter table products add constraint products_ids_unique unique(id, sku)',
    ]);
});

it('lets a LUW unique nullable column take any number of nulls', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'orders', function (Blueprint $table) {
        $table->foreignId('invoice_id')->nullable()->unique();
    });

    expect($blueprint->toSql()[1])->toBe('create unique index orders_invoice_id_unique on orders(invoice_id) exclude null keys');
});

it('drops a LUW unique key whether it is a constraint or an index', function () {
    $connection = expressCTestConnection();

    $blueprint = new Blueprint($connection, 'products', function (Blueprint $table) {
        $table->dropUnique('products_sku_unique');
    });

    expect($blueprint->toSql())->toBe([
        "begin if exists (select 1 from syscat.tabconst where tabschema = current schema and tabname = 'PRODUCTS' "
        . "and constname = 'PRODUCTS_SKU_UNIQUE') then execute immediate 'alter table products drop unique products_sku_unique'; "
        . "else execute immediate 'drop index products_sku_unique'; end if; end",
    ]);
});

it('keeps the unique constraint on IBM i', function () {
    $connection = expressCTestConnection('db2_ibmi_odbc');

    $blueprint = new Blueprint($connection, 'products', function (Blueprint $table) {
        $table->unique(['sku', 'deleted_at'], 'products_sku_unique');
    });

    expect($blueprint->toSql())->toBe(['alter table products add constraint products_sku_unique unique(sku, deleted_at)']);
});
