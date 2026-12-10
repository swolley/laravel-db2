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
     * CLI keywords every LUW connection gets unless odbc_keywords sets them.
     *
     * IgnoreWarnings=1: pdo_odbc raises any SQL_SUCCESS_WITH_INFO as an exception, so a plain CLI warning such as
     * SQLSTATE 01003 (null values eliminated from an aggregate, which every MAX or SUM over a nullable column gives)
     * would fail the query. The other PDO drivers never raise a warning.
     */
    public const DEFAULT_KEYWORDS = ['IgnoreWarnings' => 1];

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

        foreach (array_merge(self::DEFAULT_KEYWORDS, $config['odbc_keywords'] ?? []) as $keyword => $value) {
            $parts[] = $keyword . '=' . $value;
        }

        return 'odbc:' . implode(';', $parts);
    }
}
