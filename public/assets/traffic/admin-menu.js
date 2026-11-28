const root = document.getElementById('root');
const menuTemplate = document.getElementById('xboard-traffic-audit-menu');
const viewTemplate = document.getElementById('xboard-traffic-audit-content');

if (root && menuTemplate instanceof HTMLTemplateElement && viewTemplate instanceof HTMLTemplateElement) {
    const entry = menuTemplate.content.firstElementChild.cloneNode(true);
    const icon = entry.querySelector('svg');
    const label = entry.querySelector('span');
    const trafficHash = new URL(entry.getAttribute('href'), location.origin).hash;
    let sidebar = null;
    let mounted = null;
    let renderedHash = null;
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

    function applyTheme() {
        if (mounted) mounted.host.dataset.theme = document.documentElement.classList.contains('dark') ? 'dark' : 'light';
    }

    function renderView(outlet) {
        if (mounted && (!outlet || mounted.host.parentElement !== outlet)) {
            mounted.dispose?.();
            mounted.host.remove();
            mounted = null;
        }
        // /server 分组没有索引页。只接管空的内容区，不覆盖现有后台视图。
        if (!outlet || mounted || outlet.firstElementChild) return;

        const host = document.createElement('div');
        host.setAttribute('data-traffic-audit-view', '');
        const shadow = host.attachShadow({ mode: 'open' });
        shadow.append(viewTemplate.content.cloneNode(true));
        outlet.append(host);
        const view = mounted = { host };
        applyTheme();

        import('./traffic.js').then(({ mountTrafficPage }) => {
            if (mounted !== view || !host.isConnected || location.hash !== trafficHash) return;
            view.dispose = mountTrafficPage(shadow);
            shadow.getElementById('traffic-heading').focus({ preventScroll: true });
        }).catch(() => {
            if (mounted !== view || !host.isConnected) return;
            const message = document.createElement('p');
            message.setAttribute('role', 'alert');
            message.textContent = '未能加载流量监测，请刷新后重试。';
            shadow.replaceChildren(message);
        });
    }

    function render() {
        scheduled = false;
        renderedHash = location.hash;
        const active = renderedHash === trafficHash;
        const nav = root.querySelector('aside [data-collapsed] > nav');
        sidebar = nav?.parentElement ?? null;
        renderView(active && nav ? root.querySelector('main#content') : null);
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
        entry.classList.toggle('bg-secondary', active);
        entry.classList.toggle('text-secondary-foreground', active);
        if (active) entry.setAttribute('aria-current', 'page');
        else entry.removeAttribute('aria-current');

        const text = menuLabel();
        if (label.textContent !== text) label.textContent = text;
        entry.title = collapsed ? text : '';
    }

    function scheduleRender() {
        if (scheduled) return;
        scheduled = true;
        requestAnimationFrame(render);
    }

    entry.addEventListener('click', (event) => {
        if (event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) {
            sidebar?.closest('aside')?.querySelector('[aria-controls="sidebar-menu"][aria-expanded="true"]')?.click();
        }
    });
    // React Router 站内导航可能经 pushState 完成，不会触发 hashchange。
    new MutationObserver((records) => {
        if (!entry.isConnected || renderedHash !== location.hash ||
            (location.hash === trafficHash && !mounted?.host.isConnected) ||
            records.some(({ target }) => sidebar?.contains(target))) {
            scheduleRender();
        }
    }).observe(root, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['data-collapsed'] });
    new MutationObserver(applyTheme).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    window.addEventListener('hashchange', scheduleRender);
    render();
}
