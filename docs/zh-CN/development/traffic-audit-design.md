# 宿主机流量审计与代理交叉统计

状态：**历史草案，不是最终部署指引**。后续已决定直接接入 Xboard 核心和用户页面，不做插件，也不复制未核实的参考源码。实际路由、口径和部署见[用户用量与宿主机流量审计](traffic-audit.md)。本文保留原有选型和约束分析，依据 Xboard `master` 的 `d826a3b32f73bde24acce2a3ab033c6538ce121d`。参考项目的匿名 GitHub 访问返回 404，源码和许可暂未核实；详见[上游调研记录](xray-panel-traffic-research.md)。

## 1. 现有代码和扩展点

- `app/` 是 Laravel 12 面板；源码配置版本为 `1.0.0`，不代表运行环境的发布版本。[依赖声明](../../../composer.json#L13-L25) · [版本配置](../../../config/app.php#L192)
- `ServerMachine` 对应 `v2_server_machine`，`v2_server.machine_id` 可空，一台宿主机可绑定多个节点。`parent_id` 不是宿主机归属。改绑和删机没有可查询的绑定有效期；现有负载历史记录的是速率/负载样本，不是字节累计。[宿主机迁移](../../../database/migrations/2026_04_11_000001_add_machine_support.php#L10-L40) · [解绑与删机](../../../app/Http/Controllers/V2/Admin/Server/MachineController.php#L128-L142) · [负载上报](../../../app/Http/Controllers/V2/Server/MachineController.php#L87-L115)
- `plugins/` 和 `plugins-core/` 有插件加载机制。第三方插件能加载迁移、HTTP 路由、视图、命令与 `schedule()`；部署用的 `plugins/` 被 Git 忽略，不能只把实现放进去而不保留可分发、可版本化的源码。推荐独立 `traffic_audit` 插件包，部署到现有插件目录；一期宿主机接收、存储和查询不改核心。动态注册路由与 Octane 启停、升级、卸载要做集成验证。[插件安装](../../../app/Services/Plugin/PluginManager.php#L184-L225) · [路由加载](../../../app/Services/Plugin/PluginManager.php#L118-L151) · [启用与调度](../../../app/Services/Plugin/PluginManager.php#L600-L665) · [部署目录规则](../../../plugins/.gitignore#L1-L2)
- V1 `UniProxy/push`、V2 `push`、V2 `report` 经过 `ServerService::processTraffic()`；Tidalab 的兼容入口绕过它，但都到 `UserService::trafficFetch()`，此处先确定倍率、应用两个过滤 hook，再每千条派发扣额、用户统计、节点统计三个 Job。实际路径包括机器模式，不能只改 `UniProxyController`。[V1 路由](../../../app/Http/Routes/V1/ServerRoute.php#L14-L42) · [V2 路由](../../../app/Http/Routes/V2/ServerRoute.php#L15-L26) · [合并上报](../../../app/Http/Controllers/V2/Server/ServerController.php#L45-L76) · [汇合点](../../../app/Services/UserService.php#L117-L131)
- `TrafficFetchJob` 更新 `v2_user.u/d` 配额计数；`StatUserJob` 按用户、倍率、日期统计，每条每方向折算后取整；`StatServerJob` 按节点、协议、日期统计原始字节，**不乘倍率**。两个统计 Job 都在执行时切日，而非采样时；旧表定期删掉约两个月前的数据。管理 `StatController` 读两张拆开的表，不能反推用户与节点的交叉分布。[扣额任务](../../../app/Jobs/TrafficFetchJob.php#L32-L49) · [用户统计](../../../app/Jobs/StatUserJob.php#L48-L102) · [节点统计](../../../app/Jobs/StatServerJob.php#L50-L64) · [管理排行](../../../app/Http/Controllers/V2/Admin/StatController.php#L430-L480) · [清理](../../../app/Console/Commands/ResetLog.php#L42-L46)
- 后台是 React 构建产物子模块 `xboard-admin-dist`，本地未初始化、没有后台源码。插件路由不会自动套管理前缀或权限；管理 API 现有 `admin` 中间件通过 Sanctum 校验 `is_admin`，后台没有启用可直接共享的 Cookie 登录会话。[前端子模块](../../../.gitmodules#L1-L3) · [管理前缀](../../../app/Http/Routes/V2/AdminRoute.php#L25-L32) · [管理员鉴权](../../../app/Http/Middleware/Admin.php#L19-L28) · [中间件组](../../../app/Http/Kernel.php#L31-L54)

## 2. 口径、归属与时间

| 数据 | 含义 | 能否相加或相减 |
| --- | --- | --- |
| 网卡实测 RX / TX | 指定公网网卡的字节差分；原值，不乘倍率 | 不与 unit、端口或对端计数相加。每包可以同时出现在这些视角中 |
| unit、监听端口、对端 IP | `IPAccounting` 的 unit socket 字节；nft 规则覆盖的 TCP/UDP 监听端口与 IPv4/IPv6 对端字节 | 分开排序。unit 可含本机互访和多网卡流量；nft 不等于网卡计数。SYN/RST 是包计数，不是攻击次数 |
| 代理原始 `u/d` | 面板收到的用户上传/下载，按上报时归属累计 | 仅用 `u+d` 与同窗网卡 `RX+TX` 做观察性比较；不能把 `u` 等同 `RX`、`d` 等同 `TX` |
| 代理倍率 `u/d` | 按入口解析出的有效倍率逐用户、逐方向取整再聚合，沿用 `StatUserJob` 的折算规则 | 单列展示；不参与网卡差额，不用结果重新扣费 |

例如，用户通过代理下载 1 GiB，若代理从同一公网网卡取回数据再经它发给用户，仅业务数据就可能计作约 1 GiB RX + 1 GiB TX，而代理只报告约 1 GiB 下载。界面中的字节差值不是“非代理流量”，更不是欠费。缺测、分流覆盖不足、代理流仍排队或没有观测时，不拿 `0` 计算差值；负数不截断。整机和代理属于独立数据来源。

- 宿主机小时用 UTC Unix 秒、左闭右开 `[hour_start, hour_start+3600)`，只接收已结束小时。观察值另带实际采样边界和质量标记。代理小时按面板接收时间归桶；旧节点报文没有可信的原始采样时间，因此可能跨桶。代理日交叉同样按接收时间，日切用现有 `Asia/Shanghai`；不照抄旧 Job 的执行时间。页面/API 返回时区、请求范围、有效范围、数据最早可用时间和质量。
- 代理收件保存已解析的 `Server.id` 和当时的归属。机器模式用鉴权后的 `machine_info`（`verified`）；共享节点 token 上只能知道面板配置的 `machine_id`，即使启用兼容归属也单列为 `configured`，不冒充已验证。未绑定或共用一个逻辑节点 ID 的多机流量不能凭旧报文拆开。节点当天换机，之后的上报归新机，旧数据不重算。[机器凭证与节点归属校验](../../../app/Http/Middleware/ServerV2.php#L57-L95) · [旧鉴权](../../../app/Http/Middleware/Server.php#L16-L55)
- 一期从启用后开始对照，不默认回填。已确认归属不变的旧节点可另做标明“旧表日级”的只读参考，但不能拆为小时或从用户表反推；切日和重试语义不能混入主趋势。交叉数据从启用自己的采集后才可查。没有数据不等同于流量为零。

## 3. 插件 Migration 草案

字节及包数使用 64 位非负整数；请求校验范围，JSON 输出大整数为十进制字符串，避免浏览器精度损失。快照字段不保存用户邮箱、网关凭证或包内容。下面的 `PK` 均为数据库唯一约束，不靠应用先查后写。

| 表 | 主键和主要字段 | 附加索引 / 留存 |
| --- | --- | --- |
| `v2_traffic_audit_credential` | `machine_id` PK；`token_hash` 唯一、`collector_id`、`rotated_at`；一次展示明文 | 凭证随宿主机删除/撤销而失效；不复用已有机器 token |
| `v2_traffic_audit_hour` | PK `(machine_id,hour_start)`；`rx_bytes/tx_bytes` 可空、`syn_packets/rst_packets`、采样起止、网卡、覆盖/质量、`payload_digest`、`received_at` | `(hour_start,machine_id)`；默认 90 天 |
| `v2_traffic_audit_service_hour` | PK `(machine_id,hour_start,unit_name)`；`ingress_bytes/egress_bytes`、质量 | `(hour_start,machine_id)`；同整机小时留存 |
| `v2_traffic_audit_port_hour` | PK `(machine_id,hour_start,l4,port)`；`rx_bytes/tx_bytes` | `(hour_start,machine_id)`；同整机小时留存 |
| `v2_traffic_audit_peer_hour` | PK `(machine_id,hour_start,address_family,address_key)`；规范化 IPv4/IPv6、`rx_bytes/tx_bytes` | `(hour_start,machine_id)`；默认 7 天，开关和每小时 K 可配置 |
| `v2_traffic_proxy_machine_node_hour` | PK `(machine_id,hour_start,server_id,attribution)`；`raw_u/raw_d/rated_u/rated_d`、接收批次数 | `(hour_start,machine_id)`；默认 90 天。保存接收时的归属，不回查当前绑定 |
| `v2_traffic_audit_stream_cursor` | PK `(stream_shard)`；流世代、已提交的 Redis ID、更新时间 | 每分片一行；跟投影生命周期，不为每个事件保留长期凭条 |
| `v2_traffic_proxy_day`（二期） | PK `(stat_date,user_id,server_id)`；`raw_u/raw_d/rated_u/rated_d` | `(user_id,stat_date,server_id)`、`(server_id,stat_date,user_id)`；默认 60 天，可配置 30–90 天 |

宿主机小时和所有本小时明细在一次数据库事务中提交。历史不随核心删除宿主机或节点而级联消失，仍按原 ID 展示并到期清理；不保存可变关联来推断旧时归属。凭证可直接级联删除。插件 `schedule()` 每天按时间索引小批清理，先短留存的对端维度，再清过期小时及其子项和代理统计，避免大事务；查询也应用有效留存下限，不等清理完成才隐藏过期数据。先验证 MySQL/MariaDB、SQLite；若目标部署用 PostgreSQL，补对应迁移与批量累加契约测试。插件禁用默认保留数据但停采集、停调度；长期停用继续受运营清理策略约束，卸载的实际迁移回滚必须先验证，生产操作先备份。

容量按实际活跃组合估算，不按全量用户 × 节点笛卡尔积建行。对端上界约为 `宿主机数 × 24 × 7 × K` 行；交叉上界估算为 `每日活跃用户-节点组合数 × 留存天数`。对端默认候选 K=20，可禁用；压测后调整。服务和端口条目在采集端、接收端都封顶。查询范围和分组组合受限，使用严格白名单、最大行数与分页，不放行任意字段、表达式或排序。

## 4. HTTP 路由及鉴权

下表是待确认的 REST 契约草案；`{secure_path}` 按 Xboard 已有配置解析，不是硬编码的 `/admin`，也不是鉴权。管理员路由统一挂 `admin`，变更凭证记脱敏操作日志；代理/主机字节数据与凭证绝不进入原始请求日志。对端 IP 是敏感数据，admin-only、同源、`no-store`、不接入外部分析或地理库。

| 方法和路径 | 认证及行为 |
| --- | --- |
| `POST /api/v2/traffic-audit/ingest` | HTTPS `Authorization: Bearer`，每机专用、可轮换的采集凭证；仅有写入权限。由凭证推导 `machine_id` 并检查宿主机状态，不信任体内机号；每机一个授权采集者。请求体和明细数量限额，验 schema 版本、小时、时钟偏差、非负计数，按凭证及可信来源限速 |
| `POST /api/v2/{secure_path}/traffic-audit/machines/{id}/credential`、`DELETE` 同路径 | 管理员签发/轮换、撤销；明文只在签发响应出现，面板数据库仅存高熵 token 的哈希，不使用共享 server token 或具有管理权限的 token |
| `GET /api/v2/{secure_path}/traffic-audit/machines/{id}/summary?window=24h` | `24h/48h/7d/30d/90d`；短窗按小时，长窗按面板日聚合，日边界不满可标明。返回网卡 RX/TX、代理原始/倍率字节、采样范围与质量；不读取未结束的整机小时 |
| `GET /api/v2/{secure_path}/traffic-audit/machines/{id}/rankings?window=7d&dimension=peer` | `unit/port/peer`；对端按已保存的每小时 Top-K 汇总，为近似排名；30/90 天请求明确只展示实际有留存的部分，不伪装全窗精确排名 |
| `GET /api/v2/{secure_path}/traffic-audit/proxy?from=YYYY-MM-DD&to=YYYY-MM-DD&group_by=day,user,node` | 二期；半开日区间，任意维度子集（省略则只返回合计）；支持 `user_id`、`node_id` 和分页；按原始或倍率值排序时保留含义。以 ID 聚合、名称只作显示 |

接收端以 `(machine_id,hour_start)` 为幂等键，摘要只涵盖校验、规范化后的业务数据，不含服务器接收时间或凭证。先到的合法已封存快照生效；同内容重传返回 `200` 和相同确认，不重复写入/累加。同小时不同正文返回 `409`，不能通过重放覆盖已确认数据。事务提交后才返回确认；`401/403` 为凭证/宿主机问题，`422` 为非法数据，`429/5xx` 可退避重试，超补传窗口返回明确过期错误。面板补传准入建议 72 小时，宽于节点 48 小时，并受相应统计保留期约束。

## 5. Linux 采集、Push 与部署

1. **采集与上传分开。** 定期读 Linux 网卡累计值、指定 systemd units 的 `IPAccounting`、独立 `inet` nft 表里的端口、对端和 TCP 标志计数。不抓包、不收 payload、不改流量放行策略。默认发现 `xboard-node`、`V2bX`、`XrayR`、`sing-box`、`xray` 等常见 unit，并支持配置增补。默认覆盖指定公网网卡上的本机/host-network 路径；Docker bridge、DNAT/转发和多网卡不能未经实测即声称明细完整，标明覆盖范围和未覆盖项。
2. **小时快照封存。** 本地短周期读数、差分与小时边界采样，处理首次建基线、网卡重建、服务重启、nft 表重建、时钟跳变和读取失败。计数器回退不能产生负数或虚假突增；没有足够信息就标缺测或不完整，不把跨多小时的差值均摊为真实小时。对端动态计数限制键数量与内存，记录截断状态；系统不支持 unit 计数时只降级该维度，不能伪造零。SYN 默认指不带 ACK 的 SYN 包，RST 指带 RST 的包。
3. **`push` 模式。** SQLite 保存封存快照和成功上报小时游标。一个上传实例按小时从旧到新发送，明确收到同一小时的提交确认后才事务性推进游标；遇连接失败、超时或响应丢失，不推进，之后重传。采集仍可继续。48 小时 / 48 MiB 是本方案对本地重放和磁盘的默认目标；容量预算包含 SQLite 日志/WAL，先清已确认记录，再按策略淘汰最老记录并留下缺口标记。超过时间/容量不会无限堆积，也不冒充确认成功。冲突或无效快照报警，不静默跳过。
4. **一键脚本。** 分发固定版本且可校验的安装包，本地执行安装而非远程脚本直管道。预检 Linux、systemd、Python/SQLite、nftables、权限、网卡和 HTTPS 连通性；支持 `--dry-run`、`--token-file`、自定义网卡和额外 unit/端口。普通配置可用 `/etc/traffic-audit.json`，不含明文凭证；root 保存凭证，由 systemd 凭证机制交给非 root 上传服务，采集服务不读上传凭证。安装只加自己的 systemd drop-in、timer 和 nft 表；默认不重启代理，开启 `IPAccounting` 如需重启由管理员在维护窗执行。上传 timer 在已封存小时后运行并设抖动/退避；`Persistent` 只触发启动后补跑，真正补传靠 SQLite。卸载仅移除自有服务、timer、规则和 drop-in，保留本地缓冲和配置；显式清除模式需确认。不会清空全机防火墙。Windows 或缺少对应能力的平台不宣称支持整机采集。[Linux 网卡文档](https://docs.kernel.org/networking/statistics.html) · [systemd IPAccounting](https://www.freedesktop.org/software/systemd/man/latest/systemd.resource-control.html#IPAccounting=)

## 6. Redis 投影：不改核心扣额

- **一个入口。** 只订阅一次 `UserService::trafficFetch()` 中最后经过的兼容 filter，校验优先级不会截在其他会改数据的 filter 前面，观察后原样返回参数。隔离异常和超时；不拦截原来的扣额、StatUser/StatServer、Horizon 三条 Job 链路。没有“核心三账全部提交”的现成事件，因此新表表示插件收到的上报，不声称已完成核心扣款。若现有过滤顺序无法保证，才考虑在两个 filter 之后加一个最小的只读观察点。
- **请求路径。** 将受限批次及接收时的节点 ID、归属、时间和倍率写入少量固定分片的 Redis Streams，按节点分片。不逐行写 SQL。阶段一只持久化小时节点汇总；短暂的缓冲尽量不保留用户标识。阶段二才启用用户日投影。缓冲同时限批次大小、条数、最老积压年龄，并做外部指标/限频日志告警。满载时不以 `MAXLEN` 覆盖未提交的批次；推荐审计新流量退让、旧上报继续，页面显示可能缺数。对失败窗口不宣称总量精确。
- **异步合并与幂等。** 插件命令定时取已提交游标之后的有界批次；在内存按主键合并，使用数据库原子 `UPSERT` 累加。把“游标仍是刚才读取的值”（CAS）与所有汇总写入放在同一个数据库事务内；一个分片仅允许一个有效推进。提交后只裁掉已提交前缀（Redis 6.2+ 的 `XTRIM MINID`），不得删未处理条目。事务前崩溃可重做，事务后、清流前崩溃不会二次累加。发现流被重建、位点异常或积压超时显式报告，不自动跳过损失。首版复用插件定时命令，不假定取一个新队列名就会被 Horizon 消费。[Redis `XREAD`](https://redis.io/docs/latest/commands/xread/) · [Redis `XTRIM`](https://redis.io/docs/latest/commands/xtrim/)
- **两种重复要分清。** 上述事务消除的是内部重复消费。现有节点报告没有稳定批次 ID，HTTP 响应丢失后同一增量再次上报仍会被当作第二个报告，不能用内容哈希猜。要做到生产者重传严格去重，需先由节点生成并持久化稳定批次 ID，再让该 ID 贯穿收件/投影；若要求与核心三账一致，还需改核心提交语义。现有示例 Redis 使用 RDB，不是无损承诺；有审计持久性指标时另配独立容量/AOF 并验收恢复，不修改现网默认 Redis 配置。

## 7. 展示、交付顺序与验收

- **阶段一（推荐）**：插件 Migration、授权与接收、Linux 脚本和 timer、宿主机趋势/排行榜、观察性代理小时对照、清理和测试。发布同源轻量只读页面及 REST 文档，不改后台构建产物。独立页只有静态壳，数据由带管理员 Bearer 的 API 取得。默认通过现有 Xboard 登录接口认证，凭证只驻留当前页内存，不放 URL、不依赖读取后台存储；独立登录不宣称后台 SSO。后台菜单/免登录交接只有在核实前端支持后再接。若选择 API 优先，阶段一输出带鉴权及错误、分页、留存、缺测和示例的完整文档，UI 独立排期。
- **阶段二**：复用同一收件模块，加入日 × 用户 × 节点投影及查询。先验至少两个钻取：过滤某用户、`group_by=node`；过滤某节点、`group_by=user`；再验跨天、时段倍率变化、换机和重复消费。不开启二期数据采集则不会预存长期明细。
- **验收**：重复/并发/部分失败/响应丢失；48 小时断网回补及 48 MiB 达上限；IPv4/IPv6、静默小时、采集器/网卡/服务重启、时钟跨小时；无权限/凭证撤销/限流；代理两入口族及机器模式、跨午夜、动态倍率、改绑、旧报文重试和 Redis 崩溃；旧扣额与报文响应不回归；批量清理、插件禁用/升级/卸载、SQLite 和 MySQL/MariaDB，并测长窗索引和并发写入。涉及真实防火墙的测试进隔离 Linux 环境；本轮没有运行这些测试。

## 8. 待确认的设计树

1. 发布范围 → 首批是否只交付整机、小时代理对照，日交叉之后再启用。
2. 对账语义 → 是否接受三列观察值、以原始而非倍率值参与差额；随后再确认共享节点凭证的归属策略及 Docker/NAT 覆盖。
3. 前端承载 → 独立页或只交付 REST 接口；如果独立页，后续再确认登录交接要求。
4. 故障取舍 → Redis 不可用时审计降级、代理照常；如果要计费级完整性，重新设计生产者序列号和持久收件。
5. 上游参考 → 提供固定版本继续核对，或明确允许不复制源码的独立实现。许可核实之前不移植代码；如果核实为 MIT 且复制了实质部分，分发包保留原版权及完整许可声明。
