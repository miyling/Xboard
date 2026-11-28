<?php

namespace App\Support;

use App\Services\Plugin\HookManager;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;

abstract class AbstractProtocol
{
    /**
     * @var array 用户信息
     */
    protected $user;

    /**
     * @var array 服务器信息
     */
    protected $servers;

    /**
     * @var string|null 客户端名称
     */
    protected $clientName;

    /**
     * @var string|null 客户端版本
     */
    protected $clientVersion;

    /**
     * @var string|null 原始 User-Agent
     */
    protected $userAgent;

    /**
     * @var array 协议标识
     */
    public $flags = [];

    /**
     * @var array 协议需求配置
     */
    protected $protocolRequirements = [];

    /**
     * @var array 允许的协议类型（白名单） 为空则不进行过滤
     */
    protected $allowedProtocols = [];

    /**
     * 构造函数
     *
     * @param array $user 用户信息
     * @param array $servers 服务器信息
     * @param string|null $clientName 客户端名称
     * @param string|null $clientVersion 客户端版本
     * @param string|null $userAgent 原始 User-Agent
     */
    public function __construct($user, $servers, $clientName = null, $clientVersion = null, $userAgent = null)
    {
        $this->user = $user;
        $this->servers = $servers;
        $this->clientName = $clientName;
        $this->clientVersion = $clientVersion;
        $this->userAgent = $userAgent;
        $this->protocolRequirements = $this->normalizeProtocolRequirements($this->protocolRequirements);
        $this->servers = HookManager::filter('protocol.servers.filtered', $this->filterServersByVersion());
    }

    /**
     * 获取协议标识
     *
     * @return array
     */
    public function getFlags(): array
    {
        return $this->flags;
    }

    /**
     * 处理请求
     *
     * @return mixed
     */
    abstract public function handle();

    /**
     * 根据客户端版本过滤不兼容的服务器
     *
     * @return array
     */
    protected function filterServersByVersion()
    {
        $this->filterByAllowedProtocols();
        $hasGlobalConfig = isset($this->protocolRequirements['*']);
        $hasClientConfig = isset($this->protocolRequirements[$this->clientName]);

        if ((blank($this->clientName) || blank($this->clientVersion)) && !$hasGlobalConfig) {
            return $this->servers;
        }

        if (!$hasGlobalConfig && !$hasClientConfig) {
            return $this->servers;
        }

        return collect($this->servers)
            ->filter(fn($server) => $this->isCompatible($server))
            ->values()
            ->all();
    }

    /**
     * 检查服务器是否与当前客户端兼容
     *
     * @param array $server 服务器信息
     * @return bool
     */
    protected function isCompatible($server)
    {
        $serverType = $server['type'] ?? null;
        if (isset($this->protocolRequirements['*'][$serverType])) {
            $globalRequirements = $this->protocolRequirements['*'][$serverType];
            if (!$this->checkRequirements($globalRequirements, $server)) {
                return false;
            }
        }

        if (!isset($this->protocolRequirements[$this->clientName][$serverType])) {
            return true;
        }

        $requirements = $this->protocolRequirements[$this->clientName][$serverType];
        return $this->checkRequirements($requirements, $server);
    }

    /**
     * 检查版本要求
     *
     * @param array $requirements 要求配置
     * @param array $server 服务器信息
     * @return bool
     */
    private function checkRequirements(array $requirements, array $server): bool
    {
        foreach ($requirements as $field => $filterRule) {
            if (in_array($field, ['base_version', 'incompatible'])) {
                continue;
            }

            $actualValue = data_get($server, $field);

            if (is_array($filterRule) && isset($filterRule['whitelist'])) {
                $allowedValues = $filterRule['whitelist'];
                $strict = $filterRule['strict'] ?? false;
                // Normalize flat array ['tcp', 'ws'] to ['tcp' => '0.0.0', 'ws' => '0.0.0']
                if (!empty($allowedValues) && is_int(array_key_first($allowedValues))) {
                    $allowedValues = array_fill_keys($allowedValues, '0.0.0');
                }
                if ($strict) {
                    if ($actualValue === null) {
                        return false;
                    }
                    if (!is_string($actualValue) && !is_int($actualValue)) {
                        return false;
                    }
                    if (!isset($allowedValues[$actualValue])) {
                        return false;
                    }
                    $requiredVersion = $allowedValues[$actualValue];
                    if ($requiredVersion !== '0.0.0' && version_compare($this->clientVersion, $requiredVersion, '<')) {
                        return false;
                    }
                    continue;
                }
            } else {
                $allowedValues = $filterRule;
                $strict = false;
            }

            if ($actualValue === null) {
                continue;
            }
            if (!is_string($actualValue) && !is_int($actualValue)) {
                continue;
            }
            if (!isset($allowedValues[$actualValue])) {
                continue;
            }
            $requiredVersion = $allowedValues[$actualValue];
            if ($requiredVersion !== '0.0.0' && version_compare($this->clientVersion, $requiredVersion, '<')) {
                return false;
            }
        }

        return true;
    }

    /**
     * 检查当前客户端是否支持特定功能
     *
     * @param string $clientName 客户端名称
     * @param string $minVersion 最低版本要求
     * @param array $additionalConditions 额外条件检查
     * @return bool
     */
    protected function supportsFeature(string $clientName, string $minVersion, array $additionalConditions = []): bool
    {
        // 检查客户端名称
        if ($this->clientName !== $clientName) {
            return false;
        }

        // 检查版本号
        if (empty($this->clientVersion) || version_compare($this->clientVersion, $minVersion, '<')) {
            return false;
        }

        // 检查额外条件
        foreach ($additionalConditions as $condition) {
            if (!$condition) {
                return false;
            }
        }

        return true;
    }

    /**
     * 根据白名单过滤服务器
     *
     * @return void
     */
    protected function filterByAllowedProtocols(): void
    {
        if (!empty($this->allowedProtocols)) {
            $this->servers = collect($this->servers)
                ->filter(fn($server) => in_array($server['type'], $this->allowedProtocols))
                ->values()
                ->all();
        }
    }

    /**
     * 将平铺的协议需求转换为树形结构
     *
     * @param array $flat 平铺的协议需求
     * @return array 树形结构的协议需求
     */
    protected function normalizeProtocolRequirements(array $flat): array
    {
        $result = [];
        foreach ($flat as $key => $value) {
            if (!str_contains($key, '.')) {
                $result[$key] = $value;
                continue;
            }
            $segments = explode('.', $key, 3);
            if (count($segments) < 3) {
                $result[$segments[0]][$segments[1] ?? '*'][''] = $value;
                continue;
            }
            [$client, $type, $field] = $segments;
            $result[$client][$type][$field] = $value;
        }
        return $result;
    }

    /**
     * Prepend DIRECT rules for the subscription host and all visible node hosts/IPs
     * to avoid proxy-in-proxy loops when a LAN client connects through a transparent proxy router.
     *
     * @param array $config
     * @return array
     */
    protected function prependClashDirectRules(array $config): array
    {
        $existingRules = isset($config['rules']) && is_array($config['rules'])
            ? $config['rules']
            : [];

        $directRules = [];
        $nodeIps = [];

        $subsHost = $this->normalizeHost(request()?->header('Host'));
        if ($subsHost !== null) {
            $subsRule = $this->formatClashDirectRuleForHost($subsHost);
            if ($subsRule !== null) {
                $directRules[] = $subsRule;
            }
        }

        $nodeHosts = collect($this->servers)
            ->pluck('host')
            ->map(fn($host) => $this->normalizeHost($host))
            ->filter()
            ->unique()
            ->values();

        foreach ($nodeHosts as $host) {
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                $nodeIps[] = $host;
                continue;
            }

            $directRules[] = "DOMAIN,{$host},DIRECT";
            foreach ($this->resolveServerHostIps($host) as $ip) {
                $nodeIps[] = $ip;
            }
        }

        foreach (array_values(array_unique($nodeIps)) as $ip) {
            $ipRule = $this->formatClashDirectRuleForHost($ip);
            if ($ipRule !== null) {
                $directRules[] = $ipRule;
            }
        }

        $directRules = array_values(array_unique($directRules));
        if (empty($directRules)) {
            $config['rules'] = $existingRules;
            return $config;
        }

        $directLookup = array_flip($directRules);
        $filteredExisting = array_values(array_filter(
            $existingRules,
            fn($rule) => !is_string($rule) || !isset($directLookup[$rule])
        ));

        $config['rules'] = array_merge($directRules, $filteredExisting);
        return $config;
    }

    /**
     * Normalize a hostname or IP literal (strip optional port, IPv6 brackets, trailing dot).
     */
    protected function normalizeHost(mixed $host): ?string
    {
        if (!is_string($host)) {
            return null;
        }

        $host = trim($host);
        if ($host === '') {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return strtolower($host);
        }

        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $host, $matches) === 1) {
            $inner = trim($matches[1]);
            return filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? strtolower($inner) : null;
        }

        if (preg_match('/^([^:]+):\d+$/', $host, $matches) === 1) {
            $host = trim($matches[1]);
        }

        $host = rtrim($host, '.');
        if ($host === '') {
            return null;
        }

        return strtolower($host);
    }

    /**
     * Format a single Clash DIRECT rule for a normalized IP or domain.
     */
    protected function formatClashDirectRuleForHost(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return "IP-CIDR,{$host}/32,DIRECT,no-resolve";
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return "IP-CIDR6,{$host}/128,DIRECT,no-resolve";
        }

        return "DOMAIN,{$host},DIRECT";
    }

    /**
     * Resolve a node domain to IPv4/IPv6 addresses with caching to prevent slow subscription generation.
     *
     * @return array<int, string>
     */
    protected function resolveServerHostIps(string $domain): array
    {
        $cacheKey = 'protocol:direct_node_ips:' . $domain;

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable) {
            // Ignore cache backend errors and fall back to live lookup
        }

        $ips = $this->lookupDomainIps($domain);

        try {
            Cache::put($cacheKey, $ips, empty($ips) ? 60 : 600);
        } catch (\Throwable) {
            // Ignore cache backend errors
        }

        return $ips;
    }

    /**
     * Perform the underlying DNS lookup for a node domain.
     *
     * @return array<int, string>
     */
    protected function lookupDomainIps(string $domain): array
    {
        $ips = [];

        foreach (Helper::getIpByDomainName($domain) as $ip) {
            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)) {
                $ips[] = strtolower($ip);
            }
        }

        if (function_exists('dns_get_record')) {
            $aaaaRecords = @dns_get_record($domain, DNS_AAAA);
            if (is_array($aaaaRecords)) {
                foreach ($aaaaRecords as $record) {
                    $ipv6 = $record['ipv6'] ?? null;
                    if (is_string($ipv6) && filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                        $ips[] = strtolower($ipv6);
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }
}