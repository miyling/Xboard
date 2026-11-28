<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TrafficAuditPrune extends Command
{
    protected $signature = 'traffic-audit:prune';
    protected $description = '分批清理过期的宿主机和代理流量明细';

    public function handle(): int
    {
        $hour = intdiv(now()->timestamp, 3600) * 3600;
        $hostCutoff = $hour - config('traffic_audit.host_days') * 86400;
        $peerCutoff = $hour - min(config('traffic_audit.host_days'), config('traffic_audit.peer_days')) * 86400;
        $dayCutoff = now()->startOfDay()->subDays(config('traffic_audit.proxy_days') - 1)->toDateString();
        $removed = $this->prune('v2_traffic_audit_peer_hour', 'hour_start', $peerCutoff, 1000);
        // 清理父表时服务、端口和剩余对端数据由外键一起清理。
        $removed += $this->prune('v2_traffic_audit_hour', 'hour_start', $hostCutoff, 64);
        $removed += $this->prune('v2_traffic_proxy_machine_node_hour', 'hour_start', $hostCutoff, 1000);
        $removed += $this->prune('v2_traffic_proxy_day', 'stat_date', $dayCutoff, 1000);
        $this->line("已清理 {$removed} 行过期明细（不含级联子行）");

        return self::SUCCESS;
    }

    private function prune(string $table, string $column, int|string $cutoff, int $limit): int
    {
        $total = 0;
        do {
            $deleted = DB::table($table)->where($column, '<', $cutoff)->orderBy($column)->limit($limit)->delete();
            $total += $deleted;
        } while ($deleted === $limit);

        return $total;
    }
}
