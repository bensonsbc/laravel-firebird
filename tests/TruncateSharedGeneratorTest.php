<?php

namespace Benson\LaravelFirebird\Tests;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class TruncateSharedGeneratorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->dropObjects();

        DB::statement('create table FOO_TSG (ID integer)');
        DB::statement('create generator FOO_TSG_SEQ');
        DB::statement('create trigger FOO_TSG_BI for FOO_TSG active before insert position 0 as begin new.ID = gen_id(FOO_TSG_SEQ, 1); end');
        // A procedure may share the trigger's name (they live in separate
        // namespaces) and use the same generator.
        DB::statement('create procedure FOO_TSG_BI returns (N integer) as begin N = gen_id(FOO_TSG_SEQ, 1); suspend; end');
    }

    protected function tearDown(): void
    {
        $this->dropObjects();

        parent::tearDown();
    }

    protected function dropObjects(): void
    {
        foreach ([
            'select 1 from rdb$procedures where rdb$procedure_name = \'FOO_TSG_BI\'' => 'drop procedure FOO_TSG_BI',
            'select 1 from rdb$triggers where rdb$trigger_name = \'FOO_TSG_BI\'' => 'drop trigger FOO_TSG_BI',
            'select 1 from rdb$relations where rdb$relation_name = \'FOO_TSG\'' => 'drop table FOO_TSG',
            'select 1 from rdb$generators where rdb$generator_name = \'FOO_TSG_SEQ\'' => 'drop generator FOO_TSG_SEQ',
        ] as $exists => $drop) {
            if (DB::select($exists)) {
                DB::statement($drop);
            }
        }
    }

    protected function generatorValue(): int
    {
        return (int) array_values((array) DB::selectOne('select gen_id(FOO_TSG_SEQ, 0) as N from rdb$database'))[0];
    }

    #[Test]
    public function it_does_not_rewind_a_generator_shared_with_a_procedure_named_like_the_trigger()
    {
        DB::table('FOO_TSG')->insert([['ID' => null], ['ID' => null]]);
        $this->assertSame(2, $this->generatorValue());

        DB::table('FOO_TSG')->truncate();

        $this->assertSame(0, DB::table('FOO_TSG')->count());
        $this->assertSame(2, $this->generatorValue());
    }
}
