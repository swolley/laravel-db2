<?php

namespace Tests\Unit;

use Easi\DB2\Database\DB2Connection;
use Easi\DB2\Database\Schema\Blueprint;
use Easi\DB2\Database\Schema\Grammars\DB2ExpressCGrammar;
use Illuminate\Database\QueryException;
use PDOException;
use Tests\Unit\Helpers\FakePDO;

/**
 * A connection over a fake PDO whose statements containing $refusedFor throw the given SQLSTATE.
 *
 * @return array{0: DB2Connection, 1: FakePDO}
 */
function setNullEmulationConnection(
    string $driver = 'db2_expressc_odbc',
    ?string $refusedFor = 'on delete set null',
    string $sqlState = '42915',
    int $nativeCode = -20255
): array {
    $pdo = new FakePDO();

    if ($refusedFor !== null) {
        $exception = new PDOException("SQLSTATE[{$sqlState}]: SQL" . abs($nativeCode) . 'N refused.');
        $exception->errorInfo = [$sqlState, $nativeCode, 'SQL' . abs($nativeCode) . 'N refused.'];
        $pdo->exceptionToThrow = $exception;
        $pdo->throwOnlyFor = $refusedFor;
    }

    $connection = new DB2Connection($pdo, 'TESTDB', '', ['driver' => $driver, 'schema' => 'test']);
    $connection->useDefaultSchemaGrammar();

    return [$connection, $pdo];
}

function customersReferrerBlueprint(DB2Connection $connection): Blueprint
{
    return new Blueprint($connection, 'customers', function (Blueprint $table) {
        $table->foreign('referrer_id', 'customers_referrer_fk')->references('id')->on('customers')->nullOnDelete();
    });
}

it('emulates on LUW a set null foreign key the server refuses with 42915', function () {
    [$connection, $pdo] = setNullEmulationConnection();

    customersReferrerBlueprint($connection)->build();

    expect($pdo->preparedQueries)->toBe([
        'alter table customers add constraint customers_referrer_fk foreign key (referrer_id) references customers (id) on delete set null',
        'alter table customers add constraint customers_referrer_fk foreign key (referrer_id) references customers (id) on delete no action not enforced',
        'create or replace trigger customers_referrer_fk_SN_DEL after delete on customers referencing old as o for each row '
        . 'update customers set referrer_id = null where referrer_id = o.id',
        'create or replace trigger customers_referrer_fk_SN_INS after insert on customers referencing new as n for each row '
        . 'when (n.referrer_id is not null and not exists (select 1 from customers where id = n.referrer_id)) '
        . "signal sqlstate '7F503' set message_text = 'Foreign key customers_referrer_fk: no parent row in customers'",
        'create or replace trigger customers_referrer_fk_SN_UPD after update of referrer_id on customers referencing new as n for each row '
        . 'when (n.referrer_id is not null and not exists (select 1 from customers where id = n.referrer_id)) '
        . "signal sqlstate '7F503' set message_text = 'Foreign key customers_referrer_fk: no parent row in customers'",
    ]);
});

it('emulates a refused set null key between two tables with a compound key', function () {
    [$connection] = setNullEmulationConnection();
    $grammar = $connection->getSchemaGrammar();

    $blueprint = new Blueprint($connection, 'order_lines', function (Blueprint $table) {
        $table->foreign(['order_year', 'order_number'], 'order_lines_order_fk')
            ->references(['year', 'number'])->on('orders')->nullOnDelete();
    });
    $command = $blueprint->getCommands()[0];

    expect($grammar->compileSetNullEmulation($blueprint, $command))->toBe([
        'alter table order_lines add constraint order_lines_order_fk foreign key (order_year, order_number) references orders (year, number) on delete no action not enforced',
        'create or replace trigger order_lines_order_fk_SN_DEL after delete on orders referencing old as o for each row '
        . 'update order_lines set order_year = null, order_number = null where order_year = o.year and order_number = o.number',
        'create or replace trigger order_lines_order_fk_SN_INS after insert on order_lines referencing new as n for each row '
        . 'when (n.order_year is not null and n.order_number is not null and not exists (select 1 from orders where year = n.order_year and number = n.order_number)) '
        . "signal sqlstate '7F503' set message_text = 'Foreign key order_lines_order_fk: no parent row in orders'",
        'create or replace trigger order_lines_order_fk_SN_UPD after update of order_year, order_number on order_lines referencing new as n for each row '
        . 'when (n.order_year is not null and n.order_number is not null and not exists (select 1 from orders where year = n.order_year and number = n.order_number)) '
        . "signal sqlstate '7F503' set message_text = 'Foreign key order_lines_order_fk: no parent row in orders'",
    ]);
});

it('keeps a set null foreign key the LUW server accepts', function () {
    [$connection, $pdo] = setNullEmulationConnection(refusedFor: null);

    customersReferrerBlueprint($connection)->build();

    expect($pdo->preparedQueries)->toBe([
        'alter table customers add constraint customers_referrer_fk foreign key (referrer_id) references customers (id) on delete set null',
    ]);
});

it('rethrows any other error of a set null foreign key on LUW', function () {
    [$connection, $pdo] = setNullEmulationConnection(sqlState: '42704', nativeCode: -204);

    expect(fn () => customersReferrerBlueprint($connection)->build())->toThrow(QueryException::class)
        ->and($pdo->preparedQueries)->toHaveCount(1);
});

it('rethrows a 42915 refusal of a foreign key that does not set null', function () {
    [$connection, $pdo] = setNullEmulationConnection(refusedFor: 'on delete cascade');

    $blueprint = new Blueprint($connection, 'customers', function (Blueprint $table) {
        $table->foreign('referrer_id', 'customers_referrer_fk')->references('id')->on('customers')->cascadeOnDelete();
    });

    expect(fn () => $blueprint->build())->toThrow(QueryException::class)
        ->and($pdo->preparedQueries)->toHaveCount(1);
});

it('leaves a refused set null foreign key to the server on IBM i', function () {
    [$connection, $pdo] = setNullEmulationConnection(driver: 'db2_ibmi_odbc');

    expect(fn () => customersReferrerBlueprint($connection)->build())->toThrow(QueryException::class)
        ->and($pdo->preparedQueries)->toHaveCount(1);
});

it('names the emulation triggers after the foreign key within 128 characters', function () {
    [$connection] = setNullEmulationConnection();
    /** @var DB2ExpressCGrammar $grammar */
    $grammar = $connection->getSchemaGrammar();
    $long = str_repeat('a_rather_long_foreign_key_name_', 5);

    $names = $grammar->setNullEmulationTriggerNames($long);

    expect($grammar->setNullEmulationTriggerNames('customers_referrer_fk'))->toBe([
        'delete' => 'customers_referrer_fk_SN_DEL',
        'insert' => 'customers_referrer_fk_SN_INS',
        'update' => 'customers_referrer_fk_SN_UPD',
    ])
        ->and($names)->toBe($grammar->setNullEmulationTriggerNames($long))
        ->and(array_map('strlen', $names))->each->toBeLessThanOrEqual(128)
        ->and(array_unique(array_map(fn (string $name) => substr($name, 0, -7), $names)))->toHaveCount(1)
        ->and($names['delete'])->toEndWith('_SN_DEL')
        ->and($names['delete'])->not->toBe($grammar->setNullEmulationTriggerNames($long . 'x')['delete']);
});

it('drops a LUW foreign key with the emulation triggers it may have', function () {
    [$connection] = setNullEmulationConnection(refusedFor: null);

    $blueprint = new Blueprint($connection, 'customers', function (Blueprint $table) {
        $table->dropForeign('customers_referrer_fk');
    });

    expect($blueprint->toSql())->toBe([
        'alter table customers drop foreign key customers_referrer_fk',
        'begin'
        . " if exists (select 1 from syscat.triggers where trigschema = current schema and trigname = 'CUSTOMERS_REFERRER_FK_SN_DEL')"
        . " then execute immediate 'drop trigger customers_referrer_fk_SN_DEL'; end if;"
        . " if exists (select 1 from syscat.triggers where trigschema = current schema and trigname = 'CUSTOMERS_REFERRER_FK_SN_INS')"
        . " then execute immediate 'drop trigger customers_referrer_fk_SN_INS'; end if;"
        . " if exists (select 1 from syscat.triggers where trigschema = current schema and trigname = 'CUSTOMERS_REFERRER_FK_SN_UPD')"
        . " then execute immediate 'drop trigger customers_referrer_fk_SN_UPD'; end if;"
        . ' end',
    ]);
});

it('keeps the plain foreign key drop on IBM i', function () {
    [$connection] = setNullEmulationConnection(driver: 'db2_ibmi_odbc', refusedFor: null);

    $blueprint = new Blueprint($connection, 'customers', function (Blueprint $table) {
        $table->dropForeign('customers_referrer_fk');
    });

    expect($blueprint->toSql())->toBe(['alter table customers drop foreign key customers_referrer_fk']);
});
