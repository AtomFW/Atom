<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('connections', static function (TableDefinition $table): void {
            $table->comment('all requests made to servers');
            $table->collation(Collation::Insensitive);
            $table->id()->comment('unique id');
            $table->varBinary('ip', 16)->comment('connection ip');
            $table->string('isp')->comment('internet provider');
            $table->char('lang', 2)->collation(Collation::Binary)->comment('connection language');
            $table->string('city', 100)->comment('city name');
            $table->string('country', 100)->comment('country connection');
            $table->string('user_agent', 300)->comment('user agent http');
            $table->string('browser_sec', 100)->collation(Collation::Binary)->nullable()->comment('date browser (HTTP_SEC_CH_UA)');
            $table->point('coordinates')->comment('connection coordinates');
            $table->mediumInteger('area_code')->nullable()->comment('area code connection');
            $table->mediumInteger('dma_code')->nullable()->comment('region code');
            $table->mediumInteger('region')->comment('id region');
            $table->string('unique_id', 30)->collation(Collation::Ascii)->comment('unique id connection');
            $table->mediumInteger('server_id')->unsigned()->comment('atom server id from servers table');
            $table->dateTime('datetime', 0)->useCurrent()->comment('datetime added');
            $table->json('raw_details')->nullable()->comment('other connection data');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('connections');
    }
};
