@if($admin)
    <header class="page-intro admin-traffic-heading">
        <span class="traffic-heading-mark" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" focusable="false">
                <path d="M3 4v16h18M7 14l4-4 4 3 5-6" />
            </svg>
        </span>
        <div>
            <h1 id="traffic-heading" tabindex="-1">流量监测</h1>
            <p>核对用户用量，排查宿主机流量。</p>
        </div>
    </header>
@else
    <header class="page-intro">
        <p class="eyebrow">用户面板 · 代理用量</p>
        <h1 id="traffic-heading" tabindex="-1">使用量账本</h1>
        <p>按日期和节点查询本账号的代理用量。</p>
    </header>
@endif
@if($admin)
    <p id="checking-session" class="status" role="status" hidden>正在验证后台会话…</p>
    <section class="sheet login" id="signin" aria-labelledby="signin-title" hidden>
        <h2 id="signin-title">登录后台后查看</h2>
        <p id="signin-status" class="status" role="status"></p>
        <a id="signin-back" href="{{ route('admin.index', [], false) . '#/sign-in' }}">前往后台登录</a>
    </section>
@else
    <noscript><p>此页面需要启用 JavaScript 才能登录和查询。</p></noscript>
    <section class="sheet login" id="signin" aria-labelledby="signin-title" hidden>
        <h2 id="signin-title">登录后查看</h2>
        <p id="signin-status" class="status" role="status"></p>
        <form id="signin-form" method="post" class="login-form">
            <label for="signin-email">邮箱</label>
            <input id="signin-email" type="email" autocomplete="username" autocapitalize="none" required>
            <label for="signin-password">密码</label>
            <input id="signin-password" type="password" autocomplete="current-password" required>
            <button id="signin-submit" class="primary" type="submit">登录</button>
        </form>
        <p class="note">也可先<a href="/#/traffic">返回面板</a>登录，再打开账本。在此登录仅用于本页，不写入面板会话；刷新后需重新验证。</p>
    </section>
@endif

<div id="workspace" hidden>
    @if($admin)
        <div class="traffic-tab-rail">
            <div class="traffic-tabs" role="tablist" aria-label="流量监测视图">
                <button type="button" role="tab" id="proxy-tab" aria-selected="true" aria-controls="proxy">用户用量</button>
                <button type="button" role="tab" id="host-tab" aria-selected="false" aria-controls="host" tabindex="-1">宿主机流量</button>
            </div>
        </div>
    @endif

    <section class="sheet" id="proxy" @if($admin) role="tabpanel" aria-labelledby="proxy-tab" @else aria-labelledby="proxy-title" @endif>
        <div class="usage-toolbar">
            <header class="section-heading">
                <h2 id="proxy-title" tabindex="-1">{{ $admin ? '用户总用量' : '我的代理用量' }}</h2>
                @if($admin)
                    <p>按所选日期统计倍率用量。点邮箱查看节点明细。</p>
                @else
                    <p><strong>倍率用量</strong>按节点倍率折算。<strong>原始用量</strong>是折算前记录的字节数。MiB、GiB 等单位按 1024 进位。</p>
                @endif
            </header>
            @if($admin)
                <details class="proxy-filters">
                    <summary>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true" focusable="false">
                            <path d="M4 6h16M7 12h10M10 18h4" />
                        </svg>
                        <span>筛选与汇总方式</span>
                    </summary>
                    <div class="proxy-filter-fields">
            @endif
            <form id="proxy-form" class="filters" aria-describedby="proxy-filter-note">
                <label>开始日期（含）
                    <input type="date" name="from">
                </label>
                <label>结束日期（不含）
                    <input type="date" name="to">
                </label>
                <label>汇总方式
                    <select name="group_by">
                        @if($admin)
                            <option value="user">按用户</option>
                        @endif
                        <option value="day">按日</option>
                        <option value="node">按节点</option>
                        <option value="day,node">按日和节点</option>
                        @if($admin)
                            <option value="day,user">按日和用户</option>
                            <option value="day,user,node">按日、用户和节点</option>
                            <option value="user,node">按用户和节点</option>
                        @endif
                        <option value="">仅看合计</option>
                    </select>
                </label>
                <label>节点 ID
                    <input type="text" inputmode="numeric" name="node_id" pattern="[1-9][0-9]*" placeholder="全部节点">
                </label>
                @if($admin)
                    <label>用户 ID
                        <input type="text" inputmode="numeric" name="user_id" pattern="[1-9][0-9]*" placeholder="全部用户">
                    </label>
                @endif
                <button class="primary" type="submit">查询</button>
            </form>
            <p id="proxy-filter-note" class="note">两项日期都留空时，按面板时区查最近 7 天（含今天）。最多查询 90 天；实际区间受数据留存限制。</p>
            @if($admin)
                    </div>
                </details>
            @endif
        </div>
        <p id="proxy-status" class="status" role="status" tabindex="-1"></p>
        <div id="proxy-results" hidden>
            <div class="proxy-meta-bar">
                <p class="note" id="proxy-meta"></p>
                @if($admin)
                    <button type="button" id="proxy-users-overview" class="cell-link" hidden>返回用户总用量</button>
                @endif
            </div>
            <div id="proxy-scroll" class="table-scroll" tabindex="0" role="region" aria-label="代理用量表">
                <table id="proxy-table"></table>
            </div>
            <nav class="paging" id="proxy-pages" aria-label="代理用量分页" hidden>
                <span id="page-number"></span>
                <button id="page-prev" type="button">上一页</button>
                <button id="page-next" type="button">下一页</button>
            </nav>
        </div>
    </section>

    @if($admin)
        <section class="sheet" id="host" role="tabpanel" aria-labelledby="host-tab" hidden>
            <header class="section-heading">
                <h2 id="host-title" tabindex="-1">宿主机流量</h2>
                <p>网卡接收（RX）与发送（TX）不等同于代理用量。</p>
            </header>
            <div class="filters" aria-label="宿主机筛选">
                <label>时段
                    <select id="host-window">
                        <option value="24h">最近 24 小时</option>
                        <option value="48h">最近 48 小时</option>
                        <option value="7d">最近 7 天</option>
                        <option value="30d">最近 30 天</option>
                        <option value="90d">最近 90 天</option>
                    </select>
                </label>
                <label class="host-field">宿主机
                    <select id="host-machine"></select>
                </label>
                <button id="host-refresh" type="button">刷新</button>
            </div>
            <p id="host-status" class="status" role="status"></p>

            <figure class="subsection" id="host-trend" aria-labelledby="trend-title" hidden>
                <figcaption>
                    <h3 id="trend-title">流量趋势</h3>
                    <p class="note" id="summary-meta"></p>
                    <p class="note">缺测处断线，不按零计；未完整覆盖的时间桶仅显示已有观测。</p>
                </figcaption>
                <div id="trend" class="trend" hidden></div>
                <details id="trend-detail" hidden>
                    <summary>查看趋势明细</summary>
                    <p class="note">已核验代理用量凭机器上报凭证确认归属；配置归属仅按节点配置推断，不计入已核验用量。仅在网卡和已核验代理均完整覆盖时展示观察差（网卡 RX + TX 减去已核验原始），它不代表非代理流量。</p>
                    <div class="table-scroll" tabindex="0" role="region" aria-label="趋势明细表（可横向滚动）">
                        <table id="trend-table"></table>
                    </div>
                </details>
            </figure>

            <section class="subsection" id="host-rank" aria-labelledby="rank-title" hidden>
                <div class="subsection-heading">
                    <h3 id="rank-title">流量排行</h3>
                    <label>维度
                        <select id="rank-dimension">
                            <option value="unit">Unit · 服务单元</option>
                            <option value="port">Port · 端口</option>
                            <option value="peer">Peer · 对端</option>
                        </select>
                    </label>
                </div>
                <p id="rank-status" class="status" role="status"></p>
                <div id="rank-results" hidden>
                    <p id="rank-meta" class="note"></p>
                    <div id="rank-scroll" class="table-scroll" tabindex="0" role="region" aria-label="流量排行表">
                        <table id="rank-table"></table>
                    </div>
                </div>
            </section>
        </section>
    @endif
</div>
