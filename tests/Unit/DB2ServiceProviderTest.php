<?php

namespace Tests\Unit;

use Easi\DB2\Database\Connectors\IBMConnector;
use Easi\DB2\Database\Connectors\ODBCConnector;
use Easi\DB2\Database\Connectors\ODBCExpressCConnector;
use Easi\DB2\Database\Connectors\ODBCZOSConnector;
use Easi\DB2\Database\DB2Connection;
use Easi\DB2\Database\Schema\Grammars\DB2ExpressCGrammar;
use Easi\DB2\Database\Schema\Grammars\DB2Grammar;
use Easi\DB2\DB2ServiceProvider;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use PDO;
use Tests\Unit\Helpers\FakeConfig;
use Tests\Unit\Helpers\FakeConnector;
use Tests\Unit\Helpers\FakePDO;

function providerTestContainer(): Container
{
    $app = new Container;
    Container::setInstance($app);
    $app->instance('config', new FakeConfig([
        'database' => ['connections' => ['db2' => ['driver' => 'db2_ibmi_odbc', 'database' => 'TESTDB', 'prefix' => '', 'schema' => 'test']]],
    ]));
    bindDatabaseManager($app);

    return $app;
}

/**
 * Binds the `db` singleton the way DatabaseServiceProvider::register() does.
 */
function bindDatabaseManager(Container $app): void
{
    $app->singleton('db', fn (Container $app): DatabaseManager => new DatabaseManager($app, new ConnectionFactory($app)));
}

/**
 * @return array<string, mixed>
 */
function registeredExtensions(DatabaseManager $manager): array
{
    return (fn () => $this->extensions)->call($manager);
}

describe('DB2ServiceProvider', function () {
    it('extends the db manager that was resolved before it registered', function () {
        $app = providerTestContainer();
        $before = $app->make('db');

        (new DB2ServiceProvider($app))->register();

        expect(registeredExtensions($before))->toHaveKeys(['db2_ibmi_odbc', 'db2_ibmi_ibm', 'db2_zos_odbc', 'db2_expressc_odbc', 'vms_rms_gateway']);
    });

    it('extends the db manager when it is resolved after the provider registered', function () {
        $app = providerTestContainer();

        (new DB2ServiceProvider($app))->register();

        expect(registeredExtensions($app->make('db')))->toHaveKeys(['db2_ibmi_odbc', 'db2_ibmi_ibm', 'db2_zos_odbc', 'db2_expressc_odbc', 'vms_rms_gateway']);
    });

    // eloquent-spatial's provider re-runs DatabaseServiceProvider::register(), dropping the resolved manager.
    it('extends the db manager built after another provider rebinds db', function () {
        $app = providerTestContainer();
        $app->make('db');

        (new DB2ServiceProvider($app))->register();
        bindDatabaseManager($app);

        expect(registeredExtensions($app->make('db')))->toHaveKeys(['db2_ibmi_odbc', 'db2_ibmi_ibm', 'db2_zos_odbc', 'db2_expressc_odbc', 'vms_rms_gateway']);
    });

    it('does not extend the same manager twice', function () {
        $app = providerTestContainer();
        $app->make('db');

        (new DB2ServiceProvider($app))->register();
        $manager = $app->make('db');
        $extension = registeredExtensions($manager)['db2_ibmi_odbc'];
        $app->make('db');

        expect(registeredExtensions($manager)['db2_ibmi_odbc'])->toBe($extension);
    });
});

/**
 * A container with the provider registered and a FakeConnector bound for the driver, so connecting opens no server.
 */
function runtimeConnectionContainer(string $driver, FakeConnector $connector): Container
{
    $app = providerTestContainer();
    (new DB2ServiceProvider($app))->register();
    $app->instance('db.connector.' . $driver, $connector);

    return $app;
}

/**
 * @return array<string, mixed>
 */
function runtimeConnectionConfig(string $driver): array
{
    return [
        'driver' => $driver,
        'database' => 'TESTDB',
        'prefix' => '',
        'schema' => 'inventory',
        'from_encoding' => 'ISO-8859-1',
        'options' => [PDO::ATTR_CASE => PDO::CASE_LOWER],
    ];
}

describe('connections declared after the provider registered', function () {
    it('resolves a Db2 connection added to the configuration later, by its driver', function (string $driver, string $grammar) {
        $connector = new FakeConnector();
        $app = runtimeConnectionContainer($driver, $connector);
        $app['config']->set('database.connections.orders_copy', runtimeConnectionConfig($driver));

        $connection = $app->make('db')->connection('orders_copy');
        $connection->useDefaultSchemaGrammar();

        expect($connection)->toBeInstanceOf(DB2Connection::class)
            ->and($connection->getName())->toBe('orders_copy')
            ->and($connection->getDriverName())->toBe($driver)
            ->and($connection->getSchemaGrammar())->toBeInstanceOf($grammar)
            ->and($connection->getDefaultSchema())->toBe('INVENTORY')
            ->and($connection->getConfig('from_encoding'))->toBe('ISO-8859-1')
            ->and($connector->configs[0]['options'])->toBe([PDO::ATTR_CASE => PDO::CASE_LOWER])
            ->and($connector->configs[0]['name'])->toBe('orders_copy');
    })->with([
        'IBM i ODBC' => ['db2_ibmi_odbc', DB2Grammar::class],
        'IBM i ibm' => ['db2_ibmi_ibm', DB2Grammar::class],
        'z/OS' => ['db2_zos_odbc', DB2Grammar::class],
        'LUW' => ['db2_expressc_odbc', DB2ExpressCGrammar::class],
    ]);

    it('names a copy of a configured connection after its new name', function () {
        $app = runtimeConnectionContainer('db2_ibmi_odbc', new FakeConnector());
        $manager = $app->make('db');
        $copied = $manager->connection('db2')->getConfig();
        $app['config']->set('database.connections.db2_worker', $copied);

        $worker = $manager->connection('db2_worker');

        expect($copied['name'])->toBe('db2')
            ->and($worker->getName())->toBe('db2_worker')
            ->and($worker)->not->toBe($manager->connection('db2'));
    });

    it('resolves a Db2 connection made with connectUsing(), which skips the extensions', function () {
        $connector = new FakeConnector();
        $app = runtimeConnectionContainer('db2_expressc_odbc', $connector);

        $connection = $app->make('db')->connectUsing('orders_adhoc', runtimeConnectionConfig('db2_expressc_odbc'));
        $connection->useDefaultSchemaGrammar();

        expect($connection)->toBeInstanceOf(DB2Connection::class)
            ->and($connection->getName())->toBe('orders_adhoc')
            ->and($connection->getSchemaGrammar())->toBeInstanceOf(DB2ExpressCGrammar::class)
            ->and($connection->getPdo())->toBeInstanceOf(FakePDO::class)
            ->and($connector->configs[0]['schema'])->toBe('inventory');
    });

    it('resolves a Db2 connection made with build(), which skips the extensions', function () {
        $connector = new FakeConnector();
        $app = runtimeConnectionContainer('db2_zos_odbc', $connector);

        $connection = $app->make('db')->build(runtimeConnectionConfig('db2_zos_odbc'));

        expect($connection)->toBeInstanceOf(DB2Connection::class)
            ->and($connection->getDriverName())->toBe('db2_zos_odbc')
            ->and($connection->getPdo())->toBeInstanceOf(FakePDO::class)
            ->and($connector->configs[0]['schema'])->toBe('inventory');
    });

    it('binds the connector of each Db2 driver for the connection factory', function (string $driver, string $connector) {
        $app = providerTestContainer();
        (new DB2ServiceProvider($app))->register();

        expect(get_class($app->make('db.connector.' . $driver)))->toBe($connector)
            ->and(Connection::getResolver($driver))->not->toBeNull();
    })->with([
        'IBM i ODBC' => ['db2_ibmi_odbc', ODBCConnector::class],
        'IBM i ibm' => ['db2_ibmi_ibm', IBMConnector::class],
        'z/OS' => ['db2_zos_odbc', ODBCZOSConnector::class],
        'LUW' => ['db2_expressc_odbc', ODBCExpressCConnector::class],
    ]);

    it('binds a connector for every driver it extends', function () {
        $app = providerTestContainer();
        (new DB2ServiceProvider($app))->register();

        expect(array_values(array_filter(DB2ServiceProvider::DRIVERS, fn (string $driver): bool => $app->bound('db.connector.' . $driver))))
            ->toBe(DB2ServiceProvider::DRIVERS);
    });
});
