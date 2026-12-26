<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('content_translations', static function (TableDefinition $table): void {
            $table->comment('Content of other tables in further languages, such as names of products');
            $table->id();
            $table->string('table_name', 64)->collation(Collation::Ascii);
            $table->string('row_id', 64)->collation(Collation::Ascii)->comment('primary key of the row');
            $table->string('field_name', 64)->collation(Collation::Ascii);
            $table->string('locale', 20)->collation(Collation::Ascii)->comment('en, pt-BR...');
            $table->text('value');
            $table->string('source_hash', 32)->collation(Collation::Ascii)->comment('xxh128 of the original text when it was translated');
            $table->bigInteger('updated_by')->unsigned()->nullable()->comment('id from users table, NULL = terminal or code');
            $table->bigInteger('updated_at')->unsigned()->comment('Unix time');
            $table->unique(['table_name', 'row_id', 'field_name', 'locale'], '{{prefix}}ux_content_translation');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('content_translations');
    }
};
