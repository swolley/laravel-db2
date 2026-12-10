<?php

namespace Easi\DB2;

use Easi\DB2\Database\DB2Connection;
use Easi\DB2\Database\Connectors\DB2Connector as BaseConnector;
use Easi\DB2\Database\Connectors\ODBCConnector;
use Easi\DB2\Database\Connectors\ODBCExpressCConnector;
use Easi\DB2\Database\Connectors\IBMConnector;
use Easi\DB2\Database\Connectors\ODBCZOSConnector;
use Easi\DB2\Database\Gateway\GatewayConnection;
use Easi\DB2\Database\Gateway\Transport\FakeTransport;
use Easi\DB2\Database\Gateway\Transport\SocketTransport;
use Easi\DB2\Queue\DB2Connector;
use Illuminate\Database\DatabaseManager;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\ServiceProvider;

/**
 * Class DB2ServiceProvider
 *
 * @package Easi\DB2\Database
 */
class DB2ServiceProvider extends ServiceProvider
{
    /**
     * Indicates if loading of the provider is deferred.
     *
     * @var bool
     */
    protected bool $defer = false;

    /**
     * Bootstrap the application events.
     *
     * @return void
     */
    public function boot(): void
    {
        $configPath = __DIR__ . '/config/db2.php';
        $this->publishes([$configPath => $this->getConfigPath()], 'config');
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register(): void
    {
        // get the configs
        $config = $this->app['config'];
        $conns = is_array($config->get('db2.connections')) ? $config->get('db2.connections') : [];

        // Add my database configurations to the default set of configurations
        $config->set('database.connections', array_merge($conns, $config->get('database.connections')));

        // Extend the connections with pdo_odbc and pdo_ibm drivers
        $db2Connections = [];
        foreach ($config->get('database.connections') as $conn => $connConfig) {
            // Only use configurations that feature an "odbc", "ibm" or "odbczos" driver
            if (isset($connConfig['driver']) && in_array($connConfig['driver'], [
                    'db2_ibmi_odbc',
                    'db2_ibmi_ibm',
                    'db2_zos_odbc',
                    'db2_expressc_odbc',
                ])
            ) {
                $db2Connections[] = $conn;
            }
        }

        $extendManager = function (DatabaseManager $manager) use ($db2Connections): void {
            foreach ($db2Connections as $conn) {
                // Create a connector
                $manager->extend($conn, function ($config, $name) {
                    $config['name'] = $name;
                    $connector = static::connectorFor($config['driver']);

                    $db2Connection = $connector->connect($config);

                    return new DB2Connection($db2Connection, $config["database"], $config["prefix"], $config);
                });
            }

            // Registered by driver, not by connection name, so a connection switched to it at runtime resolves too.
            $manager->extend('vms_rms_gateway', function (array $config, string $name) {
                $transport = ($config['transport'] ?? 'socket') === 'fake'
                    ? new FakeTransport()
                    : new SocketTransport($config['host'], (int) $config['port'], (float) ($config['timeout'] ?? 10));

                return new GatewayConnection($transport, array_merge($config, ['name' => $name]));
            });
        };

        // Another provider may rebind `db` after this one (eloquent-spatial re-runs DatabaseServiceProvider::register),
        // so every manager built for `db` from now on gets the extensions too.
        if ($this->app->resolved('db')) {
            $extendManager($this->app->make('db'));
        }

        $this->app->afterResolving('db', $extendManager);

        $this->app->extend(
            'queue',
            function (QueueManager $queueManager) {
                $queueManager->addConnector('db2_odbc', function () {
                    return new DB2Connector($this->app['db']);
                });

                return $queueManager;
            }
        );
    }

    /**
     * Pick the connector for a driver name.
     *
     * @param string $driver
     *
     * @return BaseConnector
     */
    protected static function connectorFor(string $driver): BaseConnector
    {
        return match ($driver) {
            'db2_expressc_odbc' => new ODBCExpressCConnector(),
            'db2_ibmi_odbc' => new ODBCConnector(),
            'db2_zos_odbc' => new ODBCZOSConnector(),
            default => new IBMConnector(),
        };
    }

    /**
     * Get the config path
     *
     * @return string
     */
    protected function getConfigPath(): string
    {
        return config_path('db2.php');
    }
}
