<?php

namespace Benson\LaravelFirebird\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

class ConcurrencyConflictTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.fbsecond', config('database.connections.firebird'));

        Schema::dropIfExists('foo_conflict');
        Schema::create('foo_conflict', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->integer('valor');
        });
        DB::table('foo_conflict')->insert(['id' => 1, 'valor' => 0]);
    }

    protected function tearDown(): void
    {
        try {
            DB::connection('fbsecond')->rollBack();
        } catch (\Throwable) {
            //
        }

        DB::purge('fbsecond');
        Schema::dropIfExists('foo_conflict');

        parent::tearDown();
    }

    #[Test]
    public function it_treats_a_real_update_conflict_as_a_concurrency_error()
    {
        $second = DB::connection('fbsecond');

        // The second connection takes its snapshot first; the default one then
        // updates and commits the row. Updating it from the old snapshot is an
        // update conflict, reported at once because nothing is left to wait for.
        $second->beginTransaction();
        $second->table('foo_conflict')->where('id', 1)->value('valor');

        DB::table('foo_conflict')->where('id', 1)->update(['valor' => 1]);

        $conflict = null;

        try {
            $second->table('foo_conflict')->where('id', 1)->update(['valor' => 2]);
        } catch (QueryException $exception) {
            $conflict = $exception;
        }

        if ($conflict === null) {
            $this->markTestSkipped('The transaction isolation did not produce an update conflict.');
        }

        $detect = (new \ReflectionMethod($second, 'causedByConcurrencyError'))->getClosure($second);

        $this->assertTrue($detect($conflict), $conflict->getMessage());
    }
}
