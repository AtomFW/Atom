<?php

declare(strict_types=1);

use Atom\DataBase\Schema\SchemaBuilder;
use Atom\DataBase\Schema\SchemaMigration;
use Atom\DataBase\Schema\TableDefinition;

return new class implements SchemaMigration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->createTable('profiler_traces', static function (TableDefinition $table): void {
            $table->id();
            $table->string('trace_id', 64)->unique();
            $table->string('http_method', 16);
            $table->string('request_url', 512);
            $table->integer('status_code')->default(200);
            $table->bigInteger('total_duration_ns');
            $table->bigInteger('cpu_total_us')->default(0);
            $table->bigInteger('memory_peak_bytes')->default(0);
            $table->bigInteger('disk_io_bytes')->default(0);
            $table->integer('bottleneck_count')->default(0);
            $table->text('timonix_cloud_json');
            $table->string('created_at', 32);
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropTable('profiler_traces');
    }
};
