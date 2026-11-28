<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\Stash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ClashDirectRulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_clash_meta_prepends_deduplicated_direct_rules_for_subscription_and_nodes(): void
    {
        $this->app->instance('request', Request::create('https://sub.example.com:8443/s/token', 'GET', [], [], [], [
            'HTTP_HOST' => 'sub.example.com:8443',
        ]));

        $servers = [
            ['type' => Server::TYPE_VLESS, 'name' => 'US VLESS', 'host' => '107.148.85.36', 'protocol_settings' => ['network' => 'xhttp']],
            ['type' => Server::TYPE_HYSTERIA, 'name' => 'US Hy2', 'host' => 'RAK.example.com.', 'protocol_settings' => ['version' => 2]],
            ['type' => Server::TYPE_VLESS, 'name' => 'IPv6 Node', 'host' => '[2001:DB8::1]', 'protocol_settings' => ['network' => 'tcp']],
            ['type' => Server::TYPE_HYSTERIA, 'name' => 'DualStack Hy2', 'host' => 'dual.example.com', 'protocol_settings' => ['version' => 2]],
        ];

        $protocol = new class([], $servers) extends ClashMeta {
            public array $lookupMap = [
                'rak.example.com' => ['107.148.85.36'],
                'dual.example.com' => ['192.243.116.80', '2001:db8::2'],
            ];
            public array $calls = [];

            protected function lookupDomainIps(string $domain): array
            {
                $this->calls[] = $domain;
                return $this->lookupMap[$domain] ?? [];
            }
        };

        $result = $protocol->buildRules([
            'rules' => [
                'AND,((NETWORK,UDP),(DST-PORT,443),(NOT,((GEOIP,CN,no-resolve)))),广告拦截',
                'IP-CIDR,107.148.85.36/32,DIRECT,no-resolve',
                'MATCH,漏网之鱼',
            ],
        ]);

        $this->assertSame([
            'DOMAIN,sub.example.com,DIRECT',
            'DOMAIN,rak.example.com,DIRECT',
            'DOMAIN,dual.example.com,DIRECT',
            'IP-CIDR,107.148.85.36/32,DIRECT,no-resolve',
            'IP-CIDR6,2001:db8::1/128,DIRECT,no-resolve',
            'IP-CIDR,192.243.116.80/32,DIRECT,no-resolve',
            'IP-CIDR6,2001:db8::2/128,DIRECT,no-resolve',
            'AND,((NETWORK,UDP),(DST-PORT,443),(NOT,((GEOIP,CN,no-resolve)))),广告拦截',
            'MATCH,漏网之鱼',
        ], $result['rules']);

        // Second invocation must hit Cache instead of re-running DNS lookup
        $protocol->buildRules(['rules' => ['MATCH,漏网之鱼']]);
        $this->assertSame(['rak.example.com', 'dual.example.com'], $protocol->calls);
    }

    public function test_clash_and_stash_share_node_direct_rules_and_handle_empty_rules(): void
    {
        $this->app->instance('request', Request::create('http://10.0.0.1:8080/s/token', 'GET', [], [], [], [
            'HTTP_HOST' => '10.0.0.1:8080',
        ]));

        $servers = [
            ['type' => Server::TYPE_TROJAN, 'name' => 'Node 1', 'host' => '146.56.102.18', 'protocol_settings' => ['network' => 'tcp']],
            ['type' => Server::TYPE_VMESS, 'name' => 'Node 2', 'host' => 'unresolved.example.test', 'protocol_settings' => ['network' => 'tcp']],
        ];

        $clash = new class([], $servers) extends Clash {
            protected function lookupDomainIps(string $domain): array
            {
                return [];
            }
        };

        $stash = new class([], $servers) extends Stash {
            protected function lookupDomainIps(string $domain): array
            {
                return [];
            }
        };

        $expected = [
            'IP-CIDR,10.0.0.1/32,DIRECT,no-resolve',
            'DOMAIN,unresolved.example.test,DIRECT',
            'IP-CIDR,146.56.102.18/32,DIRECT,no-resolve',
        ];

        $this->assertSame($expected, $clash->buildRules([])['rules']);
        $this->assertSame($expected, $stash->buildRules(['rules' => null])['rules']);
    }
}
