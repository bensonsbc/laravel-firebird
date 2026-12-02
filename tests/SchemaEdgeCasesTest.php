<?php

namespace Benson\LaravelFirebird\Tests;

use Benson\LaravelFirebird\FirebirdConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class SchemaEdgeCasesTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['foo_edge_change', 'foo_edge_decimal'] as $table) {
            Schema::dropIfExists($table);
        }

        foreach (['drop table FOO_EDGE_UNQUOTED', 'drop table FOO_EDGE_GTT', 'drop table "foo_edge_gtt"', 'drop table FOO_EDGE_DOMAIN', 'drop table "foo_edge_domain"', 'drop domain D_EDGE_NOT_NULL'] as $sql) {
            try {
                DB::statement($sql);
            } catch (QueryException) {
                //
            }
        }

        DB::purge('fbunquoted');

        parent::tearDown();
    }

    protected function relationExists(string $name): bool
    {
        $row = array_change_key_case((array) DB::selectOne(
            'select count(*) as found from rdb$relations where upper(trim(rdb$relation_name)) = ?',
            [strtoupper($name)]
        ));

        return (int) $row['found'] > 0;
    }

    #[Test]
    public function it_finds_tables_created_unquoted_without_uppercase_identifiers()
    {
        // Unquoted identifiers are stored uppercase by Firebird, so lookups must
        // be uppercased even when uppercase_identifiers is not enabled.
        config()->set('database.connections.fbunquoted', array_merge(
            config('database.connections.firebird'),
            ['quote_identifiers' => false, 'uppercase_identifiers' => false]
        ));

        $schema = Schema::connection('fbunquoted');
        $schema->create('foo_edge_unquoted', function (Blueprint $table) {
            $table->integer('id');
        });

        $this->assertTrue($schema->hasTable('foo_edge_unquoted'));
        $this->assertSame(0, DB::connection('fbunquoted')->table('foo_edge_unquoted')->count());

        $schema->dropIfExists('foo_edge_unquoted');
        DB::purge('fbunquoted');

        $this->assertFalse($this->relationExists('foo_edge_unquoted'));
    }

    #[Test]
    public function it_sees_and_drops_global_temporary_tables()
    {
        Schema::create('foo_edge_gtt', function (Blueprint $table) {
            $table->temporary();
            $table->integer('id');
        });

        $this->assertTrue(Schema::hasTable('foo_edge_gtt'));

        Schema::dropIfExists('foo_edge_gtt');

        $this->assertFalse($this->relationExists('foo_edge_gtt'));
    }

    #[Test]
    public function it_changes_a_column_to_a_timestamp_with_use_current()
    {
        Schema::create('foo_edge_change', function (Blueprint $table) {
            $table->integer('id');
            $table->timestamp('cuando')->nullable();
        });

        Schema::table('foo_edge_change', function (Blueprint $table) {
            $table->timestamp('cuando')->nullable()->useCurrent()->change();
        });

        DB::table('foo_edge_change')->insert(['id' => 1]);

        $this->assertNotNull(DB::table('foo_edge_change')->value('cuando'));
    }

    #[Test]
    public function it_refuses_to_change_a_column_to_an_enum_with_a_clear_message()
    {
        Schema::create('foo_edge_change', function (Blueprint $table) {
            $table->integer('id');
            $table->string('estado', 20)->nullable();
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('enum');

        Schema::table('foo_edge_change', function (Blueprint $table) {
            $table->enum('estado', ['x', 'y'])->nullable()->change();
        });
    }

    #[Test]
    public function it_reports_scaled_and_zero_scale_numerics_as_decimal()
    {
        if ((string) DB::connection()->getConfig('dialect') === '1') {
            $this->markTestSkipped('Dialect 1 stores large numerics as double precision.');
        }

        $wide = DB::connection()->isServerVersionAtLeast('4.0');

        Schema::create('foo_edge_decimal', function (Blueprint $table) use ($wide) {
            $table->decimal('entero', 10, 0)->nullable();
            $table->decimal('chico', 9, 2)->nullable();

            if ($wide) {
                $table->decimal('grande', 20, 2)->nullable();
            }
        });

        $types = collect(Schema::getColumns('foo_edge_decimal'))->pluck('type_name', 'name');

        $this->assertSame('decimal', $types['entero']);
        $this->assertSame('decimal', $types['chico']);

        if ($wide) {
            $this->assertSame('decimal', $types['grande']);
        }
    }

    #[Test]
    public function it_changes_the_nullability_of_text_and_double_columns()
    {
        // The introspection reports "blob" and "double" while the grammar
        // writes "BLOB SUB_TYPE TEXT" and "DOUBLE PRECISION"; the mismatch
        // emitted an ALTER TYPE that Firebird rejects for BLOB columns (-607).
        Schema::create('foo_edge_change', function (Blueprint $table) {
            $table->integer('id');
            $table->text('notas');
            $table->double('importe');
        });

        Schema::table('foo_edge_change', function (Blueprint $table) {
            $table->text('notas')->nullable()->change();
            $table->double('importe')->nullable()->change();
        });

        $columns = collect(Schema::getColumns('foo_edge_change'))->keyBy('name');

        $this->assertTrue($columns['notas']['nullable']);
        $this->assertTrue($columns['importe']['nullable']);
    }

    #[Test]
    public function it_reports_columns_of_a_not_null_domain_as_not_nullable()
    {
        $dialectOne = (string) DB::connection()->getConfig('dialect') === '1';

        DB::statement('create domain D_EDGE_NOT_NULL as integer not null');
        DB::statement($dialectOne
            ? 'create table FOO_EDGE_DOMAIN (X D_EDGE_NOT_NULL, Y INTEGER)'
            : 'create table "foo_edge_domain" ("x" D_EDGE_NOT_NULL, "y" INTEGER)');

        $columns = collect(Schema::getColumns('foo_edge_domain'))->keyBy('name');

        $this->assertFalse($columns['x']['nullable']);
        $this->assertTrue($columns['y']['nullable']);
    }

    #[Test]
    public function it_checks_table_existence_without_a_boolean_select()
    {
        // Firebird 2.5 has no BOOLEAN, so "select exists(...)" is a syntax error there.
        $connection = new FirebirdConnection(
            fn () => throw new RuntimeException('This test must not connect to Firebird.'),
            '',
            '',
            ['server_version' => '2.5.9']
        );
        $connection->useDefaultSchemaGrammar();

        $sql = $connection->getSchemaGrammar()->compileTableExists(null, 'clientes');

        $this->assertStringNotContainsStringIgnoringCase('select exists', $sql);
        $this->assertStringContainsString('rdb$relations', $sql);
    }
}
