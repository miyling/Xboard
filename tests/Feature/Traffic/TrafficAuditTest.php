<?php

namespace Tests\Feature\Traffic;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrafficAuditTest extends TestCase
{
    use RefreshDatabase;

    private const INGEST = '/api/v2/traffic-audit/ingest';
    private const USAGE = '/api/v1/user/stat/traffic-usage';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('traffic_audit.enabled', true);
    }

    public function test_machine_hour_is_immutable_and_replay_does_not_double_count(): void
    {
        $this->travelTo(Carbon::parse('2026-11-28 10:10:00', 'Asia/Shanghai'));
        $machine = $this->machine();
        $admin = $this->user('admin@example.test', true);
        $path = $this->adminPath() . "/machines/{$machine->id}";
        $this->actingAs($admin, 'sanctum');
        $token = $this->postJson($path . '/credential')->assertOk()->json('data.token');
        $snapshot = $this->snapshot();

        $this->postJson(self::INGEST, $snapshot)->assertUnauthorized();
        $this->withToken($token)->postJson(self::INGEST, $snapshot)->assertOk()
            ->assertJsonPath('data.duplicate', false);
        $reordered = array_reverse($snapshot, true);
        $reordered['peers'][0]['ip'] = '2001:0DB8:0:0:0:0:0:1';
        $this->postJson(self::INGEST, $reordered)->assertOk()
            ->assertJsonPath('data.duplicate', true)
            ->assertJsonPath('data.hour_start', $snapshot['hour_start']);
        $this->postJson(self::INGEST, array_replace($snapshot, ['rx_bytes' => 900]))->assertConflict();
        $this->postJson(self::INGEST, array_replace($snapshot, ['rx_bytes' => '900']))->assertUnprocessable();
        $this->postJson(self::INGEST, array_replace($snapshot, ['hour_start' => $snapshot['hour_start'] - 90 * 3600]))->assertGone();

        $this->getJson($path . '/summary?window=24h')->assertOk()
            ->assertJsonPath('data.series.23.rx_bytes', '100')
            ->assertJsonPath('data.series.23.difference_bytes', null);
        $this->getJson($path . '/rankings?window=90d&dimension=peer')->assertOk()
            ->assertJsonPath('data.approximate', true)
            ->assertJsonPath('data.rows.0.label', '2001:db8::1')
            ->assertJsonPath('data.rows.0.rx_bytes', '30');

        $this->deleteJson($path . '/credential')->assertOk();
        $this->postJson(self::INGEST, $snapshot)->assertUnauthorized();
    }

    public function test_peer_retention_expires_before_the_machine_hour(): void
    {
        config()->set(['traffic_audit.host_days' => 90, 'traffic_audit.peer_days' => 7]);
        $this->travelTo(Carbon::parse('2026-11-20 10:10:00', 'Asia/Shanghai'));
        $machine = $this->machine();
        $this->actingAs($this->user('admin@example.test', true), 'sanctum');
        $path = $this->adminPath() . "/machines/{$machine->id}";
        $token = $this->postJson($path . '/credential')->assertOk()->json('data.token');
        $this->withToken($token)->postJson(self::INGEST, $this->snapshot())->assertOk();

        $this->travelTo(Carbon::parse('2026-11-28 10:10:00', 'Asia/Shanghai'));
        $this->artisan('traffic-audit:prune')->expectsOutput('已清理 1 行过期明细（不含级联子行）')->assertSuccessful();
        $this->getJson($path . '/rankings?window=30d&dimension=peer')->assertOk()->assertJsonPath('data.rows', []);
        $this->getJson($path . '/summary?window=30d')->assertOk()->assertJsonFragment(['rx_bytes' => '100', 'tx_bytes' => '200']);
    }

    public function test_admin_menu_and_old_bookmarks_open_audit_inside_the_admin_shell(): void
    {
        $admin = '/' . hash('crc32b', config('app.key'));
        $audit = $admin . '#/server?view=traffic-audit';

        $this->get($admin)->assertOk()
            ->assertSee('id="xboard-traffic-audit-menu"', false)
            ->assertSee('href="' . $audit . '"', false)
            ->assertSee('id="xboard-traffic-audit-content"', false)
            ->assertSee('data-api-base="/api/v2' . $admin . '/traffic-audit"', false)
            ->assertSee('id="proxy-tab" aria-selected="true"', false)
            ->assertSee('id="host-tab" aria-selected="false"', false)
            ->assertSeeInOrder(['id="proxy"', '<option value="user">按用户</option>', '<option value="day">按日</option>', 'id="host"'], false)
            ->assertDontSee('id="signin-form"', false);
        $this->get($admin . '/traffic-audit')->assertRedirect($audit);
        $this->get('/traffic-usage')->assertOk()
            ->assertSee('id="signin-form"', false)
            ->assertDontSee('id="xboard-traffic-audit-content"', false);
    }

    public function test_user_cannot_access_host_audit_or_request_another_accounts_usage(): void
    {
        $machine = $this->machine();
        $this->getJson(self::USAGE)->assertForbidden();
        $this->actingAs($this->user('subscriber@example.test'), 'sanctum');
        $this->getJson($this->adminPath() . "/machines/{$machine->id}/summary")->assertForbidden();
        $this->getJson(self::USAGE . '?user_id=1')->assertUnprocessable();
        $this->getJson(self::USAGE . '?group_by=user')->assertUnprocessable();
        $this->getJson(self::USAGE)->assertOk()->assertJsonPath('data.rows', []);
    }

    public function test_admin_user_summary_includes_emails_and_sums_all_nodes_in_the_selected_days(): void
    {
        $this->travelTo(Carbon::parse('2026-11-28 10:10:00', 'Asia/Shanghai'));
        $first = $this->user('first@example.test');
        $second = $this->user('second@example.test');
        DB::table('v2_traffic_proxy_day')->insert(array_map(static fn (array $row) => [
            'stat_date' => $row[0], 'user_id' => $row[1], 'server_id' => $row[2],
            'raw_u' => $row[3], 'raw_d' => $row[4], 'rated_u' => $row[3] * 2, 'rated_d' => $row[4] * 2,
        ], [
            ['2026-11-27', $first->id, 101, 10, 20],
            ['2026-11-28', $first->id, 102, 2, 40],
            ['2026-11-28', $second->id, 101, 30, 10],
            ['2026-11-26', $second->id, 101, 100, 100],
        ]));

        $path = $this->adminPath() . '/proxy?group_by=user&from=2026-11-27&to=2026-11-29&limit=1';
        $this->actingAs($first, 'sanctum');
        $this->getJson($path)->assertForbidden();
        $this->getJson(self::USAGE . '?group_by=day,node')->assertOk()->assertJsonCount(2, 'data.rows')
            ->assertJsonMissingPath('data.rows.0.user_email')->assertJsonMissingPath('data.rows.1.user_email');

        Auth::forgetGuards();
        $this->actingAs($this->user('admin@example.test', true), 'sanctum');
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.user_id', $first->id)
            ->assertJsonPath('data.rows.0.user_email', 'first@example.test')
            ->assertJsonPath('data.rows.0.rated_u', '24')
            ->assertJsonPath('data.rows.0.rated_d', '120')
            ->assertJsonPath('data.has_more', true);
        $this->getJson($path . '&page=2')->assertOk()->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.user_email', 'second@example.test')
            ->assertJsonPath('data.rows.0.rated_u', '60')
            ->assertJsonPath('data.rows.0.rated_d', '20')
            ->assertJsonPath('data.has_more', false);
    }

    public function test_proxy_buckets_are_isolated_and_repeat_flush_does_not_add_them_again(): void
    {
        if (!getenv('TRAFFIC_AUDIT_TEST_REDIS')) {
            $this->markTestSkipped('设置 TRAFFIC_AUDIT_TEST_REDIS=1 以在隔离 Redis 上运行');
        }

        config()->set('database.redis.options.prefix', 'traffic_test_' . Str::random(16) . '_');
        // 应用启动过程可能已解析 Redis Manager，换用测试专属前缀。
        app()->forgetInstance('redis');
        \Illuminate\Support\Facades\Redis::clearResolvedInstance('redis');
        $this->travelTo(Carbon::parse('2026-11-28 09:40:00', 'Asia/Shanghai'));
        Bus::fake();
        $machine = $this->machine();
        $first = $this->user('first@example.test');
        $second = $this->user('second@example.test');
        $server = Server::create([
            'name' => 'test-node', 'type' => Server::TYPE_VMESS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1.5', 'group_id' => [1],
            'enabled' => true, 'machine_id' => $machine->id,
        ]);
        $report = ['node_id' => $server->id, 'machine_id' => $machine->id, 'token' => $machine->token];
        try {
            $this->postJson('/api/v2/server/report', $report + ['traffic' => [$first->id => [3, 5], $second->id => [70, 90]]])->assertOk();
            $this->postJson('/api/v2/server/report', $report + ['traffic' => [$first->id => [3, 5]]])->assertOk();
            $this->artisan('traffic-audit:flush')->assertSuccessful();
            $this->postJson('/api/v2/server/report', $report + ['traffic' => [$first->id => [2, 2]]])->assertOk();
            $this->travelTo(Carbon::parse('2026-11-28 10:10:00', 'Asia/Shanghai'));
            $this->artisan('traffic-audit:flush')->assertSuccessful();
            $this->artisan('traffic-audit:flush')->assertSuccessful();

            $this->actingAs($first, 'sanctum');
            $this->getJson(self::USAGE . '?group_by=day,node')->assertOk()->assertJsonCount(1, 'data.rows')
                ->assertJsonPath('data.rows.0.day', '2026-11-28')
                ->assertJsonPath('data.rows.0.node_name', 'test-node')
                ->assertJsonPath('data.rows.0.raw_u', '8')
                ->assertJsonPath('data.rows.0.raw_d', '12')
                ->assertJsonPath('data.rows.0.rated_u', '11')
                ->assertJsonPath('data.rows.0.rated_d', '17');
            $this->getJson(self::USAGE . '?group_by=')->assertOk()->assertJsonMissingPath('data.rows.0.day');

            Auth::forgetGuards();
            $this->actingAs($this->user('admin@example.test', true), 'sanctum');
            $path = $this->adminPath() . "/machines/{$machine->id}";
            $token = $this->postJson($path . '/credential')->assertOk()->json('data.token');
            $this->withToken($token)->postJson(self::INGEST, $this->snapshot())->assertOk();
            $this->getJson($path . '/summary')->assertOk()
                ->assertJsonPath('data.series.23.proxy_raw_bytes', '180')
                ->assertJsonPath('data.series.23.proxy_rated_bytes', '268')
                ->assertJsonPath('data.series.23.difference_bytes', '120');
            $this->getJson($this->adminPath() . '/proxy?group_by=user&node_id=' . $server->id)
                ->assertOk()->assertJsonCount(2, 'data.rows');
        } finally {
            $shard = $server->id % 4;
            \Illuminate\Support\Facades\Redis::connection(config('traffic_audit.redis_connection'))
                ->del("{traffic-usage-v1-{$shard}}:stream", "{traffic-usage-v1-{$shard}}:generation");
        }
    }

    private function adminPath(): string
    {
        return '/api/v2/' . hash('crc32b', config('app.key')) . '/traffic-audit';
    }

    private function user(string $email, bool $admin = false): User
    {
        return User::create([
            'email' => $email, 'password' => 'test-fixture', 'uuid' => (string) Str::uuid(),
            'token' => Str::random(32), 'is_admin' => $admin,
        ]);
    }

    private function machine(): ServerMachine
    {
        return ServerMachine::create(['name' => 'test-machine', 'token' => Str::random(32), 'is_active' => true]);
    }

    private function snapshot(): array
    {
        return [
            'version' => 1, 'hour_start' => intdiv(now()->timestamp, 3600) * 3600 - 3600, 'interface' => 'eth0',
            'rx_bytes' => 100, 'tx_bytes' => 200, 'syn_packets' => 5, 'rst_packets' => 1, 'covered_seconds' => 3600,
            'flags' => [], 'services' => [['unit' => 'xboard-node.service', 'rx_bytes' => 66, 'tx_bytes' => 77]],
            'ports' => [['protocol' => 'tcp', 'port' => 443, 'rx_bytes' => 35, 'tx_bytes' => 15]],
            'peers' => [['ip' => '2001:db8::1', 'rx_bytes' => 30, 'tx_bytes' => 20]],
        ];
    }
}
