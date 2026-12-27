<?php

declare(strict_types=1);

use Atom\DataBase\Schema\Collation;
use Atom\DataBase\Schema\ColumnKind;
use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    /** Values stored by older versions of Atom for the first server and what they were meant to be */
    private const array FIRST_SERVER = [
        'location_id' => [13, 0],
        'provider_id' => [120, 123],
        'environment_id' => [0, 16],
        'main_service_type_id' => [120, 114],
        'server_role_id' => [0, 19],
        'type_id' => [1, 94],
    ];

    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('servers', static function (TableDefinition $table): void {
            $table->comment('Registry of all servers/instances');
            $table->id(ColumnKind::MediumInteger);
            $table->binary('server_uuid', 16)->comment('UUID_TO_BIN(uuid())');
            $table->string('hostname')->collation(Collation::Insensitive)->comment('server hostname');
            $table->string('os_name', 100)->comment('os name server');
            $table->string('os_version', 25)->comment('os version');
            $table->varBinary('ip_address', 16)->comment('INET6_ATON() – IPv4 and IPv6');
            $table->smallInteger('location_id')->unsigned()->comment('where the server is located | id from allowed_values');
            $table->smallInteger('provider_id')->unsigned()->default(123)->comment('self_hosted, ovh, google, aws, azure, jbm, oracle... | id from allowed_values');
            $table->tinyInteger('is_active')->unsigned()->default(1)->comment('1 = active, 0 = inactive');
            $table->smallInteger('environment_id')->unsigned()->default(16)->comment('\'production\',\'staging\',\'development\',\'testing\', 0 = debug | id from allowed_values');
            $table->smallInteger('main_service_type_id')->unsigned()->default(114)->comment('php-fpm, nginx, mysql, redis, backup, etc. | id from allowed_values');
            $table->smallInteger('server_role_id')->unsigned()->default(19)->comment('\'primary\',\'secondary\',\'backup\',\'worker\',\'storage\',\'monitoring\',\'cdn_edge\',\'backup_only\',\'database_only\', 0 = primary | id from allowed_values');
            $table->smallInteger('cpu_cores')->unsigned()->nullable()->comment('how many processor cores does the server have');
            $table->bigInteger('total_ram_mb')->unsigned()->nullable()->comment('how much RAM capacity the server has in MB');
            $table->bigInteger('total_disk_gb')->unsigned()->nullable()->comment('how many disks does the server have in maximum capacity in GB');
            $table->decimal('cpu_load', 5, 2)->nullable()->comment('load average 1-min or % of usage');
            $table->bigInteger('used_ram_mb')->unsigned()->nullable()->comment('how much RAM capacity the server currently has in MB');
            $table->bigInteger('used_disk_gb')->unsigned()->nullable()->comment('how much disk space is currently used on the server in GB');
            $table->smallInteger('type_id')->unsigned()->default(94)->comment('dedicated, vps, container, other, 0 = dedicated | id from allowed_values');
            $table->bigInteger('user_id')->unsigned()->default(0)->comment('who added, 0 = atom');
            $table->dateTime('last_online_at')->useCurrent()->comment('UTC time when the server was last active');
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('time when the data was updated');
            $table->dateTime('added_at')->useCurrent()->comment('UTC time when the entry was added');
            $table->string('description', 4096)->nullable()->comment('description of what the server is for, etc.');
            $table->json('metadata')->nullable()->comment('other servers data');
        });

        $schema->addUnique('servers', ['server_uuid'], '{{prefix}}ux_server_uuid');
        $schema->addIndex('servers', ['ip_address'], '{{prefix}}ix_ip_address');
        $schema->addIndex('servers', ['provider_id', 'is_active'], '{{prefix}}ix_provider_active');
        $schema->addIndex('servers', ['server_role_id', 'environment_id'], '{{prefix}}ix_role_environment');
        $schema->addIndex('servers', ['last_online_at'], '{{prefix}}ix_last_online');
        $schema->addIndex('servers', ['updated_at' => \SortDirection::Descending], '{{prefix}}ix_updated_at');

        // One user may add many servers; older databases allowed only one.
        $schema->addIndex('servers', ['user_id'], '{{prefix}}ix_servers_user');
        $schema->dropIndexes('servers', '{{prefix}}at_user_id');

        // Only a row that nobody has changed since it was added.
        $schema->updateRows(
            'servers',
            \array_map(static fn(array $ids): int => $ids[1], self::FIRST_SERVER),
            ['id' => 1, ...\array_map(static fn(array $ids): int => $ids[0], self::FIRST_SERVER)],
        );
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('servers');
    }
};
