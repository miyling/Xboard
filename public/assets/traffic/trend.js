const tracks = [
    { key: 'series-host', label: '网卡（RX + TX）', short: '网卡总量' },
    { key: 'series-raw', label: '已核验代理 · 原始', short: '已核验原始' },
    { key: 'series-rated', label: '已核验代理 · 倍率', short: '已核验倍率' },
];
const svgNamespace = 'http://www.w3.org/2000/svg';

function svg(tag, attributes, label) {
    const element = document.createElementNS(svgNamespace, tag);
    for (const [key, value] of Object.entries(attributes)) element.setAttribute(key, value);
    if (label) element.textContent = label;
    return element;
}

function line(x1, y1, x2, y2, className) {
    return svg('line', { x1, y1, x2, y2, class: className });
}

function circle(x, y, track) {
    return svg('circle', { cx: x, cy: y, r: 4, class: `trend-point ${track.key}` });
}

function keyFor(track) {
    const key = svg('svg', { width: 20, height: 8, 'aria-hidden': 'true' });
    key.append(line(1, 4, 19, 4, `trend-mark ${track.key}`));
    return key;
}

function html(tag, className, text = '') {
    const element = document.createElement(tag);
    element.className = className;
    element.textContent = text;
    return element;
}

export function mountTrend(root, points, { granularity, timezone, formatAt, formatBytes }) {
    const legend = html('ul', 'trend-legend');
    for (const track of tracks) {
        const item = html('li', '');
        item.append(keyFor(track), track.label);
        legend.append(item);
    }
    const instruction = html('p', 'note', '悬停或轻点查看观测值；键盘聚焦后可用方向键切换时间。');
    instruction.id = 'trend-instruction';
    const plot = html('div', 'trend-plot');
    plot.tabIndex = 0;
    plot.setAttribute('role', 'slider');
    plot.setAttribute('aria-label', '流量趋势时间点');
    plot.setAttribute('aria-describedby', instruction.id);
    plot.setAttribute('aria-valuemin', '1');
    plot.setAttribute('aria-valuemax', String(points.length));
    const readout = html('div', 'trend-readout');
    readout.hidden = true;
    const readoutTime = html('time', '');
    readout.append(readoutTime);
    const readoutValues = tracks.map((track) => {
        const row = html('div', 'readout-series');
        const value = html('strong', '');
        row.append(keyFor(track), track.label, value);
        readout.append(row);
        return value;
    });
    const readoutCoverage = html('p', 'readout-coverage');
    readout.append(readoutCoverage);
    plot.append(readout);
    root.append(legend, plot, instruction);

    const daily = granularity === 'day';
    // Calendar days in the panel's timezone are not always 24 hours.
    const gap = daily ? 90_000 : 3600;
    const first = points[0].at;
    const last = points[points.length - 1].at;
    const dateTick = new Intl.DateTimeFormat('zh-CN', { timeZone: timezone, month: '2-digit', day: '2-digit' });
    const hourTick = new Intl.DateTimeFormat('zh-CN', { timeZone: timezone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
    let step = 1n;
    for (const point of points) {
        for (const value of point.values) {
            if (value !== null) while (step * 4n < value) step *= 2n;
        }
    }

    let selected = points.length - 1;
    let visible = false;
    let graph;
    let cursor;
    let geometry;

    function displaySelection() {
        const point = points[selected];
        const when = formatAt.format(point.at * 1000);
        const values = point.values.map(formatBytes);
        const coverage = `网卡覆盖 ${point.hostCoverage} · 已核验代理 ${point.proxyCoverage}`;
        plot.setAttribute('aria-valuenow', String(selected + 1));
        plot.setAttribute('aria-valuetext', `${when}，${tracks.map((track, index) => `${track.short} ${values[index]}`).join('，')}；${coverage}`);
        readout.hidden = !visible;
        if (!geometry) return;
        cursor.replaceChildren();
        if (!visible) return;
        const { x, y, top, bottom, width } = geometry;
        const position = x(point.at);
        cursor.append(line(position, top, position, bottom, 'trend-guide'));
        tracks.forEach((track, index) => {
            const value = point.values[index];
            if (value !== null) cursor.append(circle(position, y(value), track));
        });
        readoutTime.dateTime = new Date(point.at * 1000).toISOString();
        readoutTime.textContent = when;
        readoutValues.forEach((element, index) => { element.textContent = values[index]; });
        readoutCoverage.textContent = coverage;
        const offset = position + readout.offsetWidth + 12 <= width ? position + 12 : position - readout.offsetWidth - 12;
        readout.style.left = `${Math.max(0, offset)}px`;
    }

    function render() {
        const width = plot.clientWidth;
        if (!width || width === geometry?.width) return;
        const height = 236;
        const left = 66;
        const right = Math.max(left + 1, width - 73);
        const top = 14;
        const bottom = 191;
        const x = (at) => last === first ? (left + right) / 2 : left + (right - left) * (at - first) / (last - first);
        const y = (bytes) => bottom - (bottom - top) * Number(bytes) / Number(step * 4n);
        geometry = { width, left, right, top, bottom, x, y };
        graph?.remove();
        graph = svg('svg', { width, height, viewBox: `0 0 ${width} ${height}`, 'aria-hidden': 'true' });
        plot.prepend(graph);
        for (let index = 0; index <= 4; index++) {
            const tick = step * BigInt(index);
            const lineY = y(tick);
            graph.append(line(left, lineY, right, lineY, 'trend-gridline'));
            graph.append(svg('text', { x: left - 7, y: lineY + 4, class: 'trend-axis-label', 'text-anchor': 'end' }, formatBytes(tick)));
        }
        const tickCount = first === last ? 1 : width < 385 ? 3 : width < 660 ? 4 : 5;
        for (let index = 0; index < tickCount; index++) {
            const pointIndex = tickCount === 1 ? 0 : Math.round((points.length - 1) * index / (tickCount - 1));
            if (index > 0 && pointIndex === Math.round((points.length - 1) * (index - 1) / (tickCount - 1))) continue;
            const { at } = points[pointIndex];
            const label = (position, value) => svg('text', { x: x(at), y: position, class: 'trend-axis-label', 'text-anchor': 'middle' }, value);
            graph.append(label(bottom + 16, dateTick.format(at * 1000)));
            if (!daily) graph.append(label(bottom + 31, hourTick.format(at * 1000)));
        }

        const ends = [];
        tracks.forEach((track, index) => {
            const paths = [];
            let segment = [];
            let previous;
            let endpoint;
            function flush() {
                if (segment.length === 1) graph.append(circle(...segment[0], track));
                if (segment.length > 1) paths.push(segment.map(([px, py], offset) => `${offset ? 'L' : 'M'}${px.toFixed(2)} ${py.toFixed(2)}`).join(' '));
                segment = [];
            }
            for (const point of points) {
                const value = point.values[index];
                if (value === null || point.at - previous > gap) flush();
                if (value !== null) {
                    endpoint = [x(point.at), y(value)];
                    segment.push(endpoint);
                    previous = point.at;
                }
            }
            flush();
            if (paths.length) graph.append(svg('path', { d: paths.join(' '), class: `trend-mark ${track.key}` }));
            if (endpoint) ends.push({ track, x: endpoint[0], y: endpoint[1] });
        });
        // Use leaders in the margin for coincident endpoints; no data line crosses a gap.
        ends.sort((a, b) => a.y - b.y);
        for (let index = 0; index < ends.length; index++) {
            const end = ends[index];
            end.labelY = Math.max(end.y, (ends[index - 1]?.labelY ?? top - 17) + 17);
        }
        for (let index = ends.length - 1; index >= 0; index--) {
            const end = ends[index];
            end.labelY = Math.min(end.labelY, (ends[index + 1]?.labelY ?? bottom + 17) - 17);
            const labelX = Math.min(right + 10, end.x + 14);
            graph.append(line(end.x, end.y, labelX - 3, end.labelY, 'trend-leader'), circle(end.x, end.y, end.track));
            graph.append(svg('text', { x: labelX, y: end.labelY + 4, class: 'trend-end-label' }, end.track.short));
        }
        cursor = svg('g', {});
        graph.append(cursor);
        displaySelection();
    }

    function select(index) {
        if (visible && index === selected) return;
        selected = index;
        visible = true;
        displaySelection();
    }

    function dismiss() {
        visible = false;
        displaySelection();
    }

    function pointAt(event) {
        if (!geometry || event.target.closest('.trend-readout')) return;
        const { left, right } = geometry;
        const position = event.clientX - plot.getBoundingClientRect().left;
        const at = first + (last - first) * (position - left) / (right - left);
        let nearest = 0;
        for (let index = 1; index < points.length; index++) {
            if (Math.abs(points[index].at - at) < Math.abs(points[nearest].at - at)) nearest = index;
        }
        select(nearest);
    }

    plot.addEventListener('pointermove', pointAt);
    plot.addEventListener('pointerdown', pointAt);
    plot.addEventListener('pointerleave', () => { if (document.activeElement !== plot) dismiss(); });
    plot.addEventListener('focus', () => select(selected));
    plot.addEventListener('blur', dismiss);
    plot.addEventListener('keydown', (event) => {
        let next = selected;
        switch (event.key) {
            case 'ArrowLeft': case 'ArrowDown': next--; break;
            case 'ArrowRight': case 'ArrowUp': next++; break;
            case 'Home': next = 0; break;
            case 'End': next = points.length - 1; break;
            case 'Escape': dismiss(); return;
            default: return;
        }
        event.preventDefault();
        select(Math.min(points.length - 1, Math.max(0, next)));
    });
    render();
    const observer = new ResizeObserver(render);
    observer.observe(plot);
    return () => observer.disconnect();
}
