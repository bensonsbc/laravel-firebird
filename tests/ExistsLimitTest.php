<?php

namespace Benson\LaravelFirebird\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

class ExistsLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('foo_exists');
        Schema::create('foo_exists', function (Blueprint $table) {
            $table->integer('id');
        });

        DB::table('foo_exists')->insert([['id' => 1], ['id' => 2], ['id' => 3]]);

        Schema::dropIfExists('foo_exists_child');
        Schema::create('foo_exists_child', function (Blueprint $table) {
            $table->integer('id');
            $table->integer('parent_id');
        });

        DB::table('foo_exists_child')->insert([['id' => 10, 'parent_id' => 1], ['id' => 11, 'parent_id' => 2]]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('foo_exists_child');
        Schema::dropIfExists('foo_exists');

        parent::tearDown();
    }

    #[Test]
    public function it_honors_offset_and_limit_in_exists_with_a_join_and_no_select()
    {
        // Both tables have an "id" column: "select *" in the derived table
        // would repeat it, which Firebird rejects.
        $joined = fn () => DB::table('foo_exists')->join('foo_exists_child', 'foo_exists_child.parent_id', '=', 'foo_exists.id');

        $this->assertTrue($joined()->limit(1)->exists());
        $this->assertTrue($joined()->offset(1)->exists());
        $this->assertFalse($joined()->offset(2)->exists());
        $this->assertTrue($joined()->where('foo_exists_child.id', '>', 10)->orderBy('foo_exists.id')->limit(1)->exists());
        $this->assertFalse($joined()->where('foo_exists_child.id', '>', 10)->offset(1)->exists());
    }

    #[Test]
    public function it_keeps_select_bindings_out_of_a_limited_exists()
    {
        // The projection is replaced inside the derived table, so its bindings
        // must not be sent.
        $this->assertTrue(DB::table('foo_exists')->selectRaw('id + ? as next_id', [1])->where('id', '>', 1)->limit(1)->exists());
    }

    #[Test]
    public function it_honors_offset_and_limit_in_exists()
    {
        $this->assertTrue(DB::table('foo_exists')->exists());
        $this->assertTrue(DB::table('foo_exists')->offset(2)->exists());
        $this->assertFalse(DB::table('foo_exists')->offset(3)->exists());
        $this->assertFalse(DB::table('foo_exists')->offset(10)->exists());
        $this->assertFalse(DB::table('foo_exists')->limit(0)->exists());
        $this->assertTrue(DB::table('foo_exists')->limit(1)->exists());
    }

    #[Test]
    public function it_keeps_the_bindings_of_a_limited_exists()
    {
        $this->assertTrue(DB::table('foo_exists')->where('id', '>', 1)->orderBy('id')->offset(1)->exists());
        $this->assertFalse(DB::table('foo_exists')->where('id', '>', 1)->offset(2)->exists());
    }

    #[Test]
    public function it_checks_exists_with_an_offset_and_an_order_on_a_select_alias()
    {
        // The constant projection drops the select alias, so the order must
        // not reach the derived table (it does not change the result).
        $query = fn () => DB::table('foo_exists')->selectRaw('id + 1 as next_id')->orderBy('next_id');

        $this->assertTrue($query()->offset(2)->exists());
        $this->assertFalse($query()->offset(3)->exists());
        $this->assertTrue(DB::table('foo_exists')->orderByRaw('case when '.DB::getQueryGrammar()->wrap('id').' = ? then 0 else 1 end', [3])->offset(1)->limit(1)->exists());
    }
}
