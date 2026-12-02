<?php

namespace Benson\LaravelFirebird\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

class DialectOneDateTimeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('foo_d1_time');
        Schema::create('foo_d1_time', function (Blueprint $table) {
            $table->integer('id');
            $table->timestamp('momento')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('foo_d1_time');
        Schema::dropIfExists('foo_d1_tz');

        parent::tearDown();
    }

    protected function requireDialectOne(): void
    {
        if ((string) DB::connection()->getConfig('dialect') !== '1') {
            $this->markTestSkipped('This comparison path only exists in dialect 1.');
        }
    }

    #[Test]
    public function it_creates_time_zone_columns_in_any_dialect()
    {
        // Dialect 1 has no TIME type nor WITH TIME ZONE types, even on Firebird 4+.
        Schema::create('foo_d1_tz', function (Blueprint $table) {
            $table->integer('id');
            $table->timestampTz('ts')->nullable();
            $table->dateTimeTz('dt')->nullable();
            $table->timeTz('tt')->nullable();
        });

        DB::table('foo_d1_tz')->insert(['id' => 1]);

        $this->assertSame(1, DB::table('foo_d1_tz')->count());
    }

    #[Test]
    public function it_compares_the_time_of_a_date_time_string_in_dialect_1()
    {
        $this->requireDialectOne();

        DB::table('foo_d1_time')->insert(['id' => 1, 'momento' => '2026-11-16 10:30:45']);

        $this->assertSame(1, DB::table('foo_d1_time')->whereTime('momento', '2026-11-16 10:30:45')->count());
        // An ISO 8601 value with a zone suffix keeps its time part too.
        $this->assertSame(1, DB::table('foo_d1_time')->whereTime('momento', '2026-11-16T10:30:45Z')->count());
        $this->assertSame(1, DB::table('foo_d1_time')->whereTime('momento', '2026-11-16T10:30:45+03:00')->count());
    }

    #[Test]
    public function it_truncates_fractional_seconds_when_comparing_times_in_dialect_1()
    {
        $this->requireDialectOne();

        DB::table('foo_d1_time')->insert(['id' => 1, 'momento' => '2026-11-16 10:30:59.6']);

        // 10:30:59.6 is still 10:30:59, as PHP's floor() reads it; rounding
        // turned it into 10:31:00.
        $this->assertSame(1, DB::table('foo_d1_time')->whereTime('momento', '10:30:59')->count());
        $this->assertSame(0, DB::table('foo_d1_time')->whereTime('momento', '10:31:00')->count());
    }

    #[Test]
    public function it_compares_dates_and_times_with_expressions_in_dialect_1()
    {
        $this->requireDialectOne();

        DB::table('foo_d1_time')->insert(['id' => 1, 'momento' => DB::raw('current_timestamp')]);

        $this->assertSame(1, DB::table('foo_d1_time')->whereDate('momento', DB::raw('current_timestamp'))->count());
        $this->assertSame(1, DB::table('foo_d1_time')->whereTime('momento', '<=', DB::raw('current_timestamp'))->count());
    }
}
