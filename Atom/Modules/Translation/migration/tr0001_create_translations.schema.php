<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('translations', static function (TableDefinition $table): void {
            $table->comment('Texts changed in the application; the others are in resources/lang');
            $table->id();
            $table->string('locale', 20)->collation(Collation::Ascii)->comment('pl, en, pt-BR...');
            $table->string('text_key', 190)->collation(Collation::Ascii)->comment('cart.title');
            $table->text('value')->comment('JSON: a text, or forms for numbers');
            $table->bigInteger('updated_by')->unsigned()->nullable()->comment('id from users table, NULL = terminal or code');
            $table->bigInteger('updated_at')->unsigned()->comment('Unix time');
            $table->unique(['locale', 'text_key'], '{{prefix}}ux_translation');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('translations');
    }
};
