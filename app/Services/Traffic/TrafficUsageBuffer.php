<?php

namespace App\Services\Traffic;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

class TrafficUsageBuffer
{
    public const SHARDS = 4;
    private const CHUNK_SIZE = 1000;
    private const MAX_REPORT_ROWS = 32_000;
    private static ?int $lastWarning = null;

    /** 收件不改原有扣额流程；统计缺数时告警，不让节点重发已被接受的账。 */
    public function observe(int $serverId, int $machineId, bool $verified, int $receivedAt, mixed $rate, array $data): void
    {
        if ($serverId < 1 || $data === []) {
            return;
        }
        if (count($data) > self::MAX_REPORT_ROWS || !is_numeric($rate) || !is_finite((float) $rate) || $rate < 0) {
            $this->warn('报告超限或倍率无效');
            return;
        }

        try {
            $rows = [];
            foreach ($data as $uid => $delta) {
                if (!is_array($delta) || !isset($delta[0], $delta[1])) {
                    continue;
                }
                $userId = filter_var($uid, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2_147_483_647]]);
                $u = $this->bytes($delta[0]);
                $d = $this->bytes($delta[1]);
                if ($userId === false || $u === null || $d === null) {
                    continue;
                }
                $ratedU = $u * (float) $rate;
                $ratedD = $d * (float) $rate;
                if ($ratedU >= PHP_INT_MAX || $ratedD >= PHP_INT_MAX) {
                    continue;
                }
                $rows[] = [$userId, $u, $d, (int) $ratedU, (int) $ratedD];
            }
            if ($rows === []) {
                return;
            }
            $payloads = [];
            foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
                $payloads[] = json_encode([$serverId, $machineId, $verified, $receivedAt, $chunk], JSON_THROW_ON_ERROR);
            }
            [$stream, $epoch] = $this->keys($serverId % self::SHARDS);
            $added = $this->redis()->eval(<<<'LUA'
                if redis.call('XLEN', KEYS[1]) + #ARGV - 2 > tonumber(ARGV[1]) then
                    return 0
                end
                if redis.call('EXISTS', KEYS[1]) == 0 or redis.call('EXISTS', KEYS[2]) == 0 then
                    if redis.call('EXISTS', KEYS[1]) == 1 then return -1 end
                    redis.call('SET', KEYS[2], ARGV[2])
                end
                for i = 3, #ARGV do
                    redis.call('XADD', KEYS[1], '*', 'batch', ARGV[i])
                end
                return 1
                LUA, 2, $stream, $epoch, (int) config('traffic_audit.max_pending_batches'), bin2hex(random_bytes(16)), ...$payloads);
            if ((int) $added !== 1) {
                $this->warn('缓冲已满或状态不一致');
            }
        } catch (Throwable $error) {
            $this->warn($error::class);
        }
    }

    /** 返回同一 Redis 世代中的有序快照；不在读取时删除。 */
    public function read(int $shard, string $generation, string $after): array
    {
        [$stream, $epoch] = $this->keys($shard);
        return $this->redis()->eval(<<<'LUA'
            local generation = redis.call('GET', KEYS[2])
            if not generation then return {} end
            local after = '0-0'
            if generation == ARGV[1] then after = ARGV[2] end
            return {generation, redis.call('XRANGE', KEYS[1], '(' .. after, '+', 'COUNT', 4)}
            LUA, 2, $stream, $epoch, $generation, $after);
    }

    public function trim(int $shard, string $generation, string $through): void
    {
        [$stream, $epoch] = $this->keys($shard);
        $this->redis()->eval(<<<'LUA'
            if redis.call('GET', KEYS[2]) == ARGV[1] then
                return redis.call('XTRIM', KEYS[1], 'MINID', ARGV[2])
            end
            return 0
            LUA, 2, $stream, $epoch, $generation, $through);
    }

    private function keys(int $shard): array
    {
        $prefix = "{traffic-usage-v1-{$shard}}";
        return ["{$prefix}:stream", "{$prefix}:generation"];
    }

    private function redis(): Connection
    {
        return Redis::connection(config('traffic_audit.redis_connection'));
    }

    private function bytes(mixed $value): ?int
    {
        if (!is_int($value) && (!is_string($value) || !ctype_digit($value))) {
            return null;
        }
        $result = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1_000_000_000_000_000]]);
        return $result === false ? null : $result;
    }

    private function warn(string $reason): void
    {
        if (self::$lastWarning === null || time() - self::$lastWarning >= 60) {
            self::$lastWarning = time();
            Log::warning('新代理统计未接收部分报告；原扣额链路未改变', ['reason' => $reason]);
        }
    }
}
