<?php

return [
    'enabled' => (bool) env('TRAFFIC_USAGE_ENABLED', true),
    'host_days' => max(3, min(90, (int) env('TRAFFIC_AUDIT_HOST_DAYS', 90))),
    'peer_days' => max(1, min(90, (int) env('TRAFFIC_AUDIT_PEER_DAYS', 7))),
    'proxy_days' => max(30, min(90, (int) env('TRAFFIC_USAGE_DAYS', 60))),
    'redis_connection' => env('TRAFFIC_USAGE_REDIS_CONNECTION', 'traffic_usage'),
    'max_pending_batches' => max(16, min(4096, (int) env('TRAFFIC_USAGE_MAX_PENDING_BATCHES', 256))),
];
