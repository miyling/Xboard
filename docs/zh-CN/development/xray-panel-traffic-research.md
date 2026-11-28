# xray-panel 流量统计设计调研

## 结论

截至 2026-11-28（UTC），未能通过匿名 GitHub 请求访问 `briqt/xray-panel` 的公开源码，默认分支和完整 commit 均未取得。任务指定的八个文件都无法读取，所以不能确认上游的计数口径、阈值、幂等、留存、UI 文案和实际行为是否一致，也不能确认其许可证。404 不表示仓库一定不存在、已删除或是私有。以下区分可复查的访问结果、独立的平台语义和迁移建议。[仓库 API](https://api.github.com/repos/briqt/xray-panel) · [GitHub 对匿名 404 的说明](https://github.com/github/docs/blob/2ac96dfefa51320cbd1a57bfdae9f70306145a10/content/rest/using-the-rest-api/troubleshooting-the-rest-api.md#L35-L39)

## 上游取证与限制

- 匿名仓库主页、元数据、公开分支与 refs、`HEAD` / `main` / `master` 树、默认提交历史、标签、发行版、fork 和 `HEAD` 归档返回 404。Git Smart HTTP 返回 401，关闭凭据的 `git ls-remote` 未取得 refs。所有者的公开仓库列表可访问，但没有这个仓库名。不能把 `main` 或 `master` 标为已核实分支。[仓库主页](https://github.com/briqt/xray-panel) · [公开分支](https://api.github.com/repos/briqt/xray-panel/branches) · [refs](https://api.github.com/repos/briqt/xray-panel/git/refs/heads) · [HEAD 树](https://api.github.com/repos/briqt/xray-panel/git/trees/HEAD?recursive=1) · [提交历史](https://api.github.com/repos/briqt/xray-panel/commits?per_page=1) · [fork](https://api.github.com/repos/briqt/xray-panel/forks) · [HEAD 归档](https://codeload.github.com/briqt/xray-panel/tar.gz/HEAD) · [Git refs 请求](https://github.com/briqt/xray-panel/info/refs?service=git-upload-pack) · [所有者公开仓库](https://api.github.com/users/briqt/repos?type=owner&per_page=100)
- 下列八个路径逐个以原始文件入口的 `HEAD`、`main`、`master` 访问，均返回 404。对应的文件提交历史也都返回 404。表中是复查入口，不是源码行号引用。未能沿上游路由、调用方、配置或定时器继续追踪，也没有运行上游代码。[`main` 原始文件示例](https://raw.githubusercontent.com/briqt/xray-panel/main/nodeaudit/traffic-audit.py) · [`master` 原始文件示例](https://raw.githubusercontent.com/briqt/xray-panel/master/nodeaudit/traffic-audit.py)

| 目标文件 | 待证内容 | GitHub 复查入口 |
| --- | --- | --- |
| `nodeaudit/traffic-audit.py` | nft 的链、匹配条件、方向和计数范围。systemd 读值和重置处理。时间槽、Top-IP 截断、48 小时与 48 MiB 各约束什么，以及失败是否留下缺口 | [原始 HEAD](https://raw.githubusercontent.com/briqt/xray-panel/HEAD/nodeaudit/traffic-audit.py) · [历史](https://api.github.com/repos/briqt/xray-panel/commits?path=nodeaudit%2Ftraffic-audit.py&per_page=1) |
| `model/hosttraffic.go` | 快照和槽的主键、覆盖或累加、重放及清理行为 | [原始 HEAD](https://raw.githubusercontent.com/briqt/xray-panel/HEAD/model/hosttraffic.go) · [历史](https://api.github.com/repos/briqt/xray-panel/commits?path=model%2Fhosttraffic.go&per_page=1) |
| `handler/hosttraffic.go` | SSH 是否用于拉取、输入输出和失败重试、入库确认、窗口边界及 Top-IP 的聚合来源 | [原始 HEAD](https://raw.githubusercontent.com/briqt/xray-panel/HEAD/handler/hosttraffic.go) · [历史](https://api.github.com/repos/briqt/xray-panel/commits?path=handler%2Fhosttraffic.go&per_page=1) |
| `model/traffic.go` | 日、用户、节点是否形成可交叉查询的粒度。日切时区、写入和留存 | [原始 HEAD](https://raw.githubusercontent.com/briqt/xray-panel/HEAD/model/traffic.go) · [历史](https://api.github.com/repos/briqt/xray-panel/commits?path=model%2Ftraffic.go&per_page=1) |
| `handler/stats.go` | 请求范围和过滤条件，返回的是用户业务流量、节点汇总还是别的口径 | [原始 HEAD](https://raw.githubusercontent.com/briqt/xray-panel/HEAD/handler/stats.go) · [历史](https://api.github.com/repos/briqt/xray-panel/commits?path=handler%2Fstats.go&per_page=1) |
| `web/src/pages/Stats.tsx` | 文案、默认及可选时间窗、时区和用户与节点交叉过滤是否与 API 一致 | [原始 HEAD](https://raw.githubusercontent.com/briqt/xray-panel/HEAD/web/src/pages/Stats.tsx) · [历史](https://api.github.com/repos/briqt/xray-panel/commits?path=web%2Fsrc%2Fpages%2FStats.tsx&per_page=1) |
| `web/src/pages/HostTraffic.tsx` | Top-IP 和缺测提示、窗口选项、对账差异说明是否与实际查询一致 | [原始 HEAD](https://raw.githubusercontent.com/briqt/xray-panel/HEAD/web/src/pages/HostTraffic.tsx) · [历史](https://api.github.com/repos/briqt/xray-panel/commits?path=web%2Fsrc%2Fpages%2FHostTraffic.tsx&per_page=1) |
| `LICENSE` | 是否为 MIT、版权人和许可文本。仓库许可 API 同样返回 404 | [原始 HEAD](https://raw.githubusercontent.com/briqt/xray-panel/HEAD/LICENSE) · [历史](https://api.github.com/repos/briqt/xray-panel/commits?path=LICENSE&per_page=1) · [许可 API](https://api.github.com/repos/briqt/xray-panel/license) |

## 独立证据，不代表上游实现

- **nftables**。`inet` 可覆盖 IPv4 和 IPv6，但实际统计取决于链和规则是否匹配。`input` 处理交付本机的包，`output` 处理本机进程发出的包，`forward` 处理转发给其他主机的包。Linux 6.12 中计数器按命中时的 `skb` 长度增加字节数，并增加一个包。命名状态对象的 `reset` 是读取并重置，不等同于只读 `list`。这些资料不能说明上游用了哪条链、哪些地址或端口，也不能说明它是否实际执行了 `reset`。[nft 官方地址族和 hook](https://netfilter.org/projects/nftables/manpage.html#lbAK) · [nft 官方命名对象操作](https://netfilter.org/projects/nftables/manpage.html#lbAX) · [Linux 固定版计数实现](https://github.com/torvalds/linux/blob/adc218676eef25575469234709c2d87185ca223a/net/netfilter/nft_counter.c#L35-L51)
- **systemd `IPAccounting=`**。所引版本统计 unit 的 IPv4 和 IPv6 socket 流量。socket activation 的 socket unit 与 service unit 分开记账，不能假定只读 service unit 就包含 socket unit。BPF 使用该采集点的 `skb` 长度。未启用或未就绪可能读不到数据，D-Bus 读取失败可返回 `UINT64_MAX`。服务启动有重置计数的路径，重置涉及 ingress 和 egress 的 BPF map 以及保存的累计值。管理器 reload 或 reexec 则不应想当然地视为计数归零，代码可保留此前累计值。[unit 与 socket 归属](https://github.com/systemd/systemd/blob/39c2bf5fa349afae02ee1b8cbfae61fac6ad8aad/man/systemd.resource-control.xml#L754-L774) · [BPF 计数](https://github.com/systemd/systemd/blob/39c2bf5fa349afae02ee1b8cbfae61fac6ad8aad/src/core/bpf-firewall.c#L285-L315) · [D-Bus 读值](https://github.com/systemd/systemd/blob/39c2bf5fa349afae02ee1b8cbfae61fac6ad8aad/src/core/dbus-unit.c#L1522-L1542) · [启动设置重置标志](https://github.com/systemd/systemd/blob/39c2bf5fa349afae02ee1b8cbfae61fac6ad8aad/src/core/service.c#L3662-L3672) · [执行重置](https://github.com/systemd/systemd/blob/39c2bf5fa349afae02ee1b8cbfae61fac6ad8aad/src/core/unit.c#L6226-L6236) · [清理计数](https://github.com/systemd/systemd/blob/39c2bf5fa349afae02ee1b8cbfae61fac6ad8aad/src/core/cgroup.c#L3965-L3995) · [不可用与历史累计](https://github.com/systemd/systemd/blob/39c2bf5fa349afae02ee1b8cbfae61fac6ad8aad/src/core/cgroup.c#L3704-L3743)
- **MIT 的有条件结论**。若固定版本的实际 `LICENSE` 后续确认为标准 MIT，软件的所有副本或实质部分须保留原版权声明及许可声明。实际分发时宜随附完整原许可文本，包括免责条款。标准许可不要求公开自己的修改。没有核实上游 `LICENSE` 和待复制文件的适用许可前，不按 MIT 复制源码，也不自行补写版权人。[SPDX 固定版 MIT 全文](https://github.com/spdx/license-list-data/blob/cc4fe1ac462bd3ad3c81a07234baf7d9541ee871/text/MIT.txt#L1-L18) · [OSI MIT 标准文本](https://opensource.org/license/mit#LicenseText)

## 迁移建议，尚未验证

1. **分开统计口径。** 公网网卡字节以 Linux 网卡计数为准；nft 命中规则的 IP 流量、systemd unit 流量和按用户计的代理业务流量分别命名。它们在不同采集点计数，不能替代用户账单，也不应把差值直接判为错账。展示比较时要标明采集范围、方向、实际查询窗口、时区和缺测状态。不要把对端 IP 当作用户标识。[网卡统计](https://docs.kernel.org/networking/statistics.html) · [nft 采集点](https://netfilter.org/projects/nftables/manpage.html#lbAK) · [systemd 归属](https://github.com/systemd/systemd/blob/39c2bf5fa349afae02ee1b8cbfae61fac6ad8aad/man/systemd.resource-control.xml#L754-L774)
2. **把完整窗口和排名精度写进协议。** 建议按 UTC 存左闭右开时间槽和实际观测边界，用计数世代识别重启或归零。区分零流量、读值不可用和缺槽。跨槽只有一次累积差值时，不插值为精确槽值。每槽若只留 Top-K，合并后不能保证任意窗口的精确 Top-K。比如 A 在两槽各 9 字节，B 和 C 分别只在其中一槽有 10 字节。每槽 Top-1 都会丢掉全窗第一名 A。要么保留足以精确汇总的明细，要么明确标为近似或仅对已保留项排名。
3. **分别定义时限、容量和故障行为。** 把 48 小时、48 MiB 视为待验证候选值。先确定前者限制采集缓存、重放、查询还是数据库留存，后者限制单文件、累计落盘量还是传输体。为落盘、读取和解码分别设边界。采集、磁盘或拉取故障不得阻塞代理业务，超过重放范围的缺口应对操作员可见，不能静默补零。
4. **先设计主动推送的重放，再接日聚合。** 由采集端主动通过 HTTPS 推送已经封存的宿主机小时桶，不引入 SSH 拉取。用宿主机标识与小时起点作为唯一键，同键同内容应答成功但不累加，事务提交且采集端收到明确确认后再推进水位。不要把成功推送等同于窗口齐全。用户与节点的日交叉查询单独定义业务日切、`(用户, 节点, 业务日)` 粒度、补记策略与保留期，不从 Top-IP 或节点审计窗口反推。

## 待确认

请提供可匿名访问的固定 commit 链接和对应分支，或授权读取带完整 commit 标识的本地只读快照，包含目标文件、路由、部署配置、定时任务和 `LICENSE`。拿到材料后再按实际调用链核对写入和清理点、逐页比对文案与 API，并在受控环境验证双栈方向、服务重启、缺槽、重放与跨日数据。当前没有上游源码、运行结果或许可证结论可用于确认这些行为。
