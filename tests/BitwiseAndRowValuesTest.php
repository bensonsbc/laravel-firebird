<?php

namespace Benson\LaravelFirebird\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class BitwiseAndRowValuesTest extends TestCase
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
    public function it_filters_with_bitwise_operators()
    {
        $this->assertSame(2, DB::table('foo_mut')->where('flags', '&', 4)->count());
        $this->assertSame(5, DB::table('foo_mut')->where('flags', '|', 0)->count());
        $this->assertSame(4, DB::table('foo_mut')->where('flags', '^', 1)->count());
        $this->assertSame(5, DB::table('foo_mut')->where('flags', '<<', 1)->count());
        $this->assertSame(2, DB::table('foo_mut')->where('flags', '>>', 2)->count());
        $this->assertSame(4, DB::table('foo_mut')->where('flags', '&~', 1)->count());
        $this->assertSame(3, DB::table('foo_mut')->where('flags', '&', 4)->orWhere('id', 1)->count());
    }

    #[Test]
    public function it_filters_havings_with_bitwise_operators()
    {
        $groups = DB::table('foo_mut')->select('flags')->groupBy('flags')->having('flags', '&', 1)->get();

        $this->assertCount(3, $groups);
    }

    #[Test]
    public function it_compares_row_values_for_equality()
    {
        $this->assertSame(1, DB::table('foo_mut')->whereRowValues(['id', 'flags'], '=', [2, 2])->count());
        $this->assertSame(0, DB::table('foo_mut')->whereRowValues(['id', 'flags'], '=', [2, 3])->count());
        $this->assertSame(4, DB::table('foo_mut')->whereRowValues(['id', 'flags'], '<>', [2, 2])->count());
        $this->assertSame(5, DB::table('foo_mut')->whereRowValues(['id', 'name'], '!=', [2, 'other'])->count());
    }

    #[Test]
    public function it_rejects_ordering_row_value_comparisons()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('row value comparisons');

        DB::table('foo_mut')->whereRowValues(['id', 'flags'], '>', [2, 2])->toSql();
    }
}
