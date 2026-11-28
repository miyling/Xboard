<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="referrer" content="no-referrer">
    <title>使用量账本 · Xboard</title>
    <link rel="stylesheet" href="/assets/traffic/traffic.css">
    <script type="module" src="/assets/traffic/traffic-standalone.js"></script>
</head>
<body>
    <header class="masthead">
        <div class="frame masthead-inner">
            <span class="wordmark">Xboard</span>
            <div class="masthead-actions">
                <a href="/#/traffic">返回面板</a>
                <button type="button" id="leave" hidden>退出本页</button>
            </div>
        </div>
    </header>
    <main class="frame traffic-content" data-mode="user" data-api-base="/api/v1/user/stat/traffic-usage">
        @include('traffic.content', ['admin' => false])
    </main>
</body>
</html>
