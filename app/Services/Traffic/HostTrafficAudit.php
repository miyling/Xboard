<?php

namespace App\Services\Traffic;

use App\Models\ServerMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonException;

class HostTrafficAudit
{
    private const COUNTER_MAX = 1_000_000_000_000_000;

    public function rotateCredential(ServerMachine $machine): string
    {
        $token = 'xhta_' . bin2hex(random_bytes(32));
        DB::table('v2_traffic_audit_credential')->upsert([[
            'machine_id' => $machine->id,
            'token_hash' => hash('sha256', $token),
            'rotated_at' => now()->timestamp,
        ]], ['machine_id'], ['token_hash', 'rotated_at']);

        return $token;
    }

    public function revokeCredential(ServerMachine $machine): void
    {
        DB::table('v2_traffic_audit_credential')->where('machine_id', $machine->id)->delete();
    }

    public function ingest(?string $token, string $json): array
    {
        abort_unless(is_string($token) && preg_match('/\Axhta_[0-9a-f]{64}\z/', $token), 401, '采集凭证无效');
        $hash = hash('sha256', $token);
        $machine = $this->authenticate($hash);
        $limitKey = 'traffic-audit:host:' . $machine->machine_id;
        abort_if(!RateLimiter::attempt($limitKey, 90, static fn () => true, 60), 429, '宿主机上报过于频繁');
        $snapshot = $this->snapshot($json);
        $hour = $snapshot['hour_start'];
        $currentHour = intdiv(now()->timestamp, 3600) * 3600;
        abort_if($hour >= $currentHour, 422, '只能上报已结束的小时');
        abort_if($hour < $currentHour - min(72, 24 * config('traffic_audit.host_days')) * 3600, 410, '小时已超出补传窗口');
        $digest = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($machine, $hash, $snapshot, $hour, $digest) {
            // 事务内再核验一次，凭证轮换与小时提交在数据库内有确定顺序。
            $this->authenticate($hash, true);
            $machineId = (int) $machine->machine_id;
            $key = ['machine_id' => $machineId, 'hour_start' => $hour];
            $inserted = DB::table('v2_traffic_audit_hour')->insertOrIgnore($key + [
                'interface' => $snapshot['interface'],
                'rx_bytes' => $snapshot['rx_bytes'],
                'tx_bytes' => $snapshot['tx_bytes'],
                'syn_packets' => $snapshot['syn_packets'],
                'rst_packets' => $snapshot['rst_packets'],
                'covered_seconds' => $snapshot['covered_seconds'],
                'flags' => json_encode($snapshot['flags'], JSON_THROW_ON_ERROR),
                'payload_digest' => $digest,
                'received_at' => now()->timestamp,
            ]);

            if (!$inserted) {
                $stored = DB::table('v2_traffic_audit_hour')->where($key)->lockForUpdate()->value('payload_digest');
                abort_if($stored === null, 503, '采集快照暂不可写入');
                abort_unless(hash_equals($stored, $digest), 409, '此小时已有不同的采集快照');

                return ['hour_start' => $hour, 'duplicate' => true];
            }

            foreach (['service' => 'services', 'port' => 'ports', 'peer' => 'peers'] as $table => $source) {
                foreach (array_chunk($snapshot[$source], 100) as $chunk) {
                    DB::table("v2_traffic_audit_{$table}_hour")->insert(array_map(fn (array $row) => $key + $row, $chunk));
                }
            }

            return ['hour_start' => $hour, 'duplicate' => false];
        }, 3);
    }

    private function authenticate(string $hash, bool $lock = false): object
    {
        $query = DB::table('v2_traffic_audit_credential as credential')
            ->join('v2_server_machine as machine', 'machine.id', '=', 'credential.machine_id')
            ->where('credential.token_hash', $hash)
            ->select('credential.machine_id', 'machine.is_active');
        $identity = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if($identity === null, 401, '采集凭证无效');
        abort_unless((bool) $identity->is_active, 403, '宿主机已停用');

        return $identity;
    }

    private function snapshot(string $json): array
    {
        try {
            $input = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['snapshot' => 'JSON 快照格式无效']);
        }
        if (!is_array($input) || array_is_list($input)) {
            throw ValidationException::withMessages(['snapshot' => '需要 JSON 对象']);
        }
        $integer = static function (string $attribute, mixed $value, \Closure $fail): void {
            if (!is_int($value) || $value < 0 || $value > self::COUNTER_MAX) {
                $fail('计数必须是范围内的非负 JSON 整数');
            }
        };
        $data = Validator::make($input, [
            'version' => ['required', $integer, 'integer', 'in:1'],
            'hour_start' => ['required', $integer],
            'interface' => ['required', 'string', 'regex:/\A[a-zA-Z0-9_.:-]{1,15}\z/'],
            'rx_bytes' => ['present', 'nullable', $integer],
            'tx_bytes' => ['present', 'nullable', $integer],
            'syn_packets' => ['present', 'nullable', $integer],
            'rst_packets' => ['present', 'nullable', $integer],
            'covered_seconds' => ['required', $integer, 'integer', 'max:3600'],
            'flags' => ['present', 'array', 'list', 'max:32'],
            'flags.*' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_]{0,47}\z/'],
            'services' => ['present', 'array', 'list', 'max:64'],
            'services.*' => ['required', 'array:unit,rx_bytes,tx_bytes'],
            'services.*.unit' => ['required', 'string', 'max:200', 'regex:/\A[a-zA-Z0-9_.@:\\\\\-]+\z/'],
            'ports' => ['present', 'array', 'list', 'max:128'],
            'ports.*' => ['required', 'array:protocol,port,rx_bytes,tx_bytes'],
            'ports.*.protocol' => ['required', 'string', 'in:tcp,udp'],
            'ports.*.port' => ['required', $integer, 'integer', 'between:1,65535'],
            'peers' => ['present', 'array', 'list', 'max:50'],
            'peers.*' => ['required', 'array:ip,rx_bytes,tx_bytes'],
            'peers.*.ip' => ['required', 'string', 'ip'],
            'services.*.rx_bytes' => ['required', $integer],
            'services.*.tx_bytes' => ['required', $integer],
            'ports.*.rx_bytes' => ['required', $integer],
            'ports.*.tx_bytes' => ['required', $integer],
            'peers.*.rx_bytes' => ['required', $integer],
            'peers.*.tx_bytes' => ['required', $integer],
        ])->validate();
        if ($data['hour_start'] % 3600 !== 0) {
            throw ValidationException::withMessages(['hour_start' => '时间戳必须对齐 UTC 整小时']);
        }

        // 固定字段、行顺序与 IP 表示；合法重传不因 JSON 书写顺序而冲突。
        foreach (['services', 'ports', 'peers'] as $dimension) {
            $rows = [];
            foreach ($data[$dimension] as $row) {
                $identity = match ($dimension) {
                    'services' => ['label' => $row['unit']],
                    'ports' => ['protocol' => $row['protocol'], 'port' => $row['port']],
                    'peers' => ['label' => inet_ntop(inet_pton($row['ip']))],
                };
                $key = implode(':', $identity);
                // MySQL 默认的文本排序规则不区分大小写。
                $key = $dimension === 'services' ? strtolower($key) : $key;
                if (isset($rows[$key])) {
                    throw ValidationException::withMessages([$dimension => '维度明细不可重复']);
                }
                $rows[$key] = $identity + ['rx_bytes' => $row['rx_bytes'], 'tx_bytes' => $row['tx_bytes']];
            }
            ksort($rows, SORT_STRING);
            $data[$dimension] = array_values($rows);
        }
        $data['flags'] = array_values(array_unique($data['flags']));
        sort($data['flags'], SORT_STRING);
        ksort($data, SORT_STRING);

        return $data;
    }
}
