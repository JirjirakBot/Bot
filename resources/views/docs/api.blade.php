@php
    $root = rtrim((string) config('app.url'), '/');
    $resBase = $root.'/api/reseller';

    // method, path (relative to the base), title, description, params [[name, where, type, note]], response sample, errors [[status, code, note]]
    $resEndpoints = [
        ['GET', '/me', 'اطلاعات نماینده و اعتبار', 'هویت، اعتبار و مقداری که الان قابل خرج است.', [], '{
  "id": 3, "brand": "...", "tier": "...", "status": "active",
  "credit": 500000, "spendable": 500000, "credit_floor": 0,
  "expires_at": null, "currency": "IRT", "webhook_url": null
}', []],
        ['GET', '/transactions', 'دفتر تراکنش‌های اعتبار', 'جدیدترین‌ها اول.', [
            ['limit', 'query', 'int', 'پیش‌فرض ۵۰، بین ۱ تا ۲۰۰.'],
        ], '{"data": [{"id": 1, "amount": -150000, "type": "...", "balance_after": 350000, "description": "...", "created_at": "..."}]}', []],
        ['GET', '/catalog', 'کاتالوگ با قیمت نماینده', 'پلن‌های فعالِ قابل فروش، با موقعیت‌ها. قیمت هر موقعیت جدا حساب می‌شود، پس قیمت را از locations[].price بخوانید.', [], '{
  "data": [{
    "id": 10, "name": "...", "category": "...",
    "duration_days": 30, "duration_hours": 0, "data_limit_gb": 50.0,
    "fair_use": false, "ip_limit": null,
    "locations": [{"id": 4, "name": "...", "flag": "🇩🇪", "price": 120000}]
  }]
}', []],
        ['GET', '/services', 'فهرست سرویس‌های فروخته‌شده', 'فقط سرویس‌هایی که همین نماینده فروخته.', [
            ['limit', 'query', 'int', 'پیش‌فرض ۵۰، بین ۱ تا ۲۰۰.'],
        ], '{"data": [{"id": 15, "name": "...", "status": "...", "plan": "...", "data_limit_gb": 50.0, "used_gb": 1.234, "ip_limit": null, "expires_at": "...", "last_connect_at": null, "created_at": "..."}]}', []],
        ['GET', '/services/{id}', 'جزئیات یک سرویس', 'همان خلاصه، به‌علاوهٔ لینک اشتراک و کانفیگ‌ها برای تحویل به مشتری.', [
            ['id', 'path', 'int', 'شناسهٔ سرویس.'],
        ], '{"id": 15, "name": "...", "status": "...", "...": "...", "subscription_url": "https://...", "configs": ["vless://..."]}', [[404, 'not_found', '']]],
        ['POST', '/services', 'خرید سرویس جدید', 'از اعتبار نماینده کم می‌کند. ساخت سرویس ناهمگام است: پاسخ ۲۰۲ است و کانفیگ ندارد؛ از poll یا webhook استفاده کنید.', [
            ['plan_id', 'body', 'int', 'الزامی؛ از /catalog.'],
            ['location_id', 'body', 'int', 'الزامی؛ باید یکی از موقعیت‌های همان پلن باشد.'],
            ['label', 'body', 'string', 'اختیاری، حداکثر ۶۴ نویسه، نام سرویس.'],
        ], '{
  "order_id": 99, "tracking_number": "...", "amount": 120000,
  "status": "provisioning", "credit_after": 380000,
  "poll": "'.$resBase.'/orders/99"
}  // HTTP 202', [
            [422, 'invalid_selection', 'پلن یا موقعیت پیدا نشد یا قابل فروش نیست.'],
            [422, 'location_not_on_plan', 'این موقعیت مال این پلن نیست.'],
            [422, 'location_not_available', 'این موقعیت برای شما فروشی نیست.'],
            [409, 'reseller_has_no_account', 'نماینده حساب تلگرام متصل ندارد.'],
            [402, 'insufficient_credit', 'اعتبار کافی نیست.'],
            [403, 'reseller_inactive', 'نمایندگی فعال نیست.'],
            [422, 'no_buyer', ''],
        ]],
        ['GET', '/orders/{id}', 'وضعیت یک سفارش (poll)', 'بعد از ساخت، status برابر provisioned و service پر می‌شود.', [
            ['id', 'path', 'int', 'order_id که خرید یا تمدید برگرداند.'],
        ], '{"order_id": 99, "tracking_number": "...", "status": "provisioned", "amount": 120000, "service": { "...": "همان ساختار GET /services/{id}" }}', [[404, 'not_found', '']]],
        ['POST', '/services/{id}/renew', 'تمدید سرویس', 'از اعتبار کم می‌کند؛ ناهمگام و ۲۰۲.', [
            ['id', 'path', 'int', 'شناسهٔ سرویس.'],
        ], '{"order_id": 100, "amount": 120000, "status": "provisioning", "credit_after": 260000, "poll": "'.$resBase.'/orders/100"}  // HTTP 202', [
            [404, 'not_found', ''], [422, 'not_renewable', 'این سرویس تمدیدپذیر نیست.'], [402, 'insufficient_credit', ''], [403, 'reseller_inactive', ''],
        ]],
        ['POST', '/services/{id}/revoke', 'تعویض لینک اشتراک', 'اعتبار سرویس را عوض می‌کند تا لینک لو رفته از کار بیفتد.', [
            ['id', 'path', 'int', 'شناسهٔ سرویس.'],
        ], '{"subscription_url": "https://...", "configs": ["..."]}', [
            [404, 'not_found', ''], [422, 'not_supported', 'سرویس به پنل وصل نیست.'], [502, 'panel_error', 'پنل جواب خطا داد.'],
        ]],
        ['DELETE', '/services/{id}', 'حذف سرویس', 'سرویس از فهرست شما پاک می‌شود و (به‌صورت تلاش بی‌تضمین) از پنل هم.', [
            ['id', 'path', 'int', 'شناسهٔ سرویس.'],
        ], '{"deleted": true}', [
            [404, 'not_found', ''],
            [409, 'order_in_flight', 'سفارشی برای این سرویس هنوز در حال پرداخت/ساخت است؛ همراه با message, order, order_status.'],
        ]],
    ];
@endphp
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>مستندات API</title>
    <style>
        :root { --bg:#f6f7f9; --card:#fff; --ink:#1b1f27; --muted:#5d6675; --line:#e2e6ec; --accent:#2563eb; --code:#0f172a; --codeink:#e6edf6; --get:#16a34a; --post:#2563eb; --del:#dc2626; --warn:#b45309; --warnbg:#fff7e6; }
        @media (prefers-color-scheme: dark) { :root:not([data-theme="light"]) { --bg:#0e1116; --card:#161b22; --ink:#e6edf3; --muted:#9aa4b2; --line:#272e38; --accent:#6aa3ff; --code:#0a0d12; --codeink:#e6edf6; --warn:#f0b254; --warnbg:#2a2110; } }
        :root[data-theme="dark"] { --bg:#0e1116; --card:#161b22; --ink:#e6edf3; --muted:#9aa4b2; --line:#272e38; --accent:#6aa3ff; --code:#0a0d12; --codeink:#e6edf6; --warn:#f0b254; --warnbg:#2a2110; }
        * { box-sizing: border-box; }
        body { margin:0; background:var(--bg); color:var(--ink); font:16px/1.9 Vazirmatn, Tahoma, system-ui, sans-serif; }
        main { max-width: 920px; margin: 0 auto; padding: 24px 16px 64px; }
        h1 { font-size: 1.8rem; margin: 0 0 4px; }
        h2 { font-size: 1.35rem; margin: 40px 0 8px; padding-top: 8px; border-top: 1px solid var(--line); }
        h3 { font-size: 1.05rem; margin: 0; }
        p { margin: 6px 0; }
        .muted { color: var(--muted); }
        nav.toc { display:flex; flex-wrap:wrap; gap:8px; margin: 16px 0; }
        nav.toc a { padding:4px 12px; border:1px solid var(--line); border-radius:999px; color:var(--accent); text-decoration:none; background:var(--card); font-size:.9rem; }
        .ep { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:16px; margin:14px 0; }
        .sig { display:flex; align-items:center; gap:10px; flex-wrap:wrap; direction:ltr; justify-content:flex-end; margin-bottom:6px; }
        .sig code { font-size:.95rem; word-break:break-all; }
        .verb { color:#fff; font:700 .75rem/1 ui-monospace, monospace; padding:6px 9px; border-radius:6px; }
        .GET { background:var(--get); } .POST { background:var(--post); } .DELETE { background:var(--del); }
        pre, code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
        pre { direction:ltr; text-align:left; background:var(--code); color:var(--codeink); padding:12px 14px; border-radius:8px; overflow-x:auto; font-size:.82rem; line-height:1.6; margin:8px 0; }
        :not(pre) > code { direction:ltr; unicode-bidi:isolate; background:var(--bg); border:1px solid var(--line); padding:0 6px; border-radius:5px; font-size:.88em; }
        table { width:100%; border-collapse:collapse; font-size:.9rem; margin:8px 0; display:block; overflow-x:auto; }
        th, td { text-align:right; padding:6px 10px; border-bottom:1px solid var(--line); vertical-align:top; }
        th { color:var(--muted); font-weight:600; white-space:nowrap; }
        .note { background:var(--warnbg); border:1px solid var(--warn); color:var(--ink); border-radius:10px; padding:10px 14px; margin:12px 0; font-size:.92rem; }
        .note b { color:var(--warn); }
        details summary { cursor:pointer; color:var(--accent); margin:6px 0; }
    </style>
</head>
<body>
<main>
    <h1>📚 مستندات API</h1>
    <p class="muted">راهنمای اتصال نرم‌افزار خودتان (سایت، CRM، هلپ‌دسک، فروشگاه) به ربات. همهٔ پاسخ‌ها JSON هستند و خطاها شکل <code>{"error": "code"}</code> دارند.</p>

    <nav class="toc">
        <a href="#basics">شروع کار</a>
        <a href="#reseller">API نماینده</a>
        <a href="#webhook">وب‌هوک نماینده</a>
        <a href="#limits">محدودیت و خطاها</a>
    </nav>

    <div class="note"><b>این صفحه عمومی است</b> و هیچ کلید یا اطلاعات فروشگاهی در آن نیست. کلید را فقط در پنل نماینده (اتصال API) می‌بینید و فقط سمت سرور نگه دارید، نه داخل اپ یا فرانت‌اند.</div>

    <h2 id="basics">شروع کار</h2>
    <table>
        <tr><td>برای</td><td>خرید و مدیریت سرویس با اعتبار نماینده</td></tr>
        <tr><td>آدرس پایه</td><td><code>{{ $resBase }}</code></td></tr>
        <tr><td>احراز هویت</td><td>هدر <code>Authorization: Bearer &lt;token&gt;</code> یا <code>X-Reseller-Token: &lt;token&gt;</code></td></tr>
        <tr><td>کلید از کجا</td><td>پنل نماینده ← «اتصال API»؛ باید مدیر سیستم دسترسی API را برای نماینده روشن کرده باشد</td></tr>
    </table>
    <p>نمونهٔ اولین درخواست:</p>
<pre>curl -H "Accept: application/json" \
     -H "Authorization: Bearer &lt;token&gt;" \
     "{{ $resBase }}/me"</pre>
    <p>بدنهٔ درخواست‌های POST را JSON (<code>Content-Type: application/json</code>) بفرستید.</p>

    <h2 id="reseller">API نماینده — کاتالوگ، خرید و سرویس‌ها</h2>
    <p class="muted">پایه: <code>{{ $resBase }}</code> — قیمت‌ها و ارز همان فروشگاه است (معمولاً تومان، عدد صحیح).</p>
    @foreach ($resEndpoints as [$verb, $path, $title, $desc, $params, $sample, $errors])
        @include('docs.endpoint', ['verb' => $verb, 'base' => $resBase, 'path' => $path, 'title' => $title, 'desc' => $desc, 'params' => $params, 'sample' => $sample, 'errors' => $errors, 'auth' => 'Authorization: Bearer <token>'])
    @endforeach
    <div class="note"><b>تأییدنشده:</b> مقدارهای دقیق فیلدهای <code>status</code> سرویس و سفارش (به‌جز <code>provisioning</code> و <code>provisioned</code>) و مقدارهای <code>type</code> تراکنش و <code>tier</code> نماینده در کد به‌صورت فهرست ثابت تعریف نشده؛ رشته‌های ناشناخته را تحمل کنید. اعتبارسنجی بدنهٔ <code>POST /services</code> با قالب استاندارد لاراول پاسخ می‌دهد (۴۲۲ با <code>message</code> و <code>errors</code>) وقتی هدر <code>Accept: application/json</code> بفرستید.</div>

    <h2 id="webhook">وب‌هوک نماینده</h2>
    <p>اگر در پنل نماینده آدرس وب‌هوک (فقط https و عمومی) ثبت کنید، بعد از آماده‌شدن هر سرویس یک <code>POST</code> به آن می‌آید و لازم نیست مرتب poll کنید. کلید امضا در همان صفحه است؛ بدون کلید هیچ وب‌هوکی فرستاده نمی‌شود.</p>
    <p>رویدادها: <code>service.provisioned</code> (خرید جدید) و <code>service.renewed</code> (تمدید). تلاش مجدد: ۵ بار با فاصله‌های ۱۰ ثانیه تا ۱۵ دقیقه روی پاسخ ۵xx یا خطای شبکه؛ ریدایرکت دنبال نمی‌شود، و پاسخ ۴xx یعنی «دیگر نفرست».</p>
<pre>POST https://your-site.example/hook
Content-Type: application/json
X-Event: service.provisioned
X-Timestamp: 1762600000
X-Signature: hex(hmac_sha256(secret, X-Timestamp + "." + raw_body))

{
  "event": "service.provisioned",
  "sent_at": "2026-01-01T10:00:00+00:00",
  "data": {
    "order_id": 99, "tracking_number": "...", "service_id": 15, "name": "...",
    "status": "...", "plan": "...", "data_limit_gb": 50.0,
    "expires_at": "...", "subscription_url": "https://...", "configs": ["vless://..."]
  }
}</pre>
    <p>نمونهٔ تأیید امضا (PHP): امضا را روی <b>بدنهٔ خام</b> حساب کنید، نه JSON دوباره‌ساخته‌شده؛ و <code>X-Timestamp</code> قدیمی را رد کنید.</p>
<pre>$expected = hash_hmac('sha256', $_SERVER['HTTP_X_TIMESTAMP'].'.'.file_get_contents('php://input'), $secret);
$ok = hash_equals($expected, $_SERVER['HTTP_X_SIGNATURE'])
   && abs(time() - (int) $_SERVER['HTTP_X_TIMESTAMP']) < 300;</pre>

    <h2 id="limits">محدودیت نرخ و خطاهای مشترک</h2>
    <table>
        <tr><th>وضعیت</th><th>کد</th><th>معنی</th></tr>
        <tr><td>401</td><td><code>missing_token</code> / <code>invalid_token</code></td><td>توکن نیست یا اشتباه است.</td></tr>
        <tr><td>403</td><td><code>api_disabled</code>، <code>reseller_&lt;status&gt;</code>، <code>reseller_expired</code>، <code>shop_inactive</code></td><td>دسترسی API خاموش است، نمایندگی فعال/منقضی نیست، یا فروشگاه والد فعال نیست.</td></tr>
        <tr><td>429</td><td>—</td><td>پیش‌فرض ۳۰۰ در دقیقه برای هر توکن. <i>شکل بدنهٔ پاسخ ۴۲۹ تأیید نشده (پاسخ پیش‌فرض لاراول).</i></td></tr>
    </table>
    <p class="muted">در پاسخ‌های خطای این API، فیلد اختیاری <code>message</code> توضیح انگلیسی می‌دهد. برای منطق برنامه فقط به <code>error</code> تکیه کنید.</p>
</main>
</body>
</html>
