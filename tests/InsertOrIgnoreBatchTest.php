<?php

namespace Benson\LaravelFirebird\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

class InsertOrIgnoreBatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('foo_mut_child');
        Schema::dropIfExists('foo_mut');
        Schema::create('foo_mut', function (Blueprint $table) {
            $table->integer('id');
            $table->integer('flags');
            $table->string('name', 20)->nullable();
        });
        Schema::create('foo_mut_child', function (Blueprint $table) {
            $table->integer('id');
            $table->integer('mut_id');
        });

        DB::table('foo_mut')->insert(array_map(fn ($i) => ['id' => $i, 'flags' => $i, 'name' => "n{$i}"], range(1, 5)));
        DB::table('foo_mut_child')->insert(array_map(fn ($i) => ['id' => $i, 'mut_id' => $i], range(1, 5)));
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('foo_mut_child');
        Schema::dropIfExists('foo_mut');

        parent::tearDown();
    }

    protected function wrapId(): string
    {
        return DB::getQueryGrammar()->wrap('id');
    }

    protected function ids(): array
    {
        return DB::table('foo_mut')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    #[Test]
    public function it_inserts_or_ignores_rows_with_different_expressions()
    {
        DB::table('foo_mut')->delete();

        DB::table('foo_mut')->insertOrIgnore([
            ['id' => 1, 'flags' => DB::raw('10'), 'name' => 'a'],
            ['id' => 2, 'flags' => DB::raw('20'), 'name' => 'b'],
            ['id' => 3, 'flags' => 30, 'name' => 'c'],
        ]);

        $this->assertSame([10, 20, 30], DB::table('foo_mut')->orderBy('id')->pluck('flags')->map(fn ($f) => (int) $f)->all());
    }
}
