import { mountTrend } from './trend.js';

const root = document.querySelector('main[data-api-base]');
const admin = root.dataset.mode === 'admin';
const apiBase = root.dataset.apiBase.replace(/\/+$/, '');
// 与当前后台构建及默认用户主题保持一致，不在两类会话之间回退。
const panelSessionKey = admin ? 'XBOARD_ACCESS_TOKEN' : 'VUE_NAIVE_ACCESS_TOKEN';
const dayMs = 86_400_000;
const integers = new Intl.NumberFormat('zh-CN');
const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB'];
const byId = (id) => document.getElementById(id);
const signin = byId('signin');
const signinForm = byId('signin-form');
const proxyForm = byId('proxy-form');
const requests = new Map();
let session = null;
let proxyView = null;
let removeTrend = null;
let hostTimezone = 'UTC';
let rankingRange = null;

class ApiError extends Error {
    constructor(status) {
        super(`Traffic API: ${status}`);
        this.status = status;
    }
}

function node(tag, text = '', className = '') {
    const element = document.createElement(tag);
    element.className = className;
    element.textContent = text;
    return element;
}

function status(id, text, error = false) {
    const element = byId(id);
    element.textContent = text;
    element.toggleAttribute('data-error', error);
}

function begin(key) {
    requests.get(key)?.abort();
    const controller = new AbortController();
    requests.set(key, controller);
    return controller;
}

function current(key, controller) {
    return requests.get(key) === controller;
}

async function api(path, { token, signal, params, body } = {}) {
    const url = new URL(path, location.origin);
    if (url.origin !== location.origin || !path.startsWith('/api/') || !url.pathname.startsWith('/api/') || url.search || url.hash) {
        throw new ApiError(0);
    }
    if (params) url.search = new URLSearchParams(params).toString();
    const headers = { Accept: 'application/json' };
    if (token) headers.Authorization = token;
    if (body) headers['Content-Type'] = 'application/json';
    const response = await fetch(url, {
        method: body ? 'POST' : 'GET',
        body: body ? JSON.stringify(body) : undefined,
        headers,
        signal,
        credentials: 'omit',
        mode: 'same-origin',
        redirect: 'error',
        cache: 'no-store',
        referrerPolicy: 'no-referrer',
    });
    if (!response.ok) throw new ApiError(response.status);
    const payload = await response.json();
    if (payload?.data === undefined) throw new ApiError(0);
    return payload.data;
}

function bearer(value) {
    return typeof value === 'string' && value === value.trim() && /^Bearer [A-Za-z0-9._~+/|=-]+$/.test(value) ? value : null;
}

function panelToken() {
    try {
        const stored = JSON.parse(localStorage.getItem(panelSessionKey));
        return Number.isFinite(stored?.expire) && stored.expire > Date.now() ? bearer(stored.value) : null;
    } catch {
        return null;
    }
}

function endSession(message, focus = true) {
    session = null;
    requests.forEach((controller) => controller.abort());
    requests.clear();
    if (admin) byId('checking-session').hidden = true;
    byId('workspace').hidden = true;
    byId('leave').hidden = true;
    byId('signin-submit').disabled = false;
    signinForm.reset();
    proxyForm.reset();
    proxyView = null;
    byId('proxy-results').hidden = true;
    byId('proxy-results').removeAttribute('aria-busy');
    byId('proxy-results').inert = false;
    byId('proxy-table').replaceChildren();
    status('proxy-status', '');
    if (admin) {
        clearSummary();
        clearRank();
        byId('host-trend').removeAttribute('aria-busy');
        byId('host-rank').removeAttribute('aria-busy');
        byId('host-machine').replaceChildren();
        status('host-status', '');
        status('rank-status', '');
    }
    signin.hidden = false;
    status('signin-status', message);
    if (focus) byId('signin-email').focus();
}

function authorizedToken() {
    if (session?.source === 'panel' && panelToken() !== session.token) {
        endSession('面板会话已变化或过期，请重新登录。');
    }
    return session?.token;
}

function queryError(error, statusId) {
    if (error.status === 401 || error.status === 403) {
        endSession(admin ? '管理员会话无效或权限已变更，请重新登录。' : '会话无效，请重新登录。');
    } else {
        const text = error.status === 422 ? '查询条件无效，请调整后重试。'
            : error.status === 429 ? '请求过于频繁，请稍后重试。'
                : '未能获取数据，请稍后重试。';
        status(statusId, text, true);
    }
}

async function adminMachines(token, signal) {
    const machines = await api(`${apiBase}/machines`, { token, signal });
    if (!Array.isArray(machines)) throw new ApiError(0);
    return machines;
}

function startSession(token, source, machines = []) {
    session = { token, source };
    if (admin) byId('checking-session').hidden = true;
    signin.hidden = true;
    byId('workspace').hidden = false;
    byId('leave').hidden = false;
    if (admin) {
        setupMachines(machines);
        updateHost();
    }
    loadProxy(readFilters());
}

signinForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const controller = begin('login');
    const submit = byId('signin-submit');
    const passwordField = byId('signin-password');
    const body = { email: byId('signin-email').value.trim(), password: passwordField.value };
    passwordField.value = '';
    submit.disabled = true;
    status('signin-status', '正在验证…');
    let checkingAdmin = false;
    try {
        const data = await api('/api/v1/passport/auth/login', { body, signal: controller.signal });
        const token = bearer(data?.auth_data);
        if (!token) throw new ApiError(0);
        checkingAdmin = admin;
        const machines = admin ? await adminMachines(token, controller.signal) : [];
        if (!current('login', controller)) return;
        signinForm.reset();
        status('signin-status', '');
        startSession(token, 'login', machines);
        if (session) byId(admin ? 'host-title' : 'proxy-title').focus();
    } catch (error) {
        if (!current('login', controller)) return;
        const text = error.status === 429 ? '尝试次数过多，请稍后再试。'
            : checkingAdmin && (error.status === 401 || error.status === 403) ? '此账号没有管理员权限。'
                : !checkingAdmin && [400, 401, 403, 422].includes(error.status) ? '登录失败，请检查邮箱和密码。'
                    : '未能完成登录，请稍后重试。';
        status('signin-status', text, true);
        passwordField.focus();
    } finally {
        if (current('login', controller)) {
            submit.disabled = false;
            requests.delete('login');
        }
    }
});

byId('leave').addEventListener('click', () => endSession('已退出本页。'));
window.addEventListener('storage', (event) => {
    if ((event.key === panelSessionKey || event.key === null) && session?.source === 'panel') authorizedToken();
});
// 从浏览器历史恢复时，不恢复页面独立登录的凭证或旧查询结果。
window.addEventListener('pagehide', (event) => {
    if (event.persisted && (session?.source === 'login' || requests.has('login'))) {
        endSession('请重新登录后查询。', false);
    }
});
window.addEventListener('pageshow', (event) => {
    if (event.persisted && session?.source === 'panel') authorizedToken();
});

function asInteger(value) {
    if (typeof value === 'bigint' || Number.isSafeInteger(value)) return BigInt(value);
    return typeof value === 'string' && /^-?\d+$/.test(value) ? BigInt(value) : null;
}

function formatBytes(amount) {
    if (amount === null) return '缺测';
    const negative = amount < 0n;
    const magnitude = negative ? -amount : amount;
    let divisor = 1n;
    let slot = 0;
    while (slot < units.length - 1 && magnitude >= divisor * 1024n) {
        divisor *= 1024n;
        slot++;
    }
    if (slot === 0) return `${integers.format(amount)} B`;
    let hundredths = (magnitude * 100n + divisor / 2n) / divisor;
    if (hundredths >= 102400n && slot < units.length - 1) {
        divisor *= 1024n;
        slot++;
        hundredths = (magnitude * 100n + divisor / 2n) / divisor;
    }
    const fraction = (hundredths % 100n).toString().padStart(2, '0').replace(/0+$/, '');
    return `${negative ? '−' : ''}${integers.format(hundredths / 100n)}${fraction ? `.${fraction}` : ''} ${units[slot]}`;
}

function byteCell(value, className = '') {
    const amount = asInteger(value);
    const cell = node('td', formatBytes(amount), `metric ${className}`);
    if (amount !== null) cell.title = `${integers.format(amount)} B`;
    else cell.classList.add('muted');
    return cell;
}

function integerCell(value) {
    const amount = asInteger(value);
    return node('td', amount === null ? '缺测' : integers.format(amount), 'metric');
}

function table(id, caption, columns, rows) {
    const header = node('thead');
    const labels = node('tr');
    columns.forEach(([title, className]) => {
        const cell = node('th', title, className);
        cell.scope = 'col';
        labels.append(cell);
    });
    header.append(labels);
    const body = node('tbody');
    body.append(...rows);
    byId(id).replaceChildren(node('caption', caption), header, body);
}

function dayTime(value) {
    return /^\d{4}-\d{2}-\d{2}$/.test(value ?? '') ? Date.parse(`${value}T00:00:00Z`) : NaN;
}

function dayString(time) {
    return new Date(time).toISOString().slice(0, 10);
}

function readFilters() {
    const params = { group_by: proxyForm.elements.group_by.value };
    for (const key of ['from', 'to', 'node_id', ...(admin ? ['user_id'] : [])]) {
        const value = proxyForm.elements[key].value;
        if (value) params[key] = value;
    }
    return params;
}

function shiftProxy(filters, page) {
    if (!proxyView || byId('proxy-results').getAttribute('aria-busy') === 'true') return;
    loadProxy(filters, page, true);
}

function drill(key, value, filters) {
    const narrowed = { ...filters };
    if (key === 'day') {
        narrowed.from = value;
        narrowed.to = dayString(dayTime(value) + dayMs);
        narrowed.group_by = 'user,node';
    } else {
        narrowed[`${key}_id`] = value;
        narrowed.group_by = key === 'node' ? 'day,user' : 'day,node';
    }
    for (const field of ['from', 'to', 'group_by', 'node_id', 'user_id']) {
        proxyForm.elements[field].value = narrowed[field] ?? '';
    }
    shiftProxy(narrowed, 1);
}

function proxyCell(key, row, filters) {
    const value = String(key === 'day' ? row.day ?? '' : row[`${key}_id`] ?? '');
    const canDrill = admin && (key === 'day' ? Number.isFinite(dayTime(value)) : /^[1-9]\d*$/.test(value));
    const name = key === 'node' && typeof row.node_name === 'string' ? row.node_name.trim() : '';
    const label = name || (value ? key === 'day' ? value : `#${value}` : '未知');
    const cell = node('td', '', key === 'day' ? 'cell-date' : 'cell-label');
    const title = node(canDrill ? 'button' : 'span', label, canDrill ? 'cell-link' : '');
    if (canDrill) {
        title.type = 'button';
        title.setAttribute('aria-label', `查看${{ day: '日期', user: '用户', node: '节点' }[key]} ${label}${name ? ` #${value}` : ''} 的明细`);
        title.addEventListener('click', () => drill(key, value, filters));
    }
    cell.append(title);
    if (name && value) cell.append(node('small', `#${value}`, 'cell-note'));
    return cell;
}

async function loadProxy(filters, page = 1, focus = false) {
    const token = authorizedToken();
    if (!token) return;
    const controller = begin('proxy');
    const result = byId('proxy-results');
    result.setAttribute('aria-busy', 'true');
    result.inert = true;
    status('proxy-status', '正在查询代理用量…');
    if (focus) byId('proxy-status').focus();
    try {
        const path = admin ? `${apiBase}/proxy` : apiBase;
        const data = await api(path, { token, signal: controller.signal, params: { ...filters, page, limit: 50 } });
        if (!current('proxy', controller)) return;
        if (!Array.isArray(data?.rows)) throw new ApiError(0);
        const effective = { ...filters };
        for (const key of ['from', 'to']) {
            if (Number.isFinite(dayTime(data[key]))) effective[key] = data[key];
        }
        proxyView = { filters: effective, page: Number(data.page) || page };
        const enabled = data.enabled !== false;
        const rows = enabled ? data.rows : [];
        if (enabled) {
            const labels = { day: '日期', user: '用户 ID', node: '节点' };
            const groups = filters.group_by.split(',').filter(Boolean);
            const applied = [`${effective.from ?? '—'} 至 ${effective.to ?? '—'}（不含结束日）`, `面板时区：${data.timezone || '未提供'}`];
            if ((data.requested_from && data.requested_from !== data.from) || (data.requested_to && data.requested_to !== data.to)) {
                applied.push('已按可查询范围截断');
            }
            if (effective.node_id) applied.push(`节点 #${effective.node_id}`);
            if (effective.user_id) applied.push(`用户 #${effective.user_id}`);
            byId('proxy-meta').textContent = applied.join(' · ');
            if (rows.length) {
                table('proxy-table', '代理用量明细', [
                    ...(groups.length ? groups.map((key) => [labels[key]]) : [['范围']]),
                    ['倍率上传', 'metric rated'], ['倍率下载', 'metric rated'],
                    ['原始上传', 'metric raw raw-start'], ['原始下载', 'metric raw'],
                ], rows.map((row) => {
                    const tr = node('tr');
                    tr.append(...(groups.length ? groups.map((key) => proxyCell(key, row, effective)) : [node('td', '合计')]),
                        byteCell(row.rated_u, 'rated'), byteCell(row.rated_d, 'rated'),
                        byteCell(row.raw_u, 'raw raw-start'), byteCell(row.raw_d, 'raw'));
                    return tr;
                }));
            }
        }
        result.hidden = !enabled;
        byId('proxy-scroll').hidden = !rows.length;
        byId('proxy-pages').hidden = !enabled || (proxyView.page === 1 && !data.has_more);
        byId('page-number').textContent = `第 ${proxyView.page} 页`;
        byId('page-prev').disabled = proxyView.page <= 1;
        byId('page-next').disabled = !data.has_more || proxyView.page >= 100;
        if (!enabled) status('proxy-status', '代理用量明细未启用。');
        else if (!rows.length) status('proxy-status', '所选区间没有用量记录。');
        else if (proxyView.page >= 100) status('proxy-status', '已达分页上限。可缩小查询范围继续查找。');
        else status('proxy-status', `第 ${proxyView.page} 页 · ${rows.length} 条记录`);
    } catch (error) {
        if (!current('proxy', controller)) return;
        proxyView = null;
        result.hidden = true;
        queryError(error, 'proxy-status');
    } finally {
        if (current('proxy', controller)) {
            result.removeAttribute('aria-busy');
            result.inert = false;
            requests.delete('proxy');
        }
    }
}

proxyForm.addEventListener('submit', (event) => {
    event.preventDefault();
    const filters = readFilters();
    const dates = [filters.from, filters.to].filter(Boolean).map(dayTime);
    if (dates.some((value) => !Number.isFinite(value))) {
        status('proxy-status', '请输入有效的日期。', true);
        return;
    }
    if (dates.length === 2 && (dates[1] <= dates[0] || dates[1] - dates[0] > dayMs * 90)) {
        status('proxy-status', '结束日期须晚于开始日期，且区间最多为 90 天。', true);
        return;
    }
    loadProxy(filters);
});

byId('page-prev').addEventListener('click', () => shiftProxy(proxyView?.filters, proxyView?.page - 1));
byId('page-next').addEventListener('click', () => shiftProxy(proxyView?.filters, proxyView?.page + 1));

function normalizedZone(timezone) {
    try {
        return new Intl.DateTimeFormat('zh-CN', { timeZone: timezone || 'UTC' }).resolvedOptions().timeZone;
    } catch {
        return 'UTC';
    }
}

function timeFormatter(timeZone, granularity = 'hour') {
    return new Intl.DateTimeFormat('zh-CN', {
        timeZone, year: 'numeric', month: '2-digit', day: '2-digit',
        ...(granularity === 'day' ? {} : { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }),
    });
}

function interval(from, to, timeZone) {
    const formatter = timeFormatter(timeZone);
    const boundary = (value) => {
        if (value === null || value === undefined) return '—';
        const string = String(value);
        const time = /^\d+$/.test(string) ? Number(value) * 1000
            : /T.*(?:Z|[+-]\d{2}:\d{2})$/.test(string) ? Date.parse(string) : NaN;
        return Number.isFinite(time) && Math.abs(time) <= 8.64e15 ? formatter.format(time) : string;
    };
    return `${boundary(from)} 至 ${boundary(to)} · ${timeZone}`;
}

function setupMachines(machines) {
    const select = byId('host-machine');
    const options = machines.flatMap((machine) => {
        if (!['number', 'string'].includes(typeof machine?.id)) return [];
        const id = String(machine.id);
        if (!id || ['.', '..'].includes(id)) return [];
        const name = typeof machine.name === 'string' ? machine.name.trim() : '';
        const option = node('option', name ? `#${id} · ${name}` : `#${id}`);
        option.value = id;
        return [option];
    });
    select.replaceChildren(...options);
    select.disabled = !options.length;
    byId('host-window').disabled = !options.length;
    byId('host-refresh').disabled = !options.length;
}

function machineScope() {
    const id = byId('host-machine').value;
    if (!id) return null;
    return {
        path: `${apiBase}/machines/${encodeURIComponent(id)}`,
        window: byId('host-window').value,
    };
}

function clearSummary() {
    removeTrend?.();
    removeTrend = null;
    byId('host-trend').hidden = true;
    byId('trend').replaceChildren();
    byId('trend-table').replaceChildren();
}

function clearRank() {
    rankingRange = null;
    byId('host-rank').hidden = true;
    byId('rank-results').hidden = true;
    byId('rank-table').replaceChildren();
}

function coverageText(covered, hours) {
    const value = asInteger(covered);
    const total = asInteger(hours);
    if (value === null) return '缺测';
    return total === null ? `${value} 小时` : `${value}/${total} 小时`;
}

function displaySummary(data) {
    const granularity = data.granularity === 'day' ? 'day' : 'hour';
    hostTimezone = normalizedZone(data.timezone);
    const formatAt = timeFormatter(hostTimezone, granularity);
    const series = data.series.flatMap((row) => {
        const at = Number(row.at);
        return row.at != null && Number.isFinite(at) && Math.abs(at) <= 8.64e12 ? [{ ...row, at }] : [];
    }).sort((a, b) => a.at - b.at);
    const points = series.map((row) => {
        const rx = asInteger(row.rx_bytes);
        const tx = asInteger(row.tx_bytes);
        return {
            at: row.at,
            values: [rx === null || tx === null ? null : rx + tx, asInteger(row.proxy_raw_bytes), asInteger(row.proxy_rated_bytes)],
            hostCoverage: coverageText(row.covered_hours, row.hours),
            proxyCoverage: coverageText(row.proxy_covered_hours, row.hours),
        };
    });
    const hasBytes = points.some((point) => point.values.some((value) => value !== null));
    clearSummary();
    byId('host-trend').hidden = false;
    byId('summary-meta').textContent = `${interval(data.from, data.to, hostTimezone)} · ${granularity === 'day' ? '按日' : '按小时'}`;
    byId('trend').hidden = !series.length;
    byId('trend-detail').hidden = !series.length;
    if (hasBytes) {
        removeTrend = mountTrend(byId('trend'), points, { granularity, timezone: hostTimezone, formatAt, formatBytes });
    } else if (series.length) {
        byId('trend').append(node('p', '所选时段没有可绘制的字节观测。', 'note'));
    }
    if (series.length) {
        table('trend-table', '每个时间桶的观测值，缺测不计为零', [
            ['区间起点'], ['网卡 RX', 'metric'], ['网卡 TX', 'metric'],
            ['已核验代理 · 原始', 'metric'], ['已核验代理 · 倍率', 'metric'],
            ['配置归属代理 · 原始', 'metric'], ['配置归属代理 · 倍率', 'metric'], ['观察差', 'metric'],
            ['网卡覆盖', 'metric'], ['已核验代理覆盖', 'metric'], ['入向 TCP SYN（不带 ACK）', 'metric'], ['入向 TCP RST', 'metric'],
        ], series.map((row, index) => {
            const tr = node('tr');
            tr.append(node('td', formatAt.format(row.at * 1000), 'cell-date'), byteCell(row.rx_bytes), byteCell(row.tx_bytes),
                byteCell(row.proxy_raw_bytes), byteCell(row.proxy_rated_bytes),
                byteCell(row.proxy_configured_raw_bytes), byteCell(row.proxy_configured_rated_bytes), byteCell(row.difference_bytes),
                node('td', points[index].hostCoverage, 'metric'), node('td', points[index].proxyCoverage, 'metric'),
                integerCell(row.syn_packets), integerCell(row.rst_packets));
            return tr;
        }));
    }
    displayRankingRange();
    status('host-status', series.length ? '' : '所选时段没有趋势数据。');
}

async function loadSummary(scope) {
    const token = authorizedToken();
    if (!token) return;
    const controller = begin('summary');
    const section = byId('host-trend');
    section.setAttribute('aria-busy', 'true');
    status('host-status', '正在读取所选宿主机的趋势…');
    try {
        const data = await api(`${scope.path}/summary`, { token, signal: controller.signal, params: { window: scope.window } });
        if (!current('summary', controller)) return;
        if (!Array.isArray(data?.series)) throw new ApiError(0);
        displaySummary(data);
    } catch (error) {
        if (!current('summary', controller)) return;
        clearSummary();
        queryError(error, 'host-status');
    } finally {
        if (current('summary', controller)) {
            section.removeAttribute('aria-busy');
            requests.delete('summary');
        }
    }
}

function displayRankingRange() {
    if (!rankingRange) return;
    const { from, to, approximate } = rankingRange;
    byId('rank-meta').textContent = `${interval(from, to, hostTimezone)}${approximate ? ' · 近似排行' : ''}`;
}

async function loadRank(scope) {
    const token = authorizedToken();
    if (!token) return;
    const controller = begin('rank');
    const section = byId('host-rank');
    const results = byId('rank-results');
    const dimension = byId('rank-dimension').value;
    section.hidden = false;
    section.setAttribute('aria-busy', 'true');
    status('rank-status', '正在读取排行…');
    try {
        const data = await api(`${scope.path}/rankings`, { token, signal: controller.signal, params: { window: scope.window, dimension } });
        if (!current('rank', controller)) return;
        if (!Array.isArray(data?.rows)) throw new ApiError(0);
        rankingRange = data;
        displayRankingRange();
        results.hidden = false;
        byId('rank-scroll').hidden = !data.rows.length;
        if (data.rows.length) {
            const label = { unit: '服务单元', port: '端口', peer: '对端' }[dimension];
            table('rank-table', `${label}流量按接收和发送的总量排名`, [['名次', 'metric'], [label], ['接收 RX', 'metric'], ['发送 TX', 'metric']],
                data.rows.map((row, index) => {
                    const tr = node('tr');
                    tr.append(node('td', String(index + 1), 'metric'), node('td', row.label ?? '未知', 'cell-label'),
                        byteCell(row.rx_bytes), byteCell(row.tx_bytes));
                    return tr;
                }));
        }
        status('rank-status', data.rows.length ? '' : '所选时段和维度没有排行数据。');
    } catch (error) {
        if (!current('rank', controller)) return;
        results.hidden = true;
        queryError(error, 'rank-status');
    } finally {
        if (current('rank', controller)) {
            section.removeAttribute('aria-busy');
            requests.delete('rank');
        }
    }
}

function updateHost() {
    const scope = machineScope();
    if (!scope) {
        status('host-status', '没有已配置的宿主机。下方代理账本仍可查询。');
        return;
    }
    loadSummary(scope);
    loadRank(scope);
}

if (admin) {
    byId('host-machine').addEventListener('change', updateHost);
    byId('host-window').addEventListener('change', updateHost);
    byId('host-refresh').addEventListener('click', updateHost);
    byId('rank-dimension').addEventListener('change', () => {
        const scope = machineScope();
        if (scope) loadRank(scope);
    });
}

async function restoreSession() {
    const token = panelToken();
    if (!token) {
        endSession('', false);
        return;
    }
    if (!admin) {
        startSession(token, 'panel');
        return;
    }

    const controller = begin('panel');
    byId('checking-session').hidden = false;
    try {
        // 仅读取后台 Bearer 不足以证明权限，先通过现有 admin 路由校验。
        const machines = await adminMachines(token, controller.signal);
        if (!current('panel', controller)) return;
        if (panelToken() !== token) {
            endSession('后台会话已变化或过期，请重新登录。', false);
            return;
        }
        startSession(token, 'panel', machines);
    } catch (error) {
        if (!current('panel', controller)) return;
        const message = [401, 403].includes(error.status)
            ? '后台会话无效或没有管理员权限，请重新登录。'
            : '暂时无法验证后台会话，请重试或手动登录。';
        endSession(message, false);
    } finally {
        if (current('panel', controller)) requests.delete('panel');
    }
}

restoreSession();
