<?php

namespace Benson\LaravelFirebird\Tests;

use Benson\LaravelFirebird\Tests\Support\MigrateDatabase;
use Benson\LaravelFirebird\Tests\Support\MigrationState;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;

class DropAllTablesPrefixTest extends TestCase
{
    use MigrateDatabase;

    #[Test]
    #[RunInSeparateProcess]
    public function it_drops_all_tables_of_a_prefixed_connection()
    {
        // Catalog names already carry the table prefix; dropping them through
        // wrapTable() used to add it twice (DROP TABLE "app_app_...").
        config()->set('database.connections.fbprefix', array_merge(
            config('database.connections.firebird'),
            ['prefix' => 'app_']
        ));

        try {
            Schema::connection('fbprefix')->create('pfx_items', function (Blueprint $table) {
                $table->integer('id');
            });

            Schema::connection('fbprefix')->dropAllTables();

            // Read the catalog from a fresh connection: with snapshot isolation
            // (pdo_firebird on PHP 8.3) an open one still sees the old tables.
            DB::disconnect();

            $this->assertFalse($this->relationExists('app_pfx_items'));
            $this->assertFalse($this->relationExists('users'));
        } finally {
            DB::purge('fbprefix');
            DB::disconnect();

            $this->dropTables();
            $this->dropGenerators();
            $this->createTables();
            $this->dropProcedures();
            $this->createProcedures();

            MigrationState::$migrated = true;
        }
    }

    protected function relationExists($name)
    {
        $row = array_change_key_case((array) DB::selectOne(
            'select count(*) as found from rdb$relations where upper(trim(rdb$relation_name)) = ?',
            [strtoupper($name)]
        ));

        return (int) $row['found'] > 0;
    }
}
