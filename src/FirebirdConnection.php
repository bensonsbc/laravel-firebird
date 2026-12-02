<?php

namespace Benson\LaravelFirebird;

use Benson\LaravelFirebird\Query\Builder as FirebirdQueryBuilder;
use Benson\LaravelFirebird\Query\Grammars\FirebirdGrammar as FirebirdQueryGrammar;
use Benson\LaravelFirebird\Query\Processors\FirebirdProcessor as FirebirdQueryProcessor;
use Benson\LaravelFirebird\Schema\Builder as FirebirdSchemaBuilder;
use Benson\LaravelFirebird\Schema\Grammars\FirebirdGrammar as FirebirdSchemaGrammar;
use Closure;
use Exception;
use Illuminate\Database\Connection as DatabaseConnection;
use Illuminate\Support\Str;
use PDO;
use Throwable;

class FirebirdConnection extends DatabaseConnection
{
    /**
     * The Firebird server version detected from the active connection.
     *
     * @var string|null
     */
    protected $detectedServerVersion;

    /**
     * {@inheritDoc}
     */
    public function getDriverTitle()
    {
        return 'Firebird';
    }

    /**
     * Get the server version for the connection.
     *
     * A `server_version` config value takes precedence over detection, so
     * deployments can pin the version without a connection round trip.
     *
     * @return string
     */
    public function getServerVersion(): string
    {
        $configured = (string) $this->getConfig('server_version');

        if ($configured !== '') {
            return $configured;
        }

        return $this->detectedServerVersion ??= $this->detectServerVersion();
    }

    /**
     * Detect the server version from the PDO connection.
     *
     * @return string
     */
    protected function detectServerVersion()
    {
        $version = $this->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);

        return Str::match('/\(remote server\), version "\w+-V(\d+\.\d+\.\d+)/', $version)
            ?: Str::match('/\w+-V(\d+\.\d+\.\d+)/', $version)
            ?: $version;
    }

    /**
     * Determine whether the server is at least the given version.
     *
     * @param  string  $version
     * @return bool
     */
    public function isServerVersionAtLeast(string $version): bool
    {
        return version_compare($this->getServerVersion(), $version, '>=');
    }

    /**
     * Determine whether the connection can use identity columns (Firebird 3+).
     *
     * Dialect 1 connections keep the legacy generator strategy.
     *
     * @return bool
     */
    public function supportsIdentityColumns(): bool
    {
        return (string) $this->getConfig('dialect') !== '1'
            && $this->isServerVersionAtLeast('3.0');
    }

    /**
     * Determine whether the server supports time zone types (Firebird 4+).
     *
     * @return bool
     */
    public function supportsTimeZoneTypes(): bool
    {
        return $this->isServerVersionAtLeast('4.0');
    }

    /**
     * Determine whether the connection can use the native BOOLEAN type
     * (Firebird 3+, dialect 3).
     *
     * @return bool
     */
    public function supportsBooleanType(): bool
    {
        return (string) $this->getConfig('dialect') !== '1'
            && $this->isServerVersionAtLeast('3.0');
    }

    /**
     * Determine whether ALTER COLUMN SET/DROP NOT NULL is available (Firebird 3+).
     *
     * @return bool
     */
    public function supportsAlterColumnNullability(): bool
    {
        return $this->isServerVersionAtLeast('3.0');
    }

    /**
     * Get the maximum identifier length supported by the server.
     *
     * @return int
     */
    public function getMaxIdentifierLength(): int
    {
        return $this->isServerVersionAtLeast('4.0') ? 63 : 31;
    }

    /**
     * Escape a binary value for safe SQL embedding.
     *
     * @param  string  $value
     * @return string
     */
    protected function escapeBinary($value)
    {
        return "x'".bin2hex($value)."'";
    }

    /**
     * Determine if the given exception was caused by a lost connection.
     *
     * Adds the Firebird specific network failure messages on top of the
     * messages Laravel already recognizes.
     *
     * @param  \Throwable  $e
     * @return bool
     */
    protected function causedByLostConnection(Throwable $e)
    {
        if (parent::causedByLostConnection($e)) {
            return true;
        }

        return Str::contains($e->getMessage(), [
            'connection shutdown',
            'connection lost to database',
            'connection rejected by remote interface',
            'Unable to complete network request to host',
            'Error reading data from the connection',
            'Error writing data to the connection',
        ]);
    }

    /**
     * Determine if the given exception was caused by a concurrency error.
     *
     * Adds Firebird's update-conflict and lock messages to Laravel's
     * detection: some pdo_firebird builds report them with SQLSTATE HY000
     * instead of 40001, so DB::transaction($callback, $attempts) would not
     * retry them.
     *
     * @param  \Throwable  $e
     * @return bool
     */
    protected function causedByConcurrencyError(Throwable $e)
    {
        if (parent::causedByConcurrencyError($e)) {
            return true;
        }

        return Str::contains($e->getMessage(), [
            'update conflicts with concurrent update',
            'read conflicts with concurrent update',
            'lock conflict on no wait transaction',
            'lock time-out on wait transaction',
        ], true);
    }

    /**
     * Determine if the given database exception was caused by a unique constraint violation.
     *
     * @param  \Exception  $exception
     * @return bool
     */
    protected function isUniqueConstraintError(Exception $exception)
    {
        return (bool) preg_match(
            '/violation of PRIMARY or UNIQUE KEY constraint|attempt to store duplicate value/i',
            $exception->getMessage()
        );
    }

    /**
     * Extract the index that caused a unique constraint violation.
     *
     * @param  \Exception  $exception
     * @return array{index: string|null, columns: list<string>}
     */
    protected function parseUniqueConstraintViolation(Exception $exception): array
    {
        if (preg_match('/(?:constraint|unique index) "([^"]+)"/i', $exception->getMessage(), $matches)) {
            return ['index' => $matches[1], 'columns' => []];
        }

        return ['index' => null, 'columns' => []];
    }

    /**
     * Get the default query grammar instance.
     *
     * @return \Illuminate\Database\Query\Grammars\Grammar
     */
    protected function getDefaultQueryGrammar()
    {
        return new FirebirdQueryGrammar($this);
    }

    /**
     * Get the default post processor instance.
     *
     * @return \Illuminate\Database\Query\Processors\Processor
     */
    protected function getDefaultPostProcessor()
    {
        return new FirebirdQueryProcessor;
    }

    /**
     * Get a schema builder instance for the connection.
     *
     * @return \Illuminate\Database\Schema\Builder
     */
    public function getSchemaBuilder()
    {
        if (is_null($this->schemaGrammar)) {
            $this->useDefaultSchemaGrammar();
        }

        return new FirebirdSchemaBuilder($this);
    }

    /**
     * Get the default schema grammar instance.
     *
     * @return \Illuminate\Database\Schema\Grammars\Grammar|null
     */
    protected function getDefaultSchemaGrammar()
    {
        return new FirebirdSchemaGrammar($this);
    }

    /**
     * Execute the statement to start a transaction.
     *
     * Firebird may open implicit transactions for reads or DDL. Close that
     * implicit transaction before Laravel starts an explicit transaction.
     *
     * @return void
     */
    protected function executeBeginTransactionStatement()
    {
        $pdo = $this->getPdo();

        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->commit();
        }

        $pdo->setAttribute(PDO::ATTR_AUTOCOMMIT, false);

        try {
            parent::executeBeginTransactionStatement();
        } catch (Throwable $e) {
            // No transaction started: do not leave the connection with
            // autocommit off.
            $this->restoreAutocommitQuietly();

            throw $e;
        }
    }

    /**
     * Turn autocommit back on while another exception is being handled.
     *
     * The connection may already be gone, so a failure here is ignored: it
     * must not replace the original exception.
     *
     * @return void
     */
    protected function restoreAutocommitQuietly()
    {
        if (! $this->pdo instanceof PDO) {
            return;
        }

        try {
            $this->pdo->setAttribute(PDO::ATTR_AUTOCOMMIT, true);
        } catch (Throwable) {
            //
        }
    }

    /**
     * Commit the active database transaction.
     *
     * @return void
     */
    public function commit()
    {
        $isOuterTransaction = $this->transactionLevel() === 1;

        try {
            parent::commit();
        } catch (Throwable $e) {
            if ($isOuterTransaction) {
                $this->restoreAutocommitQuietly();
            }

            throw $e;
        }

        if ($isOuterTransaction) {
            $this->getPdo()->setAttribute(PDO::ATTR_AUTOCOMMIT, true);
        }
    }

    /**
     * Perform a rollback within the database.
     *
     * @param  int  $toLevel
     * @return void
     */
    protected function performRollBack($toLevel)
    {
        try {
            parent::performRollBack($toLevel);
        } catch (Throwable $e) {
            // A failed rollback of the outer transaction still ends it on the
            // driver side. A failed savepoint rollback leaves the outer
            // transaction active, so autocommit must stay off.
            if ($toLevel === 0) {
                $this->transactions = 0;
                $this->restoreAutocommitQuietly();
            }

            throw $e;
        }

        if ($toLevel === 0) {
            $this->getPdo()->setAttribute(PDO::ATTR_AUTOCOMMIT, true);
            $this->transactions = 0;
        }
    }

    /**
     * Handle an exception from a rollback.
     *
     * Laravel's handling (discard the pending callbacks, and the PDO where the
     * framework does, when the connection was lost), plus discarding the
     * callbacks of an outer transaction that performRollBack() already ended.
     *
     * @param  \Throwable  $e
     * @return void
     *
     * @throws \Throwable
     */
    protected function handleRollBackException(Throwable $e)
    {
        if ($this->transactions === 0 && ! $this->causedByLostConnection($e)) {
            $this->transactionsManager?->rollback($this->getName(), 0);
        }

        parent::handleRollBackException($e);
    }

    /**
     * Execute a Closure within a transaction.
     *
     * @param  \Closure  $callback
     * @param  int  $attempts
     * @return mixed
     *
     * @throws \Throwable
     */
    public function transaction(Closure $callback, $attempts = 1)
    {
        // Same flow as Illuminate\Database\Concerns\ManagesTransactions::transaction(), with one change:
        // autocommit is turned back on right after the outermost commit, BEFORE the after-commit
        // callbacks run (DB::afterCommit, queued jobs/events "after commit"). Otherwise the callbacks
        // run with no transaction and autocommit off, and any statement fails with
        // "-901 invalid transaction handle (expecting explicit transaction start)".
        $autocommitRestored = false;

        try {
            for ($currentAttempt = 1; $currentAttempt <= $attempts; $currentAttempt++) {
                $this->beginTransaction();

                try {
                    $callbackResult = $callback($this);
                } catch (Throwable $e) {
                    $this->handleTransactionException($e, $currentAttempt, $attempts);

                    continue;
                }

                $levelBeingCommitted = $this->transactions;

                try {
                    if ($this->transactions === 1) {
                        $this->fireConnectionEvent('committing');
                        $this->getPdo()->commit();
                        $this->getPdo()->setAttribute(PDO::ATTR_AUTOCOMMIT, true);
                        $autocommitRestored = true;
                    }

                    $this->transactions = max(0, $this->transactions - 1);
                } catch (Throwable $e) {
                    $this->handleCommitTransactionException($e, $currentAttempt, $attempts);

                    continue;
                }

                $this->transactionsManager?->commit($this->getName(), $levelBeingCommitted, $this->transactions);

                $this->fireConnectionEvent('committed');

                return $callbackResult;
            }
        } finally {
            // Only reached without a restored autocommit when the transaction
            // failed: never let this replace the exception being thrown.
            if ($this->transactionLevel() === 0 && ! $autocommitRestored) {
                $this->restoreAutocommitQuietly();
            }
        }
    }

    /**
     * Bind values to their parameters in the given statement.
     *
     * Firebird's pdo driver mis-scales integers bound with PDO::PARAM_INT into
     * NUMERIC/DECIMAL columns (e.g. 40 becomes 0.40 on DECIMAL(5,2)). Binding
     * integers as strings avoids it; Firebird converts the string literal to
     * the column's type with the correct scale.
     *
     * @param  \PDOStatement  $statement
     * @param  array  $bindings
     * @return void
     */
    public function bindValues($statement, $bindings)
    {
        foreach ($bindings as $key => $value) {
            $statement->bindValue(
                is_string($key) ? $key : $key + 1,
                $value,
                match (true) {
                    is_resource($value) => PDO::PARAM_LOB,
                    is_null($value) => PDO::PARAM_NULL,
                    is_bool($value) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                },
            );
        }
    }

    /**
     * Get a new query builder instance.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public function query()
    {
        return new FirebirdQueryBuilder(
            $this, $this->getQueryGrammar(), $this->getPostProcessor()
        );
    }

    /**
     * Execute a stored procedure.
     *
     * @param  string  $procedure
     * @param  array  $bindings
     * @return \Illuminate\Support\Collection
     */
    public function executeProcedure(string $procedure, array $bindings = [])
    {
        return $this->query()->procedure($procedure, $bindings)->get();
    }
}
