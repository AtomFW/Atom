<?php

declare(strict_types=1);

use Atom\DataBase\Schema\ColumnKind;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('connections_banned', static function (TableDefinition $table): void {
            $table->comment('banned IP, fingerprint, behavior patterns, temporary block');
            $table->id(ColumnKind::Integer);
            $table->smallInteger('entity_type_id')->unsigned()->comment('ID type/ banned type, target (ip, fingerprint, atc) | id from allowed_values');
            $table->string('entity_value', 512)->comment('IP, fingerprint hash, regex pattern, CIDR etc.');
            $table->flag('is_permanent')->storedNullStateOf('expires_at')->comment('indicates whether a given connection is permanently blocked');
            $table->flag('is_bot')->default(0)->comment('indicates whether the connection points to a bot');
            $table->tinyInteger('risk_level')->unsigned()->default(80)->comment('0–100 how sure we are that it\'s a bot/malicious');
            $table->smallInteger('ban_reason_id')->unsigned()->default(107)->comment('what type of detection is automatic, manual.... | id from allowed_values');
            $table->string('source', 64)->comment('atom detection, internal heuristics, manual, honeypot...');
            $table->flag('full_speech')->default(1)->comment('decides whether the string should be matched or only appear');
            $table->bigInteger('user_id')->unsigned()->nullable()->comment('user id from user table');
            $table->bigInteger('created_by_id')->default(0)->comment('admin username or system | id from users table');
            $table->binary('entity_hash', 32)->storedSha256Of('entity_value')->comment('whether a given signature is permanently banned');
            $table->mediumInteger('server_id')->unsigned()->comment('atom server id from servers table');
            $table->dateTime('banned_at')->useCurrent()->comment('banned since');
            $table->dateTime('expires_at')->nullable()->comment('NULL = permanent ban');
            $table->json('metadata')->nullable()->comment('e.g. number of requests, country, last 5 tracks, CF score etc.');
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('connections_banned');
    }
};
