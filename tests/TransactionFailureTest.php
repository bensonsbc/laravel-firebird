<?php

namespace Benson\LaravelFirebird\Tests;

use Benson\LaravelFirebird\FirebirdConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase as BaseTestCase;
use RuntimeException;

class TransactionFailureTest extends BaseTestCase
{
    #[Test]
    public function it_keeps_the_transaction_level_when_a_savepoint_rollback_fails()
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdo->method('exec')->willReturnCallback(function ($sql) {
            if (stripos($sql, 'rollback') !== false) {
                throw new RuntimeException('Savepoint rollback failed.');
            }

            return 0;
        });
        // Only the explicit transaction start may touch autocommit: the outer
        // transaction is still active after a failed savepoint rollback.
        $pdo->expects($this->once())->method('setAttribute')->with(PDO::ATTR_AUTOCOMMIT, false)->willReturn(true);

        $connection = new FirebirdConnection($pdo);
        $connection->beginTransaction();
        $connection->beginTransaction();

        try {
            $connection->rollBack();
            $this->fail('The savepoint rollback failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Savepoint rollback failed.', $exception->getMessage());
        }

        $this->assertSame(2, $connection->transactionLevel());
    }

    #[Test]
    public function it_ends_the_transaction_when_a_rollback_loses_the_connection()
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(false, true);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('rollBack')->willThrowException(new PDOException('connection lost to database'));
        $pdo->method('setAttribute')->willReturn(true);

        $connection = new FirebirdConnection($pdo);
        $connection->beginTransaction();

        try {
            $connection->rollBack();
            $this->fail('The rollback failure was not thrown.');
        } catch (PDOException $exception) {
            $this->assertSame('connection lost to database', $exception->getMessage());
        }

        // Laravel 13 also discards the PDO here; Laravel 12 keeps it and
        // reconnects on the next query. Both are Laravel's own behavior.
        $this->assertSame(0, $connection->transactionLevel());
    }

    #[Test]
    public function it_keeps_the_commit_error_when_autocommit_cannot_be_restored()
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('commit')->willThrowException(new RuntimeException('Commit failed.'));
        $pdo->method('setAttribute')->willReturnCallback(function ($attribute, $value) {
            if ($value === true) {
                throw new RuntimeException('Connection is gone.');
            }

            return true;
        });

        $connection = new FirebirdConnection($pdo);
        $connection->beginTransaction();

        try {
            $connection->commit();
            $this->fail('The commit failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Commit failed.', $exception->getMessage());
        }
    }

    #[Test]
    public function it_keeps_the_rollback_error_when_autocommit_cannot_be_restored()
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(false, true);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('rollBack')->willThrowException(new RuntimeException('Rollback failed.'));
        $pdo->method('setAttribute')->willReturnCallback(function ($attribute, $value) {
            if ($value === true) {
                throw new RuntimeException('Connection is gone.');
            }

            return true;
        });

        $connection = new FirebirdConnection($pdo);
        $connection->beginTransaction();

        try {
            $connection->rollBack();
            $this->fail('The rollback failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Rollback failed.', $exception->getMessage());
        }

        $this->assertSame(0, $connection->transactionLevel());
    }

    #[Test]
    public function it_restores_autocommit_when_starting_a_transaction_fails()
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('beginTransaction')->willThrowException(new RuntimeException('Begin failed.'));

        $calls = [];
        $pdo->method('setAttribute')->willReturnCallback(function ($attribute, $value) use (&$calls) {
            $calls[] = $value;

            return true;
        });

        $connection = new FirebirdConnection($pdo);

        try {
            $connection->beginTransaction();
            $this->fail('The begin failure was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Begin failed.', $exception->getMessage());
        }

        $this->assertSame([false, true], $calls);
        $this->assertSame(0, $connection->transactionLevel());
    }

    #[Test]
    public function it_detects_firebird_update_conflicts_as_concurrency_errors()
    {
        $connection = new FirebirdConnection($this->createStub(PDO::class));
        $detect = (new \ReflectionMethod($connection, 'causedByConcurrencyError'))->getClosure($connection);

        // Some pdo_firebird builds report these with SQLSTATE HY000 instead of 40001.
        foreach ([
            "SQLSTATE[HY000]: General error: -913 deadlock update conflicts with concurrent update concurrent transaction number is 42",
            'SQLSTATE[HY000]: General error: -901 lock conflict on no wait transaction',
            'SQLSTATE[HY000]: General error: -901 lock time-out on wait transaction',
            'SQLSTATE[HY000]: General error: -913 deadlock read conflicts with concurrent update',
        ] as $message) {
            $this->assertTrue($detect(new PDOException($message)), $message);
        }

        $this->assertFalse($detect(new PDOException('SQLSTATE[23000]: violation of PRIMARY or UNIQUE KEY constraint')));
    }
}
