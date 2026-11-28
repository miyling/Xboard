const root = document.getElementById('root');
const template = document.getElementById('xboard-traffic-audit-menu');

if (root && template instanceof HTMLTemplateElement) {
    const entry = template.content.firstElementChild.cloneNode(true);
    const icon = entry.querySelector('svg');
    const label = entry.querySelector('span');
    let sidebar = null;
    let scheduled = false;

    function menuLabel() {
        let locale;
        try {
            locale = localStorage.getItem('i18nextLng');
        } catch {
            // 隐私模式下仍可使用浏览器语言。
        }
        locale = (locale || navigator.language || 'zh-CN').toLowerCase();
        if (/^zh-(?:tw|hk|mo|hant)/.test(locale)) return '流量監測';
        if (locale.startsWith('zh')) return '流量监测';
        if (locale.startsWith('ru')) return 'Мониторинг трафика';
        return 'Traffic monitoring';
    }

    function render() {
        scheduled = false;
        // 仅在后台已渲染原生侧栏时挂载；兼容层不修改上游构建文件。
        const nav = root.querySelector('aside [data-collapsed] > nav');
        sidebar = nav?.parentElement ?? null;
        if (!nav) return;

        const dashboard = nav.querySelector(':scope > a[href$="#/"]');
        if (dashboard && dashboard.nextElementSibling !== entry) {
            dashboard.after(entry);
        } else if (entry.parentElement !== nav) {
            nav.prepend(entry);
        }

        const collapsed = sidebar.dataset.collapsed === 'true';
        for (const name of ['w-12', 'justify-center', 'rounded-md', 'text-sm']) entry.classList.toggle(name, collapsed);
        for (const name of ['justify-start', 'rounded-none', 'px-6', 'text-xs']) entry.classList.toggle(name, !collapsed);
        icon.classList.toggle('mr-2', !collapsed);
        label.classList.toggle('sr-only', collapsed);

        const text = menuLabel();
        if (label.textContent !== text) label.textContent = text;
        entry.title = collapsed ? text : '';
    }

    new MutationObserver((records) => {
        if (!scheduled && (!entry.isConnected || records.some(({ target }) => sidebar?.contains(target)))) {
            scheduled = true;
            requestAnimationFrame(render);
        }
    }).observe(root, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['data-collapsed'] });
    render();
}
