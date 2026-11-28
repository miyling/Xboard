<?php

namespace App\Services\Traffic;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TrafficUsageQuery
{
    private const DIMENSIONS = ['day' => 'stat_date', 'user' => 'user_id', 'node' => 'server_id'];

    /** 传入已认证用户 ID 时始终使用它；外部参数不能覆盖。 */
    public function get(array $input, ?int $viewerId): array
    {
        $params = Validator::make($input, [
            'from' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'group_by' => ['nullable', 'string', 'max:32'],
            'node_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'user_id' => $viewerId === null ? ['sometimes', 'required', 'integer', 'min:1'] : ['prohibited'],
            'page' => ['sometimes', 'required', 'integer', 'between:1,100'],
            'limit' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ])->validate();
        $wanted = array_key_exists('group_by', $params) ? (string) $params['group_by'] : 'day';
        $groups = $wanted === '' ? [] : explode(',', $wanted);
        $allowed = $viewerId === null ? ['day', 'user', 'node'] : ['day', 'node'];
        if (array_diff($groups, $allowed) || count($groups) !== count(array_unique($groups))) {
            throw ValidationException::withMessages(['group_by' => '分组字段无效或重复']);
        }

        $timezone = config('app.timezone');
        $today = now($timezone)->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $from = isset($params['from']) ? Carbon::createFromFormat('!Y-m-d', $params['from'], $timezone) : $today->copy()->subDays(6);
        $to = isset($params['to']) ? Carbon::createFromFormat('!Y-m-d', $params['to'], $timezone) : $tomorrow;
        if ($from >= $to || $from->diffInDays($to) > 90) {
            throw ValidationException::withMessages(['to' => '日期区间须大于 0 天且不超过 90 天']);
        }
        $requestedFrom = $from->toDateString();
        $requestedTo = $to->toDateString();
        $from = $from->max($today->copy()->subDays(config('traffic_audit.proxy_days') - 1))->min($tomorrow);
        $to = $to->min($tomorrow)->max($from);
        $page = (int) ($params['page'] ?? 1);
        $limit = (int) ($params['limit'] ?? 50);
        $metadata = [
            'timezone' => $timezone,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'requested_from' => $requestedFrom,
            'requested_to' => $requestedTo,
            'enabled' => config('traffic_audit.enabled'),
            'page' => $page,
        ];
        if ($from >= $to) {
            return $metadata + ['rows' => [], 'has_more' => false];
        }

        $query = DB::table('v2_traffic_proxy_day')->where('stat_date', '>=', $metadata['from'])->where('stat_date', '<', $metadata['to']);
        $user = $viewerId ?? ($params['user_id'] ?? null);
        if ($user !== null) {
            $query->where('user_id', $user);
        }
        if (isset($params['node_id'])) {
            $query->where('server_id', $params['node_id']);
        }
        foreach ($groups as $group) {
            $column = self::DIMENSIONS[$group];
            $alias = $group === 'day' ? 'day' : "{$group}_id";
            $query->addSelect("{$column} as {$alias}")->groupBy($column);
        }
        foreach (TrafficUsageProjector::COUNTERS as $column) {
            $query->selectRaw("SUM({$column}) as {$column}");
        }
        if (in_array('day', $groups, true)) {
            $query->orderByDesc('stat_date');
        } else {
            $query->orderByRaw('SUM(rated_u) + SUM(rated_d) DESC');
        }
        foreach (array_diff($groups, ['day']) as $group) {
            $query->orderBy(self::DIMENSIONS[$group]);
        }
        $rows = $query->skip(($page - 1) * $limit)->take($limit + 1)->get();
        $hasMore = $rows->count() > $limit && $page < 100;
        $rows = $rows->take($limit)->filter(fn ($row) => $row->raw_u !== null);
        $names = $rows->isNotEmpty() && in_array('node', $groups, true)
            ? DB::table('v2_server')->whereIn('id', $rows->pluck('node_id')->unique())->pluck('name', 'id')
            : collect();
        $includeUserEmails = $viewerId === null && in_array('user', $groups, true);
        $emails = $includeUserEmails && $rows->isNotEmpty()
            ? DB::table('v2_user')->whereIn('id', $rows->pluck('user_id')->unique())->pluck('email', 'id')
            : collect();

        return $metadata + [
            'rows' => $rows->map(function ($row) use ($names, $includeUserEmails, $emails) {
                $row = (array) $row;
                if (isset($row['node_id'])) {
                    $row['node_name'] = $names[$row['node_id']] ?? null;
                }
                if ($includeUserEmails) {
                    $row['user_email'] = $emails[$row['user_id']] ?? null;
                }
                foreach (TrafficUsageProjector::COUNTERS as $column) {
                    $row[$column] = (string) $row[$column];
                }
                return $row;
            })->values()->all(),
            'has_more' => $hasMore,
        ];
    }
}
