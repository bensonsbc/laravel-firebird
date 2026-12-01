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
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('foo_exists');

        parent::tearDown();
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
}
