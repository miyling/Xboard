<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_traffic_audit_credential', function (Blueprint $table) {
            $table->foreignId('machine_id')->primary()->constrained('v2_server_machine')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->unsignedBigInteger('rotated_at');
        });

        Schema::create('v2_traffic_audit_hour', function (Blueprint $table) {
            $table->unsignedBigInteger('machine_id');
            $table->unsignedBigInteger('hour_start');
            $table->string('interface', 15);
            foreach (['rx_bytes', 'tx_bytes', 'syn_packets', 'rst_packets'] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
            $table->unsignedSmallInteger('covered_seconds');
            $table->json('flags');
            $table->char('payload_digest', 64);
            $table->unsignedBigInteger('received_at');
            $table->primary(['machine_id', 'hour_start']);
            $table->index(['hour_start', 'machine_id']);
        });

        foreach (['service', 'port', 'peer'] as $dimension) {
            Schema::create("v2_traffic_audit_{$dimension}_hour", function (Blueprint $table) use ($dimension) {
                $table->unsignedBigInteger('machine_id');
                $table->unsignedBigInteger('hour_start');
                $key = ['machine_id', 'hour_start'];
                if ($dimension === 'port') {
                    $table->string('protocol', 3);
                    $table->unsignedSmallInteger('port');
                    array_push($key, 'protocol', 'port');
                } else {
                    $key[] = 'label';
                    $table->string('label', $dimension === 'peer' ? 45 : 200);
                }
                $table->unsignedBigInteger('rx_bytes');
                $table->unsignedBigInteger('tx_bytes');
                $table->primary($key, "traffic_audit_{$dimension}_pk");
                $table->index(['hour_start', 'machine_id'], "traffic_audit_{$dimension}_time_idx");
                $table->foreign(['machine_id', 'hour_start'], "traffic_audit_{$dimension}_hour_fk")
                    ->references(['machine_id', 'hour_start'])->on('v2_traffic_audit_hour')->cascadeOnDelete();
            });
        }

        Schema::create('v2_traffic_proxy_machine_node_hour', function (Blueprint $table) {
            $table->unsignedBigInteger('machine_id');
            $table->unsignedBigInteger('hour_start');
            $table->unsignedBigInteger('server_id');
            $table->boolean('verified');
            $this->proxyCounters($table);
            $table->primary(['machine_id', 'hour_start', 'server_id', 'verified'], 'traffic_proxy_machine_hour_pk');
            $table->index(['hour_start', 'machine_id'], 'traffic_proxy_machine_hour_time_idx');
        });

        Schema::create('v2_traffic_proxy_day', function (Blueprint $table) {
            $table->date('stat_date');
            $table->integer('user_id');
            $table->unsignedBigInteger('server_id');
            $this->proxyCounters($table);
            $table->primary(['stat_date', 'user_id', 'server_id']);
            $table->index(['user_id', 'stat_date', 'server_id'], 'traffic_proxy_user_day_idx');
            $table->index(['server_id', 'stat_date', 'user_id'], 'traffic_proxy_server_day_idx');
            $table->foreign('user_id')->references('id')->on('v2_user')->cascadeOnDelete();
        });

        Schema::create('v2_traffic_proxy_cursor', function (Blueprint $table) {
            $table->unsignedSmallInteger('shard')->primary();
            $table->string('generation', 32);
            $table->string('stream_id', 41);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_traffic_proxy_cursor');
        Schema::dropIfExists('v2_traffic_proxy_day');
        Schema::dropIfExists('v2_traffic_proxy_machine_node_hour');
        foreach (['peer', 'port', 'service'] as $dimension) {
            Schema::dropIfExists("v2_traffic_audit_{$dimension}_hour");
        }
        Schema::dropIfExists('v2_traffic_audit_hour');
        Schema::dropIfExists('v2_traffic_audit_credential');
    }

    private function proxyCounters(Blueprint $table): void
    {
        foreach (['raw_u', 'raw_d', 'rated_u', 'rated_d'] as $column) {
            $table->unsignedBigInteger($column);
        }
    }
};
