<?php

namespace App\Console\Commands;

use App\Services\Traffic\TrafficUsageBuffer;
use App\Services\Traffic\TrafficUsageProjector;
use Illuminate\Console\Command;

class TrafficUsageFlush extends Command
{
    protected $signature = 'traffic-audit:flush';
    protected $description = '批量落库代理流量统计';

    public function handle(TrafficUsageProjector $projector): int
    {
        $deadline = microtime(true) + 25;
        $processed = 0;
        $shards = range(0, TrafficUsageBuffer::SHARDS - 1);
        for ($pass = 0; $pass < 16 && $shards !== [] && microtime(true) < $deadline; $pass++) {
            foreach ($shards as $index => $shard) {
                $count = $projector->flush($shard);
                if ($count === 0) {
                    unset($shards[$index]);
                }
                $processed += $count;
            }
        }
        $this->line("已提交 {$processed} 个代理统计批次");

        return self::SUCCESS;
    }
}
