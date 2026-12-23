<?php

namespace Benson\LaravelFirebird;

use Illuminate\Database\Connectors\Connector;
use Illuminate\Database\Connectors\ConnectorInterface;
use InvalidArgumentException;
use PDO;

class FirebirdConnector extends Connector implements ConnectorInterface
{
    /**
     * Establish a database connection.
     *
     * @param  array  $config
     * @return \PDO
     */
    public function connect(array $config)
    {
        $dsn = $this->getDsn($config);

        $options = $this->getOptions($config);

        $connection = $this->createConnection($dsn, $config, $options);

        // Column-name case: 'natural' (Firebird default, uppercase for unquoted
        // identifiers — matches upstream behaviour), 'lower' or 'upper'.
        $case = match ($config['column_case'] ?? 'natural') {
            'lower' => PDO::CASE_LOWER,
            'upper' => PDO::CASE_UPPER,
            default => PDO::CASE_NATURAL,
        };
        $connection->setAttribute(PDO::ATTR_CASE, $case);

        $this->bindInt128($connection, $config);

        return $connection;
    }

    /**
     * Make INT128 results readable by pdo_firebird (Firebird 4+, dialect 3).
     *
     * Firebird 4 and 5 return `sum()` over a BIGINT or a DECIMAL/NUMERIC of 10
     * digits or more as INT128, which pdo_firebird cannot fetch (-204 Data type
     * unknown). `SET BIND OF INT128 TO ...` asks the server to send it as another
     * type for this connection: VARCHAR keeps the exact value. Those queries
     * always failed before, so nothing that worked changes. Set `bind_int128` to
     * `false` to skip it, or to another target (`legacy`, `native`, `bigint`,
     * `double precision`, `varchar(n)`).
     *
     * @param  \PDO  $connection
     * @param  array  $config
     * @return void
     */
    protected function bindInt128($connection, array $config): void
    {
        $target = $config['bind_int128'] ?? 'varchar(50)';

        if (in_array($target, [false, null], true)
            || in_array(strtolower(trim((string) $target)), ['', '0', 'false', 'off', 'no'], true)) {
            return;
        }

        // Dialect 1 has no INT128.
        if ((string) ($config['dialect'] ?? '') === '1') {
            return;
        }

        $target = strtolower(trim((string) $target));

        if (! preg_match('/^(legacy|native|bigint|double precision|varchar\(\d{1,4}\))$/', $target)) {
            throw new InvalidArgumentException(
                "Firebird connection option [bind_int128] has an unsupported value [{$target}]."
            );
        }

        $version = (string) ($config['server_version'] ?? '');

        if ($version === '') {
            try {
                $raw = (string) $connection->getAttribute(PDO::ATTR_SERVER_VERSION);
            } catch (\Throwable) {
                // A connection that cannot report its version is left alone.
                return;
            }

            $version = preg_match('/\w+-V(\d+\.\d+\.\d+)/', $raw, $match) ? $match[1] : $raw;
        }

        // The statement does not exist before Firebird 4.
        if (version_compare($version, '4.0', '<')) {
            return;
        }

        try {
            $connection->exec("set bind of int128 to {$target}");
        } catch (\PDOException) {
            // A server that rejects it keeps working as before.
        }
    }

    /**
     * Create a DSN string from a configuration.
     *
     * @param  array  $config
     * @return string
     */
    protected function getDsn(array $config)
    {
        $database = (string) ($config['database'] ?? '');

        if ($database === '') {
            throw new InvalidArgumentException('Firebird connection requires a database path.');
        }

        $host = (string) ($config['host'] ?? '');
        $port = (string) ($config['port'] ?? '');
        $charset = (string) ($config['charset'] ?? 'UTF8');
        $role = (string) ($config['role'] ?? '');
        $dialect = (string) ($config['dialect'] ?? '');

        $databaseName = $database;

        if ($host !== '') {
            $databaseName = $host;

            if ($port !== '') {
                $databaseName .= "/{$port}";
            }

            $databaseName .= ":{$database}";
        }

        $segments = [
            "dbname={$databaseName}",
            "charset={$charset}",
        ];

        if ($role !== '') {
            $segments[] = "role={$role}";
        }

        if ($dialect !== '') {
            $segments[] = "dialect={$dialect}";
        }

        return 'firebird:'.implode(';', $segments);
    }
}
