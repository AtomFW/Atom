<?php

declare(strict_types=1);

use Atom\DataBase\Schema\ColumnKind;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\ServerColumn;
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
            ServerColumn::add($table);
            $table->dateTime('banned_at')->useCurrent()->comment('banned since');
            $table->dateTime('expires_at')->nullable()->comment('NULL = permanent ban');
            $table->json('metadata')->nullable()->comment('e.g. number of requests, country, last 5 tracks, CF score etc.');
        });

        ServerColumn::replaceServerId($schema, 'connections_banned', '{{prefix}}connections_banned_ibfk_2');

        $schema->addUnique('connections_banned', ['entity_type_id', 'entity_hash'], '{{prefix}}ux_entity');
        $schema->addIndex('connections_banned', ['expires_at'], '{{prefix}}ix_expires_at');
        $schema->addIndex('connections_banned', ['banned_at' => \SortDirection::Descending], '{{prefix}}ix_banned_at');
        $schema->addIndex('connections_banned', ['is_bot', 'ban_reason_id'], '{{prefix}}ix_is_bot_reason');

        // One user may have many bans; older databases allowed only one.
        $schema->addIndex('connections_banned', ['user_id'], '{{prefix}}ix_banned_user');
        $schema->dropIndexes('connections_banned', '{{prefix}}cb_user_id');
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('connections_banned');
    }
};
