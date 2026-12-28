<!doctype html>
<html lang="fa" dir="rtl" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<title>{{ $brand }}</title>
{{-- Telegram's WebApp bridge, served from THIS host: a customer behind an MTProto proxy has only
     Telegram's own traffic proxied, and telegram.org is filtered for the webview. The pinned copy is
     public/js/telegram-web-app.js; telegram.org stays only as the fallback. --}}
<script src="/js/telegram-web-app.js?v={{ \App\Support\MiniApp::assetVersion('js/telegram-web-app.js') }}"></script>
<script>window.Telegram&&window.Telegram.WebApp||document.write('<script src="https://telegram.org/js/telegram-web-app.js"><\/script>');</script>
<link rel="stylesheet" href="/css/fonts/vazirmatn.css?v={{ \App\Support\MiniApp::assetVersion('css/fonts/vazirmatn.css') }}">
@foreach (['miniapp-tokens', 'miniapp-components', 'miniapp-v2', 'miniapp-look'] as $sheet)
<link rel="stylesheet" href="/css/{{ $sheet }}.css?v={{ \App\Support\MiniApp::assetVersion('css/'.$sheet.'.css') }}">
@endforeach
@if (! empty($background))
{{-- «🖼 عکس پس‌زمینه»: the shop's own picture behind the pages, which then let it show through. --}}
<style>body.has-bg{background:var(--jk-canvas) url('{{ $background }}') center/cover fixed}.has-bg .jk-page{background:color-mix(in srgb,var(--jk-canvas) 88%,transparent)}</style>
@endif
</head>
<body @class(['has-bg' => ! empty($background)])>
<div id="app" aria-live="polite"></div>
<noscript>برای استفاده از مینی‌اپ، جاوااسکریپت باید روشن باشد.</noscript>
@php
    $config = [
        'slug' => $slug,
        'bot' => $botUsername ?? '',
        'brand' => $brand,
        'texts' => $texts ?? [],
        'autoSkip' => (bool) ($autoSkip ?? true),
        'start' => $start ?? null,
    ];
@endphp
<script>window.JK_CONFIG = {!! json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};</script>
@php
    // The runtime first, then every flow (flow-core first: the others use its fallback screens).
    $flows = glob(public_path('js/miniapp-v2/flow-*.js')) ?: [];
    usort($flows, fn ($a, $b) => (basename($a) !== 'flow-core.js') <=> (basename($b) !== 'flow-core.js') ?: strcmp($a, $b));
    $scripts = array_merge(
        ['js/miniapp-v2/icons.js', 'js/miniapp-v2/components.js', 'js/miniapp-v2/app.js'],
        array_map(fn ($f) => 'js/miniapp-v2/'.basename($f), $flows),
    );
@endphp
@foreach ($scripts as $script)
<script src="/{{ $script }}?v={{ \App\Support\MiniApp::assetVersion($script) }}"></script>
@endforeach
<script>JK.boot();</script>
</body>
</html>
