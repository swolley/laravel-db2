<?php

namespace Tests\Unit;

use Easi\DB2\Database\Connectors\ODBCConnector;
use Easi\DB2\Database\Connectors\ODBCExpressCConnector;
use Easi\DB2\DB2ServiceProvider;

function luwDsnFor(array $config): string
{
    return (fn () => $this->getDsn($config))->call(new ODBCExpressCConnector);
}

function connectorFor(string $driver): object
{
    return (fn () => static::connectorFor($driver))->bindTo(null, DB2ServiceProvider::class)();
}

it('builds a TCP/IP DSN when a port is configured', function () {
    $dsn = luwDsnFor([
        'driverName' => '/opt/ibm/clidriver/lib/libdb2.so',
        'host' => 'db.example.test',
        'port' => 50000,
        'database' => 'SHOP',
    ]);

    expect($dsn)->toBe('odbc:DRIVER=/opt/ibm/clidriver/lib/libdb2.so;DATABASE=SHOP;HOSTNAME=db.example.test;PORT=50000;PROTOCOL=TCPIP;IgnoreWarnings=1');
});

it('builds a catalogued-alias DSN without a port', function () {
    $dsn = luwDsnFor([
        'driverName' => '{IBM DB2 ODBC DRIVER}',
        'host' => 'db.example.test',
        'database' => 'SHOP',
    ]);

    expect($dsn)->toBe('odbc:DRIVER={IBM DB2 ODBC DRIVER};DATABASE=SHOP;IgnoreWarnings=1');
});

it('appends odbc_keywords after the connection keywords', function () {
    $dsn = luwDsnFor([
        'driverName' => '{IBM DB2 ODBC DRIVER}',
        'host' => 'db.example.test',
        'port' => 50000,
        'database' => 'SHOP',
        'odbc_keywords' => ['CurrentSchema' => 'APP'],
    ]);

    expect($dsn)->toEndWith(';PROTOCOL=TCPIP;IgnoreWarnings=1;CurrentSchema=APP')
        ->and($dsn)->not->toContain('System=');
});

it('lets odbc_keywords return the CLI warnings', function () {
    $dsn = luwDsnFor([
        'driverName' => '{IBM DB2 ODBC DRIVER}',
        'database' => 'SHOP',
        'odbc_keywords' => ['IgnoreWarnings' => 0],
    ]);

    expect($dsn)->toBe('odbc:DRIVER={IBM DB2 ODBC DRIVER};DATABASE=SHOP;IgnoreWarnings=0');
});

it('resolves db2_expressc_odbc to the LUW connector', function () {
    expect(connectorFor('db2_expressc_odbc'))->toBeInstanceOf(ODBCExpressCConnector::class);
});

it('keeps the IBM i connector for db2_ibmi_odbc', function () {
    expect(connectorFor('db2_ibmi_odbc'))->toBeInstanceOf(ODBCConnector::class)
        ->and(connectorFor('db2_ibmi_odbc'))->not->toBeInstanceOf(ODBCExpressCConnector::class);
});
