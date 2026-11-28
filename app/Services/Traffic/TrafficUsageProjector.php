<?php

namespace App\Services\Traffic;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TrafficUsageProjector
{
    public const COUNTERS = ['raw_u', 'raw_d', 'rated_u', 'rated_d'];

    public function __construct(private TrafficUsageBuffer $buffer)
    {
    }

    /** 应用读取到的批次和 SQL 游标共同提交；并行读到同一批时只有一个提交者。 */
    public function flush(int $shard): int
    {
        $cursor = DB::table('v2_traffic_proxy_cursor')->where('shard', $shard)->first();
        $previousGeneration = $cursor->generation ?? '';
        $previousId = $cursor->stream_id ?? '0-0';
        $read = $this->buffer->read($shard, $previousGeneration, $previousId);
        if ($read === []) {
            return 0;
        }
        [$generation, $entries] = $read;
        if ($entries === []) {
            if ($generation === $previousGeneration) {
                $this->buffer->trim($shard, $generation, $previousId);
            }
            return 0;
        }

        $now = now();
        $minDay = $now->copy()->startOfDay()->subDays(config('traffic_audit.proxy_days') - 1)->toDateString();
        $minHour = intdiv($now->timestamp, 3600) * 3600 - config('traffic_audit.host_days') * 86400;
        $dayRows = [];
        $hourRows = [];
        foreach ($entries as [$lastId, $fields]) {
            [$server, $machine, $verified, $at, $rows] = json_decode($fields[1], true, 12, JSON_THROW_ON_ERROR);
            $day = Carbon::createFromTimestamp($at, config('app.timezone'))->toDateString();
            $hour = intdiv($at, 3600) * 3600;
            $hourKey = [
                'machine_id' => $machine,
                'hour_start' => $hour,
                'server_id' => $server,
                'verified' => (bool) $verified,
            ];
            foreach ($rows as [$user, $rawU, $rawD, $ratedU, $ratedD]) {
                $values = array_combine(self::COUNTERS, [$rawU, $rawD, $ratedU, $ratedD]);
                if ($day >= $minDay && ($rawU !== 0 || $rawD !== 0 || $ratedU !== 0 || $ratedD !== 0)) {
                    $dayKey = ['stat_date' => $day, 'user_id' => $user, 'server_id' => $server];
                    $this->add($dayRows, $dayKey, $values);
                }
                if ($machine > 0 && $hour >= $minHour) {
                    $this->add($hourRows, $hourKey, $values);
                }
            }
        }

        $applied = DB::transaction(function () use ($shard, $cursor, $previousGeneration, $previousId, $generation, $lastId, $dayRows, $hourRows) {
            $query = DB::table('v2_traffic_proxy_cursor');
            $next = ['generation' => $generation, 'stream_id' => $lastId];
            $advanced = $cursor === null
                ? $query->insertOrIgnore(['shard' => $shard] + $next)
                : $query->where('shard', $shard)->where('generation', $previousGeneration)->where('stream_id', $previousId)->update($next);
            if (!$advanced) {
                return false;
            }

            // 旧上报可能含已注销或未知的用户 ID；不为它们新建用户明细。
            $users = [];
            foreach (array_chunk(array_values(array_unique(array_column($dayRows, 'user_id'))), 500) as $ids) {
                foreach (DB::table('v2_user')->whereIn('id', $ids)->pluck('id') as $id) {
                    $users[$id] = true;
                }
            }
            $dayRows = array_filter($dayRows, static fn (array $row) => isset($users[$row['user_id']]));
            $this->upsert('v2_traffic_proxy_day', ['stat_date', 'user_id', 'server_id'], $dayRows);
            $this->upsert('v2_traffic_proxy_machine_node_hour', ['machine_id', 'hour_start', 'server_id', 'verified'], $hourRows);
            return true;
        }, 3);

        if (!$applied) {
            return 0;
        }
        if ($cursor !== null && $generation !== $previousGeneration) {
            Log::warning('代理统计 Redis 流世代改变，重置消费游标；可能存在未落库的报告', ['shard' => $shard]);
        }
        $this->buffer->trim($shard, $generation, $lastId);
        return count($entries);
    }

    private function add(array &$buckets, array $dimensions, array $values): void
    {
        $key = implode(':', $dimensions);
        if (!isset($buckets[$key])) {
            $buckets[$key] = $dimensions + $values;
            return;
        }
        foreach ($values as $name => $value) {
            $buckets[$key][$name] += $value;
        }
    }

    private function upsert(string $table, array $key, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $mysql = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
        $reference = $grammar->wrapTable($table);
        $updates = [];
        foreach (self::COUNTERS as $name) {
            $column = $grammar->wrap($name);
            $incoming = match (true) {
                $mysql && $connection->getConfig('use_upsert_alias') => "laravel_upsert_alias.{$column}",
                $mysql => "VALUES({$column})",
                default => "excluded.{$column}",
            };
            $updates[$name] = DB::raw("{$reference}.{$column} + {$incoming}");
        }
        ksort($rows, SORT_STRING);
        foreach (array_chunk($rows, 100) as $chunk) {
            $connection->table($table)->upsert($chunk, $key, $updates);
        }
    }
}
