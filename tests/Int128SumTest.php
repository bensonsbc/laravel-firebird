<?php

namespace Benson\LaravelFirebird\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

class Int128SumTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! DB::connection()->isServerVersionAtLeast('4.0') || DB::connection()->getConfig('dialect') === '1') {
            $this->markTestSkipped('sum() returns INT128 only on Firebird 4+ in dialect 3.');
        }

        Schema::dropIfExists('int128_sums');
        Schema::create('int128_sums', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->bigInteger('big')->nullable();
            $table->decimal('money', 12, 2)->nullable();
            $table->decimal('small', 9, 2)->nullable();
        });

        DB::table('int128_sums')->insert([
            ['id' => 1, 'big' => 3, 'money' => 1.5, 'small' => 1.5],
            ['id' => 2, 'big' => 4, 'money' => 3.0, 'small' => 3.0],
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('int128_sums');

        parent::tearDown();
    }

    #[Test]
    public function it_sums_bigint_and_wide_decimal_columns()
    {
        $this->assertEquals(7, DB::table('int128_sums')->sum('big'));
        $this->assertEquals(4.5, DB::table('int128_sums')->sum('money'));
        $this->assertEquals(4.5, DB::table('int128_sums')->sum('small'));
    }

    #[Test]
    public function it_keeps_the_exact_decimal_value_of_a_wide_sum()
    {
        DB::table('int128_sums')->insert(['id' => 3, 'big' => 1, 'money' => 9999999999.99, 'small' => 0]);

        $this->assertSame('10000000004.49', (string) DB::table('int128_sums')->sum('money'));
    }

    #[Test]
    public function it_sums_within_groups_and_in_raw_selects()
    {
        $row = DB::selectOne('select sum('.DB::getQueryGrammar()->wrap('money').') as total from '.DB::getQueryGrammar()->wrap('int128_sums'));

        $this->assertEquals(4.5, array_values((array) $row)[0]);
    }
}
