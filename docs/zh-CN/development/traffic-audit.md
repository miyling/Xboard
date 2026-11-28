# 用户用量与宿主机流量审计

功能由 Xboard 核心提供，不需要安装面板插件。标准主题的旧流量明细仍可用；流量页新增「使用量账本」入口，也可直接打开 `/traffic-usage`。普通用户只能查询自己的代理用量。宿主机审计、对端 IP、采集凭证和跨用户统计仅对管理员开放。

## 面板升级与节点安装

1. 走现有 Xboard 升级流程备份数据库并应用新迁移（例如 `php artisan migrate --force`）。配置或代码更新后，按部署方式重启/重载面板和调度进程。默认代理用量采集开启；Redis Streams 需要 Redis 6.2 或更新版，且必须运行现有调度器（Octane tick 或 `schedule:run`）。无须配置新 Horizon 队列。
2. 在管理端确保 **宿主机** 已存在且启用，并给属于该机的节点配置 `machine_id`。整机采集不需要改动 V2bX、XrayR、Xboard-Node、sing-box 或 Xray 的流量协议。不要把同一台机器重复登记并部署两个采集器。
3. 用现有管理员 `Authorization: Bearer …` 调用 `POST /api/v2/{secure_path}/traffic-audit/machines/{id}/credential`。复制 `data.token` 到节点上的受限凭证文件；签发新凭证会立即使旧凭证失效。不要把凭证放在 URL、shell 参数值、日志或普通 JSON 配置里。
4. 在目标 Linux 宿主机上用 [节点安装说明](../../../nodeaudit/README.md) 的安装脚本预检并安装采集器，设置面板 `https://` 地址、公网网卡以及要统计的单位/监听端口。采集器主动向面板推送，不保存 SSH 私钥，也不要求面板能反连宿主机。新注册节点至少等到下一个可用的完整小时结束；第一段不完整的时间不承诺有差额。
5. 管理员从后台侧栏的「流量监测」进入，统计直接显示在后台主内容区，侧栏保留，不使用 iframe 或插件。旧地址 `/{secure_path}/traffic-audit` 会跳转到新的后台视图。查询会校验同源后台会话和管理员权限；没有有效会话时回到后台登录。用户页可复用默认用户主题已登录的凭证；第三方主题可直接链接用户页，不能共享现有凭证时可在同源页面登录。

后台视图复用固定版管理前端中没有默认子页的 `#/server` 分组。升级后台静态子模块时，验收「流量监测」仍在原侧栏旁打开、其他节点页面不受影响。

如果通过 [Dockerfile](../../../Dockerfile#L47-L56) 构建镜像，确认 `REPO_URL` 和 `BRANCH_NAME` 指向含本次改动的源码。默认构建会重新克隆源码，不会自动打包本地工作树的未提交改动。

## 浏览和核对用量

后台「流量监测」默认打开「用户用量」，统计最近 7 个日历日（含今天）。有记录的用户一人一行，显示邮箱和 ID，按倍率上传加倍率下载的总量排序。点击邮箱可按节点查看明细；窄屏可在每行展开上传、下载及原始值。总量只涵盖所选日期和已有记录，不是账户历史总量或套餐余额。打开「宿主机流量」页签后才请求整机趋势和排行。

- **网卡实测**：指定网卡的 RX/TX 累计差分，不乘倍率。端口、unit 和对端 IP 是独立观测视角，不相加；unit 可包含本机或其他网卡通信。SYN（不带 ACK）和 RST 均指入向 TCP 包，不代表攻击事件数。Docker bridge、DNAT/转发不在首版端口/对端的完整覆盖承诺内。
- **代理原始 / 代理倍率**：分别对应节点上报的用户 `u/d` 原始字节、现有 `StatUserJob` 规则的逐用户逐方向倍率取整。与旧扣费账独立；旧 `v2_stat_user`/`v2_stat_server` 无法回填历史用户 × 节点明细，所以新统计从上线产生首笔有效上报起可用。
- **对照**：只用 `RX + TX − 已验证宿主机归属的代理原始字节` 做观察比较。没有完整网卡采样或没有已验证代理上报的小时，差值为 `null`；长时间桶有任一小时不满足也不计算差值。数字仅说明观察范围内的差异，不是“非代理流量”、账单或计费凭证。经旧共享 token 上报的节点只能证明配置归属；其代理字节独立显示为 `proxy_configured_*`，不参与差额。
- **时间**：宿主机协议按 UTC 小时起点，仅收已结束的小时；代理按面板收到报告时归小时，日交叉按面板 `Asia/Shanghai` 切日。节点晚报仍归接收窗口。较长宿主机趋势以面板日对所选小时汇总，窗口首尾可能只有部分日。没有明细和零字节不同。
- **对端排行**：节点仅保留每小时若干 Top-IP 项，合并后的跨小时排名是近似值，不能用来识别账户。默认只保留 7 天，对 30/90 天的查询返回实际范围。按日/用户/节点的交叉用量不依赖 IP。

## REST 接口

除节点采集上传外，HTTP 数据接口均按现有角色使用 `Authorization: Bearer …`。响应 `data` 承载业务数据，字节计数用十进制字符串避免浏览器损失精度。敏感数据的成功响应禁缓存。

| 请求 | 作用 |
| --- | --- |
| `GET /api/v1/user/stat/traffic-usage` | 当前账号。支持按 `day`、`node`、`day,node` 聚合。不能指定 `user_id` |
| `GET /api/v2/{secure_path}/traffic-audit/proxy` | 管理员按 `day,user,node` 任意子集聚合，可过滤 `user_id`、`node_id`；分组包含 `user` 时附上该用户的 `user_email` |
| `GET /api/v2/{secure_path}/traffic-audit/machines` | 管理员列出宿主机 ID/名称，不返回节点或采集凭证 |
| `GET /api/v2/{secure_path}/traffic-audit/machines/{id}/summary?window=24h` | 采样趋势与观察性对照；`24h/48h/7d/30d/90d`，返回 `timezone/from/to/granularity/series`，每项有 `hours/covered_hours/proxy_covered_hours/flags` |
| `GET /api/v2/{secure_path}/traffic-audit/machines/{id}/rankings?window=7d&dimension=peer` | 支持 `unit/port/peer`，最多 50 条，返回记录覆盖的 `from/to` 与 `approximate` |
| `POST` 或 `DELETE /api/v2/{secure_path}/traffic-audit/machines/{id}/credential` | 轮换或撤销该机专用写入凭证；只有 POST 成功响应返回一次明文 |
| `POST /api/v2/traffic-audit/ingest` | 节点用该机专用写入凭证。启用的机器才可上报；限 128 KiB，服务/端口/IP 每小时最多 64/128/50 项 |

代理查询参数：`from` 和 `to` 为左闭右开的 `YYYY-MM-DD`，省略默认最近 7 个日历日含今天，窗口最多 90 天；过期部分按留存截断。`group_by` 省略默认 `day`，传空值返回合计；用 `page`、`limit` 分页（均 1–100，默认 1/50），响应 `data.has_more` 指示下一页。例如账号按节点统计：`?group_by=node&from=2026-11-01&to=2026-11-08`；管理员查节点主要用户：`?group_by=user&node_id=2`。

上传 `version: 1` 的单个封存快照。`hour_start` 是 UTC Unix 秒、整小时；`interface` 是网卡名；`rx_bytes/tx_bytes/syn_packets/rst_packets` 为非负 JSON 整数或 `null`；`covered_seconds` 为 0–3600；`flags` 为简短的 snake_case 标记；`services`、`ports`、`peers` 分别按 `unit`、`protocol`/`port`、`ip` 加上 `rx_bytes/tx_bytes` 上报。具体见 [采集协议](../../../nodeaudit/README.md)。成功或同一小时同一数据重传均返回 HTTP 200 及 `data.hour_start`，另带 `data.duplicate`。同小时不同数据返回 409；超出面板 72 小时补传窗返回 410；不合规返回 422；限流返回 429。收到明确确认后节点才推进游标。

## 留存与故障排查

- `TRAFFIC_AUDIT_HOST_DAYS` 默认 90 天（3–90）；`TRAFFIC_AUDIT_PEER_DAYS` 默认 7 天（不超过整机留存）；`TRAFFIC_USAGE_DAYS` 默认 60 天（30–90）。`traffic-audit:prune` 按时间索引批量删除过期统计。删除宿主机撤销采集凭证，旧宿主机数据仍保留到期；删除用户同时移除其新交叉统计。
- `TRAFFIC_USAGE_ENABLED=false` 只停止接收新的代理统计及定时消费，不关闭整机审计，也不改原来扣费。`traffic-audit:flush` 可手工检查后台消费。默认使用同一 Redis 服务的独立、短超时连接；可配置 `TRAFFIC_USAGE_REDIS_URL` 指向独立实例。建议 `noeviction`，按需要启用 AOF。共享 Redis 本身失效时，原系统的队列与缓存仍有各自的故障行为。
- `TRAFFIC_USAGE_MAX_PENDING_BATCHES` 默认每个分片 256 批（总共 4 个分片，每批最多 1,000 行）。流满或 Redis 不可用时，新统计可缺数并限频记日志；不会为了继续接收而淘汰未消费批次。数据库聚合与消费游标同一事务，Redis 条目只在提交后裁剪。不要把 Redis 快照/故障恢复当作无损保证；旧节点没有稳定批次 ID，面板无法区分响应丢失后的重传和新的同值增量。
- 若宿主机审计图无数据，先确认节点网卡与定时任务、凭证是否已撤销、本地采集和上传日志及小时窗口。查不到对端时，检查是否关闭 Top-IP、是否超过留存，或该系统是否支持相应 nft 计数。没有运行中面板或宿主机时，不能用空白界面承诺采集成功。

## 测试

在隔离数据库执行 `vendor/bin/phpunit --bootstrap vendor/autoload.php tests/Feature/Traffic/TrafficAuditTest.php`。设置 `TRAFFIC_AUDIT_TEST_REDIS=1` 和测试 Redis 的连接参数后，运行含真实 Redis Streams 的上报到查询回归；不要把 `RefreshDatabase` 测试指向生产数据库。安装脚本和 `nftables` 能力应另在具备 systemd 的 Linux 节点验证。
