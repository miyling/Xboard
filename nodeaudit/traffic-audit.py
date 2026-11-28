#!/usr/bin/env python3
"""Sample Linux counters and replay sealed UTC hours to Xboard."""
import argparse
from contextlib import closing, contextmanager
import fcntl
import hashlib
import http.client
import ipaddress
import json
import os
from pathlib import Path
import re
import sqlite3
import ssl
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

HOUR = 3600
KEEP_HOURS = 48
MAX_BODY = 131072
MAX_COUNT = 10**15
MAX_UINT = 2**64 - 1
MAX_SAMPLE_GAP = 90
EDGE_SECONDS = 5
PEER_KEYS_PER_HOUR = 4096
PEER_TTL_SECONDS = 600
PAGE_SIZE = 4096
DB_PAGES = 20 * 1024 * 1024 // PAGE_SIZE
DEFAULT_CONFIG = '/etc/xboard-traffic-audit/config.json'
DEFAULT_STATE = '/var/lib/xboard-traffic-audit'
TABLE = 'xboard_traffic_audit'
MARKER = re.compile(r'xb_audit_([0-9a-f]{16})_[0-9a-f]{32}')
INTERFACE = re.compile(r'[A-Za-z0-9_.:-]{1,15}')
UNIT = re.compile(r'[A-Za-z0-9_.@:\\-]{1,192}\.service')
COMMON_UNITS = (
    'xboard-node.service', 'Xboard-Node.service', 'V2bX.service', 'v2bx.service',
    'XrayR.service', 'xrayr.service', 'sing-box.service', 'xray.service',
)


class AuditError(Exception):
    pass


def log(message):
    print(f'traffic-audit: {message}', file=sys.stderr)


def encode(value):
    return json.dumps(value, separators=(',', ':'), sort_keys=True, ensure_ascii=True).encode('ascii')


def read_limited(path, limit):
    with Path(path).open('rb') as f:
        data = f.read(limit + 1)
    if len(data) > limit:
        raise AuditError(f'{path}: file too large')
    return data


def number(value, lo, hi):
    return type(value) is int and lo <= value <= hi


def load_config(path):
    try:
        values = json.loads(read_limited(path, 65536))
    except (ValueError, RecursionError) as exc:
        raise AuditError('invalid JSON configuration') from exc
    if not isinstance(values, dict) or set(values) - {
        'panel_url', 'interface', 'units', 'discover_units', 'ports', 'top_peers', 'peer_set_size',
    }:
        raise AuditError('configuration must be an object with documented keys')
    interface = values.get('interface')
    if not isinstance(interface, str) or not INTERFACE.fullmatch(interface) or interface in ('.', '..'):
        raise AuditError('interface must name one Linux network interface')
    url = values.get('panel_url')
    try:
        if not isinstance(url, str) or re.search(r'[^\x21-\x7e]|[?#\\]', url):
            raise ValueError
        parsed = urllib.parse.urlsplit(url)
        if (parsed.scheme != 'https' or not parsed.hostname or parsed.username is not None
                or parsed.password is not None or parsed.port == 0):
            raise ValueError
    except ValueError as exc:
        raise AuditError('panel_url must be an HTTPS base URL without credentials, query or fragment') from exc
    units = values.get('units', [])
    if not isinstance(units, list) or len(units) > 64 or any(
        not isinstance(unit, str) or not UNIT.fullmatch(unit) or unit.startswith('-') for unit in units
    ):
        raise AuditError('units must contain up to 64 explicit systemd .service names')
    discover_units = values.get('discover_units', True)
    if type(discover_units) is not bool:
        raise AuditError('discover_units must be a boolean')
    ports = values.get('ports', [])
    if not isinstance(ports, list) or len(ports) > 128 or any(
        not isinstance(port, dict) or set(port) != {'protocol', 'port'}
        or port['protocol'] not in ('tcp', 'udp') or not number(port['port'], 1, 65535)
        for port in ports
    ):
        raise AuditError('ports must contain up to 128 {"protocol":"tcp"|"udp","port":1..65535} entries')
    top = values.get('top_peers', 20)
    size = values.get('peer_set_size', 512)
    if not number(top, 0, 50) or not number(size, 1, 1024):
        raise AuditError('top_peers must be 0..50 and peer_set_size must be 1..1024')
    return {
        'interface': interface, 'endpoint': url.rstrip('/') + '/api/v2/traffic-audit/ingest',
        'units': sorted(set(units)), 'discover_units': discover_units,
        'ports': sorted({(p['protocol'], p['port']) for p in ports}),
        'top_peers': top, 'peer_set_size': size,
    }


def read_token(path, systemd_credential=False):
    with Path(path).open('rb') as f:
        # systemd 可通过 ACL 授权服务 UID；此时 ACL 掩码会体现在 st_mode 中。
        if not systemd_credential and os.fstat(f.fileno()).st_mode & 0o077:
            raise AuditError('token file must not be accessible to group or other users')
        raw = f.read(1027)
    if len(raw) > 1026 or not (match := re.fullmatch(rb'([A-Za-z0-9._~+/-]+=*)(?:\r?\n)?', raw)):
        raise AuditError('token file must contain only the per-machine bearer token')
    token = match.group(1)
    if len(token) > 1024:
        raise AuditError('token file must contain only the per-machine bearer token')
    return token.decode('ascii')


def run(args, script=None):
    try:
        return subprocess.run(args, input=script, stdin=subprocess.DEVNULL if script is None else None,
                              capture_output=True, text=True, errors='replace', timeout=5,
                              env={**os.environ, 'LC_ALL': 'C'})
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise AuditError(f'{args[0]} unavailable or timed out') from exc


def checked(result, description):
    if result.returncode:
        details = (result.stderr.strip().splitlines() or ['no detail'])[0][:240]
        raise AuditError(f'{description}: {details}')
    return result.stdout


def boot_id():
    return Path('/proc/sys/kernel/random/boot_id').read_text(encoding='ascii').strip()


def read_interface(interface):
    root = Path('/sys/class/net') / interface

    def identity():
        return [int((root / 'ifindex').read_text(encoding='ascii')), root.stat().st_ino]

    before = identity()
    counts = [int((root / 'statistics' / name).read_text(encoding='ascii'))
              for name in ('rx_bytes', 'tx_bytes')]
    if before != identity() or not all(number(n, 0, MAX_UINT) for n in counts):
        raise AuditError('network interface changed while reading counters')
    return [before, counts]


def systemd_units(config):
    explicit = set(config['units'])
    requested = explicit | (set(COMMON_UNITS) if config['discover_units'] else set())
    if not requested:
        return {}, set()
    result = run(['systemctl', '--system', 'show', '--all', '--no-pager',
                  '--property=Id,Names,LoadState,ActiveState,InvocationID,IPAccounting,IPIngressBytes,IPEgressBytes',
                  '--', *sorted(requested)])
    loaded, matched = {}, set()
    for block in result.stdout.split('\n\n'):
        fields = dict(line.split('=', 1) for line in block.splitlines() if '=' in line)
        unit = fields.get('Id', '')
        names = requested & ({unit} | set(fields.get('Names', '').split()))
        if fields.get('LoadState') == 'loaded' and names and UNIT.fullmatch(unit) and not unit.startswith('-'):
            loaded[unit] = fields
            matched.update(names)
    if result.returncode and not loaded and 'LoadState=' not in result.stdout:
        checked(result, 'could not read systemd units')
    flags = {'services_partial'} if explicit - matched or not loaded else set()
    # 超出接口允许数量时，优先保留显式配置的服务。
    order = sorted(loaded, key=lambda u: (not (explicit & ({u} | set(loaded[u].get('Names', '').split()))), u))
    if len(order) > 64:
        flags.add('services_truncated')
    return {unit: loaded[unit] for unit in order[:64]}, flags


def read_services(config, flags):
    try:
        loaded, issues = systemd_units(config)
    except AuditError:
        flags.add('services_unavailable')
        return {}
    flags.update(issues)
    services = {}
    for unit, fields in loaded.items():
        identity = fields.get('InvocationID', '')
        try:
            counts = [int(fields[key]) for key in ('IPIngressBytes', 'IPEgressBytes')]
        except (KeyError, ValueError):
            counts = []
        if (fields.get('IPAccounting') == 'yes' and fields.get('ActiveState') in ('active', 'reloading')
                and re.fullmatch(r'[0-9a-f]{32}', identity) and identity != '0' * 32
                and len(counts) == 2 and all(number(n, 0, MAX_UINT - 1) for n in counts)):
            services[unit] = [identity, counts]
        else:
            flags.add('services_partial')
    return services


def nft_json(*args):
    result = run(['nft', '-j', '-a', *args])
    try:
        rows = json.loads(checked(result, 'could not read nftables'))['nftables']
        if not isinstance(rows, list) or any(not isinstance(row, dict) for row in rows):
            raise ValueError
        return rows
    except (ValueError, KeyError, TypeError, RecursionError) as exc:
        raise AuditError('invalid nftables JSON') from exc


def owned_table():
    try:
        rows = nft_json('list', 'table', 'inet', TABLE)
    except AuditError:
        if any(row.get('table', {}).get('name') == TABLE for row in nft_json('list', 'tables', 'inet')):
            raise
        return None, None, []
    handles = [r['table'].get('handle') for r in rows if r.get('table', {}).get('name') == TABLE]
    markers = [r['counter'].get('name', '') for r in rows if 'counter' in r]
    markers = [name for name in markers if MARKER.fullmatch(name)]
    if len(handles) != 1 or not number(handles[0], 1, MAX_UINT) or len(markers) != 1:
        raise AuditError(f'refusing to manage existing unrecognized table inet {TABLE}')
    return handles[0], markers[0], rows


def nft_plan(config):
    scope = f'inet {TABLE}'
    inbound = f'iifname "{config["interface"]}"'
    outbound = f'oifname "{config["interface"]}"'
    counters = {'syn': 'packets', 'rst': 'packets'}
    peers, port_keys = {}, {}
    lines = [f'create table {scope}',
             f'add chain {scope} audit_rx {{ type filter hook input priority -5; policy accept; }}',
             f'add chain {scope} audit_tx {{ type filter hook output priority -5; policy accept; }}']
    rules = [f'audit_rx {inbound} tcp flags & (syn | ack) == syn counter name "syn"',
             f'audit_rx {inbound} tcp flags & rst == rst counter name "rst"']
    for protocol, port in config['ports']:
        key = f'{protocol}_{port}'
        port_keys[f'{protocol}:{port}'] = [key + '_rx', key + '_tx']
        for suffix, iif, field in (('rx', inbound, 'dport'), ('tx', outbound, 'sport')):
            name = key + '_' + suffix
            counters[name] = 'bytes'
            rules.append(f'audit_{suffix} {iif} {protocol} {field} {port} counter name "{name}"')
    if config['top_peers']:
        for family, addr in ((4, 'ip'), (6, 'ip6')):
            for direction, iif, field in (('rx', inbound, 'saddr'), ('tx', outbound, 'daddr')):
                name = f'peer{family}_{direction}'
                peers[name] = (family, direction)
                lines.append(f'add set {scope} {name} {{ type ipv{family}_addr; flags dynamic; '
                             f'timeout {PEER_TTL_SECONDS}s; size {config["peer_set_size"]}; }}')
                rules.append(f'audit_{direction} {iif} update @{name} {{ {addr} {field} counter }}')
    lines.extend(f'add counter {scope} {name}' for name in counters)
    lines.extend(f'add rule {scope} {rule}' for rule in rules)
    return lines, counters, port_keys, peers, len(rules)


def nft_apply(lines, check=False):
    cmd = ['nft', '--check', '--file', '-'] if check else ['nft', '--file', '-']
    checked(run(cmd, script='\n'.join(lines) + '\n'), 'could not check/apply the audit nftables batch')


def prepare_nft(config, check=False):
    lines, counters, ports, peers, n_rules = nft_plan(config)
    digest = hashlib.sha256('\n'.join(lines).encode('ascii')).hexdigest()[:16]
    handle, marker, rows = owned_table()
    names = {row['counter']['name'] for row in rows if 'counter' in row}
    sets = {row[k]['name'] for row in rows for k in ('set', 'meter') if k in row}
    if (not check and marker and MARKER.fullmatch(marker).group(1) == digest and counters.keys() <= names
            and peers.keys() <= sets and sum('rule' in r for r in rows) == n_rules):
        return handle, marker, rows, counters, ports, peers
    new_marker = f'xb_audit_{digest}_{uuid.uuid4().hex}'
    commands = [f'delete table inet handle {handle}'] if handle is not None else []
    commands.extend([*lines, f'add counter inet {TABLE} {new_marker}'])
    nft_apply(commands, check=check)
    if check:
        return None
    handle, marker, rows = owned_table()
    if marker != new_marker:
        raise AuditError('audit nftables table changed during initialization')
    return handle, marker, rows, counters, ports, peers


def read_nft(config, flags):
    try:
        handle, marker, rows, counters, ports, peers = prepare_nft(config)
        values = {c['name']: c[counters[c['name']]] for row in rows if (c := row.get('counter'))
                  and c.get('name') in counters}
        if values.keys() != counters.keys() or not all(number(n, 0, MAX_UINT) for n in values.values()):
            raise AuditError('missing or invalid audit nftables counters')
    except (AuditError, KeyError, TypeError) as exc:
        log(str(exc))
        flags.add('nft_unavailable')
        return None
    peer_values = {}
    for row in rows:
        entry = row.get('set') or row.get('meter') or {}
        name = entry.get('name')
        if name not in peers:
            continue
        family, _ = peers[name]
        elements = entry.get('elem', [])
        try:
            if len(elements) >= config['peer_set_size']:
                flags.add('peers_set_full')
            if len(elements) > config['peer_set_size']:
                raise ValueError
            observed = {}
            for element in elements:
                item = element['elem']
                addr = ipaddress.ip_address(item['val'])
                count = item['counter']['bytes']
                if addr.version != family or not number(count, 0, MAX_UINT):
                    raise ValueError
                observed[str(addr)] = count
            peer_values[name] = observed
        except (ValueError, TypeError, KeyError):
            flags.add('peers_partial')
    if peer_values.keys() != peers.keys():
        flags.add('peers_partial')
    return {
        'generation': [handle, marker], 'signals': [values['syn'], values['rst']],
        'ports': {key: [values[name] for name in names] for key, names in ports.items()},
        'peers': peer_values,
    }


def floor_hour(stamp):
    return int(stamp) // HOUR * HOUR


def wall_time():
    value = time.time()
    if value < 1577836800:
        raise AuditError('UTC clock is not set')
    return value


def observe(config):
    start = wall_time(), time.monotonic()
    flags = set()
    boot = boot_id()
    try:
        network = read_interface(config['interface'])
    except (OSError, ValueError, AuditError):
        network = None
        flags.add('interface_unavailable')
    end = wall_time(), time.monotonic()
    wall, mono = [(a + b) / 2 for a, b in zip(start, end)]
    nft = read_nft(config, flags)
    if nft is not None and time.monotonic() - end[1] > EDGE_SECONDS:
        nft = None
        flags.add('nft_sample_slow')
    services = read_services(config, flags)
    if services and time.monotonic() - end[1] > EDGE_SECONDS:
        services = {}
        flags.add('services_sample_slow')
    at = int(wall)
    # 将紧邻整点的正常采样归到已经过去的 UTC 小时边界。
    if wall - floor_hour(wall) <= EDGE_SECONDS and floor_hour(start[0]) == floor_hour(wall):
        at = floor_hour(wall)
    if end[1] - start[1] > EDGE_SECONDS:
        flags.add('sample_slow')
    if abs((end[0] - start[0]) - (end[1] - start[1])) > EDGE_SECONDS:
        flags.add('clock_step')
    return {'at': at, 'wall': wall, 'mono': mono, 'boot': boot, 'interface': config['interface'],
            'network': network, 'services': services, 'nft': nft, 'flags': sorted(flags)}


def open_db(directory):
    path = Path(directory) / 'buffer.sqlite3'
    if any(path.with_name(path.name + suffix).exists() for suffix in ('-wal', '-shm')):
        raise AuditError('unexpected SQLite WAL files; preserve the state and investigate before continuing')
    db = sqlite3.connect(path, timeout=10, isolation_level='IMMEDIATE')
    try:
        db.execute(f'PRAGMA page_size={PAGE_SIZE}')
        if db.execute('PRAGMA page_size').fetchone()[0] != PAGE_SIZE:
            raise AuditError('unexpected SQLite page size')
        if db.execute('PRAGMA journal_mode=DELETE').fetchone()[0] != 'delete':
            raise AuditError('could not set bounded SQLite rollback journaling')
        if db.execute(f'PRAGMA max_page_count={DB_PAGES}').fetchone()[0] != DB_PAGES:
            raise AuditError('SQLite buffer is larger than its page budget')
        db.execute('PRAGMA synchronous=FULL')
        db.execute('PRAGMA temp_store=MEMORY')
        db.execute('PRAGMA cache_spill=OFF')
        db.execute('PRAGMA secure_delete=ON')
        with db:
            db.execute('CREATE TABLE IF NOT EXISTS meta (name TEXT PRIMARY KEY, data BLOB NOT NULL)')
            db.execute('CREATE TABLE IF NOT EXISTS hours (hour INTEGER PRIMARY KEY, body BLOB NOT NULL, '
                       'acked INTEGER NOT NULL DEFAULT 0, losses INTEGER NOT NULL)')
        return db
    except BaseException:
        db.close()
        raise


def load(db, key, default=None):
    row = db.execute('SELECT data FROM meta WHERE name = ?', (key,)).fetchone()
    return json.loads(row[0]) if row else default


def save(db, key, value):
    db.execute('REPLACE INTO meta VALUES (?, ?)', (key, encode(value)))


@contextmanager
def mode_lock(directory, mode):
    with (Path(directory) / (mode + '.lock')).open('a') as f:
        try:
            fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            yield False
        else:
            yield True


def blank_hour(hour, interface):
    return {'hour': hour, 'last_at': hour, 'interface': interface, 'network': None, 'signals': None,
            'covered': 0, 'services': {}, 'ports': {}, 'peers': {}, 'flags': []}


def add_counts(old, new, total, flags, reset):
    delta = [b - a for a, b in zip(old, new)]
    if any(d < 0 for d in delta):
        flags.add(reset)
        return None
    pair = [a + b for a, b in zip(total or (0, 0), delta)]
    if any(n > MAX_COUNT for n in pair):
        flags.add('counter_overflow')
        return None
    return pair


def accumulate(active, old, new, config, flags):
    a, b = old['network'], new['network']
    if a is not None and b is not None:
        if a[0] != b[0]:
            flags.add('interface_reset')
        elif (net := add_counts(a[1], b[1], active['network'], flags, 'interface_reset')) is not None:
            active['network'] = net
            active['covered'] += new['at'] - old['at']
    if old['services'].keys() != new['services'].keys():
        flags.add('services_partial')
    for key in old['services'].keys() & new['services'].keys():
        a, b = old['services'][key], new['services'][key]
        if a[0] != b[0]:
            flags.add('services_reset')
        elif key in active['services'] or len(active['services']) < 64:
            pair = add_counts(a[1], b[1], active['services'].get(key), flags, 'services_reset')
            if pair is not None:
                active['services'][key] = pair
        else:
            flags.add('services_truncated')
    a, b = old['nft'], new['nft']
    if a is None or b is None:
        return
    if a['generation'] != b['generation']:
        flags.add('nft_reset')
        return
    signals = add_counts(a['signals'], b['signals'], active['signals'], flags, 'nft_reset')
    if signals is not None:
        active['signals'] = signals
    for key in a['ports'].keys() & b['ports'].keys():
        value = add_counts(a['ports'][key], b['ports'][key], active['ports'].get(key), flags, 'nft_reset')
        if value is not None:
            active['ports'][key] = value
    if not config['top_peers']:
        return
    for name in a['peers'].keys() & b['peers'].keys():
        previous, current = a['peers'][name], b['peers'][name]
        if previous.keys() - current.keys():
            flags.add('peers_partial')
        direction = 0 if name.endswith('_rx') else 1
        for ip, count in current.items():
            delta = count - previous.get(ip, 0)
            if delta < 0:
                flags.add('peers_partial')
            elif delta and ip not in active['peers'] and len(active['peers']) >= PEER_KEYS_PER_HOUR:
                flags.add('peers_truncated')
            elif delta:
                total = active['peers'].setdefault(ip, [0, 0])
                if total[direction] + delta <= MAX_COUNT:
                    total[direction] += delta
                else:
                    flags.add('counter_overflow')


def note_loss(db, start, end, count):
    if not count:
        return
    loss = load(db, 'loss', {'count': 0, 'first_hour': start, 'last_hour': end})
    loss['count'] += count
    loss['first_hour'] = min(loss['first_hour'], start)
    loss['last_hour'] = max(loss['last_hour'], end)
    save(db, 'loss', loss)
    log(f'{count} hour(s) left the local buffer without confirmation: UTC epochs {start}..{end}')


def prune(db, cutoff):
    count, start, end = db.execute('SELECT COUNT(*), MIN(hour), MAX(hour) FROM hours '
                                  'WHERE acked=0 AND hour < ?', (cutoff,)).fetchone()
    note_loss(db, start, end, count)
    db.execute('DELETE FROM hours WHERE hour < ?', (cutoff,))


def seal(db, active, config):
    flags = set(active['flags'])
    if active['covered'] != HOUR:
        flags.add('network_incomplete')
    if config['top_peers']:
        flags.add('peers_approximate')
    losses = load(db, 'loss', {}).get('count', 0)
    if losses > load(db, 'reported_losses', 0):
        flags.add('buffer_gap')
    rx, tx = active['network'] or (None, None)
    syn, rst = active['signals'] or (None, None)
    services = [{'unit': unit, 'rx_bytes': pair[0], 'tx_bytes': pair[1]}
                for unit, pair in sorted(active['services'].items())]
    ports = []
    for key, (ingress, egress) in sorted(active['ports'].items())[:128]:
        protocol, port = key.split(':')
        ports.append({'protocol': protocol, 'port': int(port), 'rx_bytes': ingress, 'tx_bytes': egress})
    if len(active['ports']) > 128:
        flags.add('ports_truncated')
    rank = sorted(active['peers'].items(), key=lambda item: (-sum(item[1]), item[0]))
    peers = [{'ip': ip, 'rx_bytes': pair[0], 'tx_bytes': pair[1]} for ip, pair in rank[:config['top_peers']]]
    payload = {'version': 1, 'hour_start': active['hour'], 'interface': active['interface'],
               'rx_bytes': rx, 'tx_bytes': tx, 'syn_packets': syn, 'rst_packets': rst,
               'covered_seconds': active['covered'], 'flags': sorted(flags),
               'services': services, 'ports': ports, 'peers': peers}
    body = encode(payload)
    if len(body) > MAX_BODY:
        raise AuditError('sealed hour exceeds the protocol size limit')
    db.execute('INSERT INTO hours (hour, body, losses) VALUES (?, ?, ?)', (active['hour'], body, losses))


def add_sample(db, current, config):
    with db:
        db.execute('BEGIN IMMEDIATE')
        hour = floor_hour(current['at'])
        cutoff = hour - KEEP_HOURS * HOUR
        active = load(db, 'active') or blank_hour(hour, current['interface'])
        previous = load(db, 'previous')
        returning_from_rewind = previous is None and 'clock_step' in active['flags']
        if current['at'] < active['last_at'] or (returning_from_rewind and current['at'] == active['last_at']):
            # 时钟回拨时不重复计算重叠区间，也不重新打开已封存的小时。
            active['flags'] = sorted(set(active['flags']) | {'clock_step'})
            save(db, 'active', active)
            save(db, 'previous', None)
            return
        issues = set(current['flags'])
        interval_issues = set()
        if previous is None:
            if current['at'] != hour:
                interval_issues.add('sampling_gap')
        else:
            elapsed = current['mono'] - previous['mono']
            wall_elapsed = current['wall'] - previous['wall']
            interval_issues.update(set(previous['flags']) & {'sample_slow', 'clock_step'})
            interval_issues.update(issues & {'sample_slow', 'clock_step'})
            if previous['boot'] != current['boot']:
                interval_issues.add('reboot')
            elif abs(elapsed - wall_elapsed) > EDGE_SECONDS or wall_elapsed < 0:
                interval_issues.add('clock_step')
            if elapsed > MAX_SAMPLE_GAP or elapsed <= 0 or current['at'] <= previous['at']:
                interval_issues.add('sampling_gap')
            if current['interface'] != previous['interface']:
                interval_issues.add('interface_changed')
            if not (active['hour'] <= previous['at'] < active['hour'] + HOUR
                    and current['at'] <= active['hour'] + HOUR):
                interval_issues.add('hour_boundary_gap')
            if not interval_issues:
                flags = set(active['flags']) | set(previous['flags']) | issues
                accumulate(active, previous, current, config, flags)
                active['flags'] = sorted(flags)
        if active['interface'] != current['interface'] and hour == active['hour']:
            active = blank_hour(hour, current['interface'])
            interval_issues.add('interface_changed')
        active['flags'] = sorted(set(active['flags']) | interval_issues)
        prune(db, cutoff)
        if hour > active['hour']:
            if active['hour'] < cutoff:
                note_loss(db, active['hour'], cutoff - HOUR, (cutoff - active['hour']) // HOUR)
            else:
                seal(db, active, config)
            for gap in range(max(active['hour'] + HOUR, cutoff), hour, HOUR):
                missing = blank_hour(gap, current['interface'])
                missing['flags'] = sorted({'sampling_gap'} | interval_issues)
                seal(db, missing, config)
            active = blank_hour(hour, current['interface'])
            if current['at'] != hour:
                issues.update(interval_issues | {'sampling_gap'})
        active['flags'] = sorted(set(active['flags']) | issues)
        active['last_at'] = current['at']
        save(db, 'active', active)
        save(db, 'previous', current)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def send_hour(opener, endpoint, token, hour, body):
    request = urllib.request.Request(endpoint, data=body, method='POST', headers={
        'Authorization': 'Bearer ' + token, 'Content-Type': 'application/json', 'Accept': 'application/json',
        'User-Agent': 'xboard-traffic-audit/1',
    })
    try:
        with opener.open(request, timeout=8) as reply:
            if reply.status != 200:
                raise AuditError(f'HTTP {reply.status}')
            raw = reply.read(16385)
    except urllib.error.HTTPError as exc:
        exc.close()
        raise AuditError(f'HTTP {exc.code}') from exc
    except (OSError, http.client.HTTPException) as exc:
        raise AuditError(f'HTTPS request failed ({type(getattr(exc, "reason", exc)).__name__})') from exc
    try:
        value = json.loads(raw)['data']['hour_start'] if len(raw) <= 16384 else None
        if type(value) is not int or value != hour:
            raise ValueError
    except (ValueError, KeyError, TypeError, RecursionError) as exc:
        raise AuditError('reply did not confirm this hour') from exc


def push(db, config, token):
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect(),
                                        urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    now = floor_hour(wall_time())
    with db:
        db.execute('BEGIN IMMEDIATE')
        prune(db, now - KEEP_HOURS * HOUR)
    for _ in range(12):
        row = db.execute('SELECT hour, body, losses FROM hours WHERE acked=0 ORDER BY hour LIMIT 1').fetchone()
        if row is None or row[0] >= now:
            return
        hour, body, losses = row
        try:
            send_hour(opener, config['endpoint'], token, hour, body)
        except AuditError as exc:
            raise AuditError(f'UTC hour {hour} remains unconfirmed: {exc}') from exc
        with db:
            db.execute('BEGIN IMMEDIATE')
            db.execute('UPDATE hours SET acked=1 WHERE hour=?', (hour,))
            save(db, 'last_acked_hour', max(hour, load(db, 'last_acked_hour', 0)))
            save(db, 'reported_losses', max(losses, load(db, 'reported_losses', 0)))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('mode', choices=('sample', 'push', 'status', 'check-config', 'preflight',
                                         'accounting-units', 'nft-remove'))
    parser.add_argument('--config', default=DEFAULT_CONFIG)
    parser.add_argument('--state-dir', default=DEFAULT_STATE)
    parser.add_argument('--token-file')
    args = parser.parse_args()
    os.umask(0o007)
    try:
        if args.mode == 'nft-remove':
            handle, _, _ = owned_table()
            if handle is not None:
                nft_apply([f'delete table inet handle {handle}'])
            return 0
        if args.mode == 'status':
            path = Path(args.state_dir) / 'buffer.sqlite3'
            if not path.exists():
                raise AuditError('no local buffer yet')
            with closing(sqlite3.connect(path.resolve().as_uri() + '?mode=ro', uri=True, timeout=10)) as db, db:
                db.execute('BEGIN')
                pending, oldest = db.execute('SELECT COUNT(*), MIN(hour) FROM hours WHERE acked=0').fetchone()
                print(json.dumps({'pending_hours': pending, 'oldest_pending_hour': oldest,
                                  'last_acked_hour': load(db, 'last_acked_hour'),
                                  'evicted_without_confirmation': load(db, 'loss')}, indent=2))
            return 0
        config = load_config(args.config)
        if args.mode in ('check-config', 'preflight'):
            if args.token_file:
                read_token(args.token_file)
            if args.mode == 'preflight':
                if sys.platform != 'linux' or os.geteuid() != 0:
                    raise AuditError('preflight needs root on the Linux host')
                boot_id()
                read_interface(config['interface'])
                checked(run(['systemctl', '--system', 'show', '--property=Version']), 'systemd unavailable')
                prepare_nft(config, check=True)
                systemd_units(config)
            print('configuration OK' + ('; Linux counters, systemd and nft check OK' if args.mode == 'preflight' else ''))
            return 0
        if args.mode == 'accounting-units':
            print('\n'.join(sorted(systemd_units(config)[0])))
            return 0
        with mode_lock(args.state_dir, args.mode) as locked:
            if not locked:
                return 0
            if args.mode == 'sample':
                sample = observe(config)
                with closing(open_db(args.state_dir)) as db:
                    add_sample(db, sample, config)
            else:
                path = args.token_file
                if not path and (credentials := os.getenv('CREDENTIALS_DIRECTORY')):
                    path = Path(credentials) / 'panel.token'
                if not path:
                    raise AuditError('use --token-file or run with the systemd panel.token credential')
                token = read_token(path, systemd_credential=args.token_file is None)
                with closing(open_db(args.state_dir)) as db:
                    push(db, config, token)
    except (AuditError, OSError, sqlite3.Error) as exc:
        log(str(exc))
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
