<?php

namespace App\Services\Traffic;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HostTrafficQuery
{
    public const WINDOWS = ['24h' => 24, '48h' => 48, '7d' => 168, '30d' => 720, '90d' => 2160];
    private const SERIES = [
        'rx_bytes', 'tx_bytes', 'syn_packets', 'rst_packets',
        'proxy_raw_bytes', 'proxy_rated_bytes', 'proxy_configured_raw_bytes', 'proxy_configured_rated_bytes',
    ];

    public function summary(int $machineId, string $window): array
    {
        [$from, $to] = $this->range($window, config('traffic_audit.host_days'));
        $timezone = config('app.timezone');
        $byDay = self::WINDOWS[$window] > 48;
        $network = $this->forMachine('v2_traffic_audit_hour', $machineId, $from, $to)
            ->get(['hour_start', 'rx_bytes', 'tx_bytes', 'syn_packets', 'rst_packets', 'covered_seconds', 'flags'])
            ->keyBy('hour_start');
        $proxy = $this->forMachine('v2_traffic_proxy_machine_node_hour', $machineId, $from, $to)
            ->select('hour_start', 'verified')
            ->selectRaw('SUM(raw_u) + SUM(raw_d) as raw, SUM(rated_u) + SUM(rated_d) as rated')
            ->groupBy('hour_start', 'verified')->get()->groupBy('hour_start');

        $series = [];
        for ($hour = $from; $hour < $to; $hour += 3600) {
            $at = $byDay ? Carbon::createFromTimestamp($hour, $timezone)->startOfDay()->timestamp : $hour;
            $series[$at] ??= ['at' => $at, 'hours' => 0, 'covered_hours' => 0, 'proxy_covered_hours' => 0, 'flags' => []]
                + array_fill_keys(self::SERIES, null);
            $bucket = &$series[$at];
            $bucket['hours']++;
            if ($sample = $network->get($hour)) {
                foreach (['rx_bytes', 'tx_bytes', 'syn_packets', 'rst_packets'] as $counter) {
                    if ($sample->$counter !== null) {
                        $bucket[$counter] = ($bucket[$counter] ?? 0) + (int) $sample->$counter;
                    }
                }
                if ($sample->rx_bytes !== null && $sample->tx_bytes !== null && (int) $sample->covered_seconds === 3600) {
                    $bucket['covered_hours']++;
                }
                foreach (json_decode($sample->flags, true, 8, JSON_THROW_ON_ERROR) as $flag) {
                    $bucket['flags'][$flag] = true;
                }
            }
            foreach ($proxy->get($hour, []) as $report) {
                $verified = in_array($report->verified, [true, 1, '1', 't'], true);
                $prefix = $verified ? 'proxy_' : 'proxy_configured_';
                $bucket["{$prefix}raw_bytes"] = ($bucket["{$prefix}raw_bytes"] ?? 0) + (int) $report->raw;
                $bucket["{$prefix}rated_bytes"] = ($bucket["{$prefix}rated_bytes"] ?? 0) + (int) $report->rated;
                if ($verified) {
                    $bucket['proxy_covered_hours']++;
                }
            }
            unset($bucket);
        }

        foreach ($series as &$bucket) {
            $comparable = $bucket['covered_hours'] === $bucket['hours'] && $bucket['proxy_covered_hours'] === $bucket['hours'];
            $bucket['difference_bytes'] = $comparable
                ? (string) ($bucket['rx_bytes'] + $bucket['tx_bytes'] - $bucket['proxy_raw_bytes'])
                : null;
            foreach (self::SERIES as $counter) {
                if ($bucket[$counter] !== null) {
                    $bucket[$counter] = (string) $bucket[$counter];
                }
            }
            $bucket['flags'] = array_keys($bucket['flags']);
        }
        unset($bucket);

        return ['timezone' => $timezone, 'from' => $from, 'to' => $to, 'granularity' => $byDay ? 'day' : 'hour', 'series' => array_values($series)];
    }

    public function rankings(int $machineId, string $window, string $dimension): array
    {
        $peer = $dimension === 'peer';
        [$from, $to] = $this->range($window, min(config('traffic_audit.host_days'), $peer ? config('traffic_audit.peer_days') : 90));
        $table = match ($dimension) {
            'unit' => 'v2_traffic_audit_service_hour',
            'port' => 'v2_traffic_audit_port_hour',
            'peer' => 'v2_traffic_audit_peer_hour',
            default => throw ValidationException::withMessages(['dimension' => '排行维度无效']),
        };
        $query = $this->forMachine($table, $machineId, $from, $to);
        $port = $dimension === 'port';
        $keys = $port ? ['protocol', 'port'] : ['label'];
        $query->select($keys)->groupBy($keys);
        $query->selectRaw('SUM(rx_bytes) as rx_bytes, SUM(tx_bytes) as tx_bytes')->orderByRaw('SUM(rx_bytes) + SUM(tx_bytes) DESC');
        foreach ($keys as $key) {
            $query->orderBy($key);
        }
        $rows = $query->limit(50)->get()->map(fn ($row) => [
            'label' => $port ? "{$row->protocol}/{$row->port}" : $row->label,
            'rx_bytes' => (string) $row->rx_bytes,
            'tx_bytes' => (string) $row->tx_bytes,
        ])->all();

        return ['from' => $from, 'to' => $to, 'approximate' => $peer, 'rows' => $rows];
    }

    private function range(string $window, int $retentionDays): array
    {
        if (!isset(self::WINDOWS[$window])) {
            throw ValidationException::withMessages(['window' => '时间范围无效']);
        }
        $to = intdiv(now()->timestamp, 3600) * 3600;
        return [$to - min(self::WINDOWS[$window], $retentionDays * 24) * 3600, $to];
    }

    private function forMachine(string $table, int $machineId, int $from, int $to): \Illuminate\Database\Query\Builder
    {
        return DB::table($table)->where('machine_id', $machineId)->where('hour_start', '>=', $from)->where('hour_start', '<', $to);
    }
}
