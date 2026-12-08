<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    {{-- The page carries a subscription link in its body; keep it out of referers and caches. --}}
    <meta name="referrer" content="no-referrer">
    <title>افزودن به {{ $label }}</title>
    <style>
        :root { color-scheme: light dark; --bg:#0f1115; --card:#181b22; --fg:#f2f4f8; --muted:#9aa3b2; --accent:#3b82f6; --line:#262b35; }
        @media (prefers-color-scheme: light) {
            :root { --bg:#f4f6fa; --card:#fff; --fg:#111827; --muted:#6b7280; --accent:#2563eb; --line:#e5e7eb; }
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
            padding: 20px; background: var(--bg); color: var(--fg);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Vazirmatn, Tahoma, sans-serif;
        }
        .card { width: 100%; max-width: 420px; background: var(--card); border: 1px solid var(--line); border-radius: 18px; padding: 22px; }
        h1 { margin: 0 0 6px; font-size: 19px; }
        p { margin: 0 0 16px; color: var(--muted); font-size: 14px; line-height: 1.7; }
        .btn {
            display: block; width: 100%; padding: 14px; margin-bottom: 10px; border: 0; border-radius: 12px;
            background: var(--accent); color: #fff; font: inherit; font-weight: 600; font-size: 15px;
            text-align: center; text-decoration: none; cursor: pointer;
        }
        .btn.ghost { background: transparent; color: var(--fg); border: 1px solid var(--line); font-weight: 500; }
        .sub {
            margin: 14px 0 0; padding: 10px; border-radius: 10px; background: var(--bg); border: 1px solid var(--line);
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 11px; color: var(--muted);
            word-break: break-all; direction: ltr; text-align: left; max-height: 76px; overflow: auto;
        }
        .ok { color: #22c55e; font-weight: 600; }
        .brand { margin: 18px 0 0; text-align: center; font-size: 12px; color: var(--muted); }
    </style>
</head>
<body>
    <div class="card">
        <h1>افزودن سرویس به {{ $label }}</h1>
        <p>اگر برنامه باز نشد، دکمه زیر را بزنید.</p>

        <a class="btn" id="open" href="{{ $target }}">📲 باز کردن {{ $label }}</a>

        @if ($store)
            <a class="btn ghost" href="{{ $store }}" target="_blank" rel="noopener noreferrer">⬇️ نصب {{ $label }}</a>
        @endif

        <button class="btn ghost" id="copy" type="button">📋 کپی لینک اشتراک</button>
        <div class="sub" id="sub">{{ $sub }}</div>

        <p class="brand">{{ $brand }}</p>
    </div>

    <script>
        (function () {
            var target = @json($target);
            var sub = @json($sub);

            // Attempt the hand-off immediately. A scheme the OS cannot resolve fails silently here,
            // which is exactly why the buttons above stay on the page rather than being a fallback
            // we reveal on a timer — a timer cannot tell "app opened" from "nothing happened".
            try { window.location.href = target; } catch (e) {}

            document.getElementById('copy').addEventListener('click', function () {
                var btn = this;
                var done = function () {
                    btn.textContent = '✅ کپی شد';
                    btn.classList.add('ok');
                    setTimeout(function () { btn.textContent = '📋 کپی لینک اشتراک'; btn.classList.remove('ok'); }, 1800);
                };

                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(sub).then(done, select);
                } else {
                    select();
                }

                // Telegram's webview denies clipboard access on some builds; selecting the text is
                // the one thing that always works, and leaves the customer one long-press away.
                function select() {
                    var node = document.getElementById('sub');
                    var range = document.createRange();
                    range.selectNodeContents(node);
                    var sel = window.getSelection();
                    sel.removeAllRanges();
                    sel.addRange(range);
                }
            });
        })();
    </script>
</body>
</html>
