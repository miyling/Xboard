<!doctype html>
<html lang="zh-CN">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no" />
  <title>{{$title}}</title>
  <script type="module" crossorigin src="/theme/{{$theme}}/assets/umi.js"></script>
</head>

<body>

  <script>
    window.routerBase = "/";
    window.settings = {
      title: '{{$title}}',
      assets_path: '/theme/{{$theme}}/assets',
      theme: {
        color: '{{ $theme_config['theme_color'] ?? "default" }}',
      },
      version: '{{$version}}',
      background_url: '{{$theme_config['background_url']}}',
      description: '{{$description}}',
      i18n: [
        'zh-CN',
        'en-US',
        'ja-JP',
        'vi-VN',
        'ko-KR',
        'zh-TW',
        'fa-IR'
      ],
      logo: '{{$logo}}'
    }
  </script>
  <div id="app"></div>
  <a id="xboard-traffic-ledger-entry" href="/traffic-usage" hidden>使用量账本</a>
  <style>
    #xboard-traffic-ledger-entry:not([hidden]) {
      position: fixed; z-index: 20; inset-inline-end: max(1rem, env(safe-area-inset-right));
      inset-block-end: max(1rem, env(safe-area-inset-bottom)); padding: .65rem .9rem;
      border: 1px solid #626b79; border-radius: .4rem; background: #202733; color: #fff;
      font: 600 .875rem system-ui, sans-serif; text-decoration: underline; text-underline-offset: .2em;
    }
    #xboard-traffic-ledger-entry:focus-visible { outline: 2px solid #4387e7; outline-offset: 3px; }
  </style>
  <script>
    (() => {
      const entry = document.getElementById('xboard-traffic-ledger-entry');
      const update = () => {
        entry.hidden = location.hash.split('?')[0].replace(/\/$/, '') !== '#/traffic';
      };
      window.addEventListener('hashchange', update);
      update();
    })();
  </script>
  {!! $theme_config['custom_html'] !!}
</body>

</html>