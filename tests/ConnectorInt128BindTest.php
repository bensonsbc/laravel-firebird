<?php

namespace Benson\LaravelFirebird\Tests;

use Benson\LaravelFirebird\FirebirdConnector;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;

class ConnectorInt128BindTest extends TestCase
{
    #[Test]
    public function it_binds_int128_to_varchar_on_firebird_4_and_later()
    {
        $this->assertSame(
            ['set bind of int128 to varchar(50)'],
            $this->connectWith([], 'WI-V5.0.3.1683 Firebird 5.0')->statements
        );
        $this->assertSame(
            ['set bind of int128 to varchar(50)'],
            $this->connectWith([], 'LI-V4.0.5.3140 Firebird 4.0')->statements
        );
    }

    #[Test]
    public function it_does_not_bind_int128_on_firebird_3_or_in_dialect_1()
    {
        $this->assertSame([], $this->connectWith([], 'WI-V3.0.12.33787 Firebird 3.0')->statements);
        $this->assertSame([], $this->connectWith(['dialect' => '1'], 'WI-V5.0.3.1683 Firebird 5.0')->statements);
    }

    #[Test]
    public function it_binds_int128_using_the_configured_server_version_without_asking_the_server()
    {
        $fake = $this->connectWith(['server_version' => '5.0.3'], 'unreadable');

        $this->assertSame(['set bind of int128 to varchar(50)'], $fake->statements);
        $this->assertSame(0, $fake->versionReads);
    }

    #[Test]
    public function it_lets_bind_int128_be_disabled_or_changed()
    {
        foreach ([false, 'false', 'off', ''] as $value) {
            $this->assertSame([], $this->connectWith(['bind_int128' => $value], 'WI-V5.0.3.1683 Firebird 5.0')->statements);
        }

        $this->assertSame(
            ['set bind of int128 to double precision'],
            $this->connectWith(['bind_int128' => 'Double Precision'], 'WI-V5.0.3.1683 Firebird 5.0')->statements
        );
        $this->assertSame(
            ['set bind of int128 to legacy'],
            $this->connectWith(['bind_int128' => 'legacy'], 'WI-V5.0.3.1683 Firebird 5.0')->statements
        );
    }

    #[Test]
    public function it_rejects_an_unsupported_bind_int128_value()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[bind_int128]');

        $this->connectWith(['bind_int128' => 'varchar(5); drop table x'], 'WI-V5.0.3.1683 Firebird 5.0');
    }

    #[Test]
    public function it_keeps_connecting_when_the_server_rejects_the_int128_bind()
    {
        $fake = $this->connectWith([], 'WI-V5.0.3.1683 Firebird 5.0', failing: true);

        $this->assertSame(['set bind of int128 to varchar(50)'], $fake->statements);
    }

    private function connectWith(array $config, string $serverVersion, bool $failing = false): object
    {
        $connection = new class($serverVersion, $failing)
        {
            public array $statements = [];

            public int $versionReads = 0;

            public function __construct(private string $serverVersion, private bool $failing)
            {
            }

            public function setAttribute($attribute, $value)
            {
            }

            public function getAttribute($attribute)
            {
                $this->versionReads++;

                return $this->serverVersion;
            }

            public function exec($statement)
            {
                $this->statements[] = $statement;

                if ($this->failing) {
                    throw new \PDOException('rejected');
                }

                return 0;
            }
        };

        $connector = new class($connection) extends FirebirdConnector
        {
            public function __construct(private object $connection)
            {
            }

            public function createConnection($dsn, array $config, array $options)
            {
                return $this->connection;
            }
        };

        $connector->connect(['database' => 'database.fdb'] + $config);

        return $connection;
    }
}
