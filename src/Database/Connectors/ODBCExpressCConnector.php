<?php

namespace Easi\DB2\Database\Connectors;

/**
 * Connects Db2 LUW (Express-C and licensed editions) through the IBM Data Server Driver.
 *
 * @package Easi\DB2\Database\Connectors
 */
class ODBCExpressCConnector extends DB2Connector
{
    /**
     * @param array $config
     *
     * @return string
     */
    protected function getDsn(array $config): string
    {
        $parts = [
            'DRIVER=' . $config['driverName'],
            'DATABASE=' . $config['database'],
        ];

        // Without a port the database is a catalogued alias and the driver resolves host and port itself.
        if (!empty($config['port'])) {
            $parts[] = 'HOSTNAME=' . $config['host'];
            $parts[] = 'PORT=' . $config['port'];
            $parts[] = 'PROTOCOL=TCPIP';
        }

        foreach ($config['odbc_keywords'] ?? [] as $keyword => $value) {
            $parts[] = $keyword . '=' . $value;
        }

        return 'odbc:' . implode(';', $parts);
    }
}
