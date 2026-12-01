<?php

namespace Benson\LaravelFirebird\Tests;

use Benson\LaravelFirebird\FirebirdConnection;
use Benson\LaravelFirebird\Schema\Blueprint as FirebirdBlueprint;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class TablePrefixTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.fbprefix', array_merge(
            config('database.connections.firebird'),
            ['prefix' => 'app_']
        ));
    }

    protected function tearDown(): void
    {
        foreach (['pfx_items', 'pfx_dest', 'pfx_src'] as $table) {
            try {
                Schema::connection('fbprefix')->dropIfExists($table);
            } catch (\Throwable) {
                //
            }
        }

        DB::purge('fbprefix');

        parent::tearDown();
    }

    #[Test]
    public function it_upserts_into_a_prefixed_table()
    {
        Schema::connection('fbprefix')->create('pfx_items', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('nombre', 20);
        });

        $db = DB::connection('fbprefix');

        $db->table('pfx_items')->upsert([['id' => 1, 'nombre' => 'uno']], ['id'], ['nombre']);
        $db->table('pfx_items')->upsert([['id' => 1, 'nombre' => 'otro'], ['id' => 2, 'nombre' => 'dos']], ['id'], ['nombre']);

        $this->assertSame(['otro', 'dos'], $db->table('pfx_items')->orderBy('id')->pluck('nombre')->all());
    }

    #[Test]
    public function it_inserts_or_ignores_using_a_subquery_with_a_prefix()
    {
        $schema = Schema::connection('fbprefix');
        $schema->create('pfx_src', function (Blueprint $table) {
            $table->string('email', 40);
            $table->string('name', 40);
        });
        $schema->create('pfx_dest', function (Blueprint $table) {
            $table->string('email', 40)->unique();
            $table->string('name', 40);
        });

        $db = DB::connection('fbprefix');
        $db->table('pfx_src')->insert([['email' => 'a@x', 'name' => 'Ana'], ['email' => 'b@x', 'name' => 'Beto']]);
        $db->table('pfx_dest')->insert(['email' => 'a@x', 'name' => 'Ana']);

        $inserted = $db->table('pfx_dest')->insertOrIgnoreUsing(['email', 'name'], $db->table('pfx_src')->select(['email', 'name']));

        $this->assertSame(1, $inserted);
        $this->assertSame(2, $db->table('pfx_dest')->count());
    }

    #[Test]
    public function it_restarts_the_auto_increment_of_a_prefixed_table_on_truncate()
    {
        Schema::connection('fbprefix')->create('pfx_items', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nombre', 20);
        });

        $db = DB::connection('fbprefix');
        $db->table('pfx_items')->insert([['nombre' => 'a'], ['nombre' => 'b']]);
        $db->table('pfx_items')->truncate();
        $db->table('pfx_items')->insert(['nombre' => 'c']);

        $this->assertSame(1, (int) $db->table('pfx_items')->value('id'));
    }

    #[Test]
    public function it_drops_a_prefixed_table_if_it_exists()
    {
        $schema = Schema::connection('fbprefix');
        $schema->create('pfx_items', function (Blueprint $table) {
            $table->integer('id');
        });

        $this->assertTrue($schema->hasTable('pfx_items'));

        $schema->dropIfExists('pfx_items');

        $this->assertFalse($schema->hasTable('pfx_items'));
    }

    #[Test]
    public function it_changes_nullability_of_a_prefixed_table_on_legacy_servers()
    {
        $connection = new FirebirdConnection(
            fn () => throw new RuntimeException('This test must not connect to Firebird.'),
            '',
            'app_',
            ['server_version' => '2.5.9']
        );
        $connection->useDefaultSchemaGrammar();

        $blueprint = new FirebirdBlueprint($connection, 'clientes', function (FirebirdBlueprint $table) {
            $table->string('nombre', 20)->nullable(false)->change();
        });

        $sql = implode(' ; ', $blueprint->toSql());

        $this->assertStringContainsString("rdb\$relation_name = 'app_clientes'", $sql);
    }
}
