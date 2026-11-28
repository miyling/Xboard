# Xboard 宿主机流量采集器

该采集器在 Linux 节点宿主机上运行，不是面板插件。它只收集计数器，不抓包，不解析代理流量，也不参与扣费。面板管理员先为该宿主机签发专用采集 token；一台宿主机只应运行一个采集器。不要复用节点 token 或管理员 token。

## 安装与维护

需要运行 systemd ≥ 247 的 Linux 宿主机、`/usr/bin/python3` ≥ 3.9（含 SQLite 和 TLS 模块）、nftables 和可用的系统 CA。建议 Linux 5.15+、nft 1.0+；发行版有回移植时以 `--dry-run` 的 nft 检查为准。配置的网卡需已存在。请在宿主机上安装，不要给代理容器额外赋予防火墙权限。

从可信的同版本 Xboard 发布目录取得整个 `nodeaudit/`；脚本不下载或执行远程二进制。在该目录下执行：

```sh
cp config.example.json traffic-audit.local.json
# 编辑复制出的 JSON，至少替换面板 URL、网卡名和实际监听端口。
sudo install -m 0600 /dev/null /root/xboard-audit.token
sudoedit /root/xboard-audit.token
# 文件内仅粘贴面板签发的 token。不要把它写到命令行或 JSON 里。
sudo ./install.sh --config ./traffic-audit.local.json --token-file /root/xboard-audit.token --dry-run
sudo ./install.sh --config ./traffic-audit.local.json --token-file /root/xboard-audit.token
```

`--dry-run` 读取网卡、systemd 和 nftables，用 `nft --check` 检查将使用的独立规则，不安装、启停服务、应用防火墙规则或联网。仅看 JSON 可用 `python3 -I traffic-audit.py check-config --config config.example.json`。首次安装需要显式配置与 token 文件；重跑 `sudo ./install.sh` 会保留已有配置和凭证、升级脚本及 unit 文件。用 `--config` 或 `--token-file` 显式替换对应文件。轮换 token 要确认属于**同一台**面板宿主机；改变面板或宿主机身份时不要复用原来的待传缓冲。

配置落在 `/etc/xboard-traffic-audit/config.json`；token 以 root 专用文件 `/etc/xboard-traffic-audit/panel.token` 保存，由 systemd `LoadCredential` 交给上传服务。两个服务各用独立 UID，只共享状态目录；采集服务只有 `CAP_NET_ADMIN`（nft 读写所需），不访问 token 或发起 IP 网络连接，上传服务无 capability。根目录下的输入 token 文件安装成功后可按本机凭证管理规范处理。

安装会为已发现的服务写入自有 `IPAccounting=yes` drop-in 并 reload systemd 配置，**不会重启任何代理**；部分运行中的 unit 需下次维护重启后才有计数。新装/改名的代理可重跑安装更新 drop-in。`IPAccounting` 依赖 systemd、cgroup v2 与内核的 cgroup BPF 支持；不能读取就只标记该维度不完整。编辑配置后重跑安装可同步 drop-in 和计数规则；规则配置变化可能让当前小时明细不完整。

```sh
systemctl list-timers 'xboard-traffic-audit-*'
sudo journalctl -u xboard-traffic-audit-sample.service -u xboard-traffic-audit-push.service
sudo /usr/bin/python3 -I /usr/local/lib/xboard-traffic-audit/traffic-audit.py status
sudo ./uninstall.sh --dry-run
sudo ./uninstall.sh
```

卸载只移除自有 unit、计数表和有管理标记的 drop-in；不 flush 全机 ruleset，也不重启代理。保留 `/etc/xboard-traffic-audit/`（含仍有效的 token）、`/var/lib/xboard-traffic-audit/` 和服务账号以便恢复。永久停用时，在面板撤销 token，再按本机规范处理凭证和缓存备份。

## 配置和统计口径

| 字段 | 含义 |
| --- | --- |
| `panel_url` | 必填，可信面板的 HTTPS 基址，不含查询参数、片段或凭证。 |
| `interface` | 必填，一块 Linux 网卡的名称，例如 `ens3`。网卡 RX/TX 只读此接口的 `/sys/class/net` 累计值。 |
| `discover_units` / `units` | 默认发现已安装的常见 `xboard-node`、`V2bX`、`XrayR`、`sing-box`、`xray` 等 `.service`。`units` 可补充精确的名称（含已实例化的模板 unit）；关闭发现时只用显式列表。最多上报 64 个。 |
| `ports` | 给出监听端口和 `tcp` 或 `udp`。本机入向按目的端口、出向按源端口累计，最多 128 项；未配置端口不会主动猜测。 |
| `top_peers` / `peer_set_size` | 默认每小时上传观测到的前 20 个对端 IP，最大 50，`0` 禁用新采集；已经封存的缓冲不会改写。IPv4/IPv6 × 入/出向分别限制集合容量（默认 512、最大 1024），元素 10 分钟不活跃后过期；小时累加也限制候选 IP 数。只应在允许运营侧查看真实 IP 时启用。 |

- nftables 只创建 `inet xboard_traffic_audit`，在 `input`/`output` hook（优先级 `-5`）上匹配指定网卡。规则只有计数和对端集合更新，无放行/拒绝规则，独立 base chain 的默认 `accept` 不绕过其它 base chain；不会去改其它表。同名表若不是采集器创建的，就拒绝接管。宿主机重启或防火墙管理器移除该表后会重建，仅从新基线计算。
- 明细覆盖本机终结/发起的流量，包括常见 host-network 代理。**Docker bridge、DNAT 后走 `forward` 的容器、其它网卡、此前已被拒绝/卸载的包不保证覆盖**；本机 DNAT 后看到的端口可能是转换后的端口。网卡计数仍可能包含这些流量。不要将 unit、端口、对端和网卡加总，也不要把它们视为代理用量。unit 计数针对 cgroup 的套接字，可能包含回环和其它网卡。
- `syn_packets` 只数指定网卡、本机 `input` 上 SYN 已置且 ACK 未置的 TCP 包；`rst_packets` 独立数同一路径上 RST 已置的 TCP 包。重传单独计包，不等同于连接数或攻击次数。没有可读的 TCP 包计数区间时上传 `null`。
- 对端是这个观测点的入向源地址/出向目的地址，不代表 Xboard 用户身份。排名按观测到的 RX+TX，动态集合容量、过期和采样都会使排名近似；`peers_set_full`、`peers_partial`、`peers_truncated` 标示观察到的限制，即使未出现也不是全量 IP 统计。采集器不记录包内容，但状态库及上传明细含真实对端 IP，应限制访问。
- 每分钟建立累计计数的差分基线。运行正常时，把 UTC 小时边界后 5 秒内的网卡读取归位到该边界，完整小时为 `covered_seconds=3600`；这是采样近似而非逐包切点。跨错桶、较长中断、读失败、计数回退、设备或服务重启时不补分、不把新累计绝对值当成增量。无法归属的区间丢弃，保留剩余的有效部分与质量标记；网卡完全没有有效区间则 RX/TX 是 `null`，不是 0。可用维度仍各自统计。未采到的单位/端口明细可以为空，不能当成测得的零。

## 上传与本地缓冲

`sample` 定时封存已结束的 UTC 小时，`push` 每约五分钟尝试一次（有抖动），按旧到新向 `/api/v2/traffic-audit/ingest` 逐小时 POST。验证 TLS 证书与主机名，不跟随重定向、不使用环境代理。只有 HTTP `200` 且 JSON `data.hour_start` 是本次小时的整数秒值才写入 SQLite 成功游标；响应丢失时以同一正文重传，面板返回相同小时的重复确认也算成功。遇到第一个失败即停止本轮，后续由 timer 再试；`401` 请检查凭证，`409`/`422` 请排查面板日志或契约问题，不通过跳过错误来制造成功记录。每次进程最多上传 12 个小时。

保留最近 48 个已结束的 UTC 小时和当前采样基线，状态库位于 `/var/lib/xboard-traffic-audit/buffer.sqlite3`。SQLite 主库限 20 MiB，使用会随事务清理的回滚日志而非 WAL，给最坏情况下的日志、锁文件与页开销留余量，整个缓存预算 48 MiB；请使用本地文件系统，不在此目录保存备份。过期时并不会把未确认小时视为成功：`status` 可查 `evicted_without_confirmation`，其中起止时间只表示损失范围，不代表中间每个小时都丢失；下一批新封存的快照会带 `buffer_gap` 标记直到成功确认该状态。采集器回来时会在保留窗内生成明确缺测的小时；超窗的数据无法补传。

开发验证：配置和脚本语法通过；临时 SQLite 和内存传输验证了 UTC 封存、采样缺口、48 小时淘汰、严格确认及有序重放。隔离 Linux 网络命名空间实测了 nft 检查/应用、IPv4/IPv6 对端、双向 TCP/UDP 端口和入向 SYN 增量。使用本地 HTTPS 和实际 Xboard 验证了面板已提交但回执丢失时游标不推进、重复上报不累加。未在真实宿主机安装、卸载或推送；完整 systemd 沙盒、cgroup BPF 和生产环境仍需验收。
