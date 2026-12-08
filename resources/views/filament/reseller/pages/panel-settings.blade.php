<x-filament-panels::page>
    <div class="space-y-6" dir="rtl">
        <div class="grid gap-4 lg:grid-cols-3">
            <x-filament::section class="lg:col-span-2" icon="heroicon-o-key">
                <x-slot name="heading">کلید دسترسی اختصاصی</x-slot>
                <x-slot name="description">این توکن هویت نمایندگی شما را در همه درخواست‌های API تأیید می‌کند.</x-slot>

                <div
                    class="space-y-4"
                    x-data="{ copied: false }"
                >
                    @if ($token !== '')
                        <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                            <div class="mb-2 text-xs font-bold text-gray-500 dark:text-gray-400">توکن جدید شما</div>
                            <code x-ref="token" class="block select-all break-all text-sm leading-7 text-gray-900 dark:text-white">{{ $token }}</code>
                        </div>
                        <p class="rounded-xl bg-warning-50 p-3 text-sm font-medium leading-7 text-warning-700 dark:bg-warning-500/10 dark:text-warning-300">
                            این توکن فقط همین یک بار نمایش داده می‌شود و ما آن را نگه نمی‌داریم. همین حالا کپی و در جای امنی ذخیره کنید.
                        </p>

                        <x-filament::button
                            color="gray"
                            icon="heroicon-o-clipboard-document"
                            x-on:click="navigator.clipboard.writeText($refs.token.innerText); copied = true; setTimeout(() => copied = false, 1800)"
                        >
                            <span x-show="! copied">کپی توکن</span>
                            <span x-show="copied" x-cloak>کپی شد</span>
                        </x-filament::button>
                    @else
                        <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm leading-7 text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                            توکن فعال شما ساخته شده و کار می‌کند. برای امنیت، توکن فقط هنگام ساخت نمایش داده می‌شود و ما خودش را نگه نمی‌داریم.
                            اگر آن را ندارید، «ساخت توکن جدید» را بزنید؛ توکن قبلی از کار می‌افتد.
                        </div>
                    @endif
                </div>
            </x-filament::section>

            <x-filament::section icon="heroicon-o-shield-check">
                <x-slot name="heading">نکته امنیتی</x-slot>

                <div class="space-y-3 text-sm leading-7 text-gray-600 dark:text-gray-300">
                    <p>توکن را فقط در سمت سرور نگه دارید و آن را داخل اپ یا کد فرانت‌اند قرار ندهید.</p>
                    <p class="rounded-xl bg-warning-50 p-3 font-medium text-warning-700 dark:bg-warning-500/10 dark:text-warning-300">
                        با ساخت توکن جدید، تمام اتصال‌های قبلی بلافاصله از دسترس خارج می‌شوند.
                    </p>
                </div>
            </x-filament::section>
        </div>

        <x-filament::section icon="heroicon-o-command-line">
            <x-slot name="heading">شروع سریع</x-slot>
            <x-slot name="description">برای اولین درخواست موفق، این سه مرحله را انجام دهید.</x-slot>

            <div class="grid gap-5 lg:grid-cols-3">
                <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <div class="mb-3 flex items-center gap-2 font-bold">
                        <span class="grid h-7 w-7 place-items-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-300">۱</span>
                        آدرس پایه
                    </div>
                    <code class="block select-all break-all text-xs leading-6">{{ $apiBase }}</code>
                </div>
                <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <div class="mb-3 flex items-center gap-2 font-bold">
                        <span class="grid h-7 w-7 place-items-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-300">۲</span>
                        هدر احراز هویت
                    </div>
                    <code class="block select-all break-all text-xs leading-6">Authorization: Bearer &lt;token&gt;</code>
                </div>
                <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <div class="mb-3 flex items-center gap-2 font-bold">
                        <span class="grid h-7 w-7 place-items-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-300">۳</span>
                        نوع پاسخ
                    </div>
                    <code class="block select-all break-all text-xs leading-6">Accept: application/json</code>
                </div>
            </div>

            <div class="mt-5">
                <div class="mb-2 text-sm font-bold text-gray-700 dark:text-gray-200">نمونه درخواست</div>
                <pre class="overflow-x-auto rounded-xl border border-gray-200 bg-gray-950 p-4 text-xs leading-7 text-gray-100 dark:border-white/10"><code>curl -H "Accept: application/json" \
  -H "Authorization: Bearer {{ $token !== '' ? $token : '<token>' }}" \
  {{ $apiBase }}/me</code></pre>
            </div>
        </x-filament::section>

        @unless ($apiEnabled)
            <x-filament::section icon="heroicon-o-lock-closed">
                <x-slot name="heading">API هنوز فعال نشده است</x-slot>
                <div class="text-sm leading-7 text-gray-600 dark:text-gray-300">
                    توکن شما ساخته شده، اما دسترسی API برای نمایندگی شما روشن نیست و همه درخواست‌ها با خطای
                    <code class="text-xs">api_disabled</code> رد می‌شوند. برای فعال‌سازی با فروشنده اصلی تماس بگیرید.
                </div>
            </x-filament::section>
        @endunless

        <x-filament::section icon="heroicon-o-list-bullet" collapsible>
            <x-slot name="heading">فهرست سرویس‌های API</x-slot>
            <x-slot name="description">همه آدرس‌ها نسبت به آدرس پایه بالا هستند.</x-slot>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr class="border-b border-gray-200 dark:border-white/10">
                            <th class="py-2 pe-3 text-start font-bold">متد</th>
                            <th class="py-2 pe-3 text-start font-bold">آدرس</th>
                            <th class="py-2 text-start font-bold">کار</th>
                        </tr>
                    </thead>
                    <tbody class="leading-7">
                        @foreach ([
                            ['GET', '/me', 'اعتبار، سطح و مقدار قابل‌استفاده'],
                            ['GET', '/catalog', 'پلن‌ها و لوکیشن‌ها با قیمت نمایندگی شما'],
                            ['GET', '/services', 'سرویس‌هایی که فروخته‌اید'],
                            ['POST', '/services', 'ساخت سرویس (کسر از اعتبار) — پاسخ ۲۰۲'],
                            ['GET', '/services/{id}', 'جزئیات + لینک اشتراک و کانفیگ‌ها'],
                            ['POST', '/services/{id}/renew', 'تمدید (کسر از اعتبار)'],
                            ['POST', '/services/{id}/revoke', 'تعویض لینک اتصال'],
                            ['DELETE', '/services/{id}', 'حذف سرویس'],
                            ['GET', '/orders/{id}', 'وضعیت سفارش؛ پس از آماده شدن، کانفیگ را برمی‌گرداند'],
                            ['GET', '/transactions', 'گردش اعتبار'],
                        ] as [$method, $path, $what])
                            <tr class="border-b border-gray-100 dark:border-white/5">
                                <td class="py-2 pe-3"><code class="text-xs font-bold">{{ $method }}</code></td>
                                <td class="py-2 pe-3"><code class="text-xs">{{ $path }}</code></td>
                                <td class="py-2 text-gray-600 dark:text-gray-300">{{ $what }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="mt-5 rounded-xl bg-info-50 p-3 text-sm leading-7 text-info-700 dark:bg-info-500/10 dark:text-info-300">
                ساخت سرویس پاسخ <code class="text-xs">202</code> می‌دهد، چون ساخت روی پنل کمی طول می‌کشد.
                یا <code class="text-xs">/orders/&#123;id&#125;</code> را بررسی کنید، یا Webhook را تنظیم کنید تا خودتان خبر شوید.
            </div>
        </x-filament::section>

        <x-filament::section icon="heroicon-o-bell-alert">
            <x-slot name="heading">اعلان خودکار (Webhook)</x-slot>
            <x-slot name="description">به‌جای بررسی مکرر، آماده شدن هر سرویس را به شما اطلاع می‌دهیم.</x-slot>

            @if ($webhookUrl)
                <div class="space-y-4">
                    <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                        <div class="mb-2 text-xs font-bold text-gray-500 dark:text-gray-400">آدرس فعال</div>
                        <code class="block select-all break-all text-sm leading-7 text-gray-900 dark:text-white">{{ $webhookUrl }}</code>
                    </div>

                    @if ($this->webhookSecret())
                        <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                            <div class="mb-2 text-xs font-bold text-gray-500 dark:text-gray-400">کلید امضا (Webhook Secret)</div>
                            <code class="block select-all break-all text-sm leading-7 text-gray-900 dark:text-white">{{ $this->webhookSecret() }}</code>
                        </div>
                    @endif

                    <div class="text-sm leading-7 text-gray-600 dark:text-gray-300">
                        <p class="mb-2 font-bold">چطور صحت درخواست را بررسی کنید:</p>
                        <p>هر درخواست سه هدر دارد: <code class="text-xs">X-Signature</code>، <code class="text-xs">X-Timestamp</code> و <code class="text-xs">X-Event</code>.</p>
                        <p>امضا برابر است با <code class="text-xs">HMAC-SHA256(timestamp + "." + body, secret)</code>.</p>
                        <p class="mt-2 rounded-xl bg-warning-50 p-3 font-medium text-warning-700 dark:bg-warning-500/10 dark:text-warning-300">
                            درخواستی که امضایش را بررسی نکرده‌اید معتبر نیست — هر کسی می‌تواند چنین درخواستی بسازد.
                        </p>
                    </div>

                    <pre class="overflow-x-auto rounded-xl border border-gray-200 bg-gray-950 p-4 text-xs leading-7 text-gray-100 dark:border-white/10"><code>$raw = file_get_contents('php://input');
$expected = hash_hmac('sha256', $_SERVER['HTTP_X_TIMESTAMP'] . '.' . $raw, $secret);

if (! hash_equals($expected, $_SERVER['HTTP_X_SIGNATURE'])) {
    http_response_code(401);
    exit;
}</code></pre>

                    <div class="text-sm leading-7 text-gray-600 dark:text-gray-300">
                        رویدادها: <code class="text-xs">service.provisioned</code> · <code class="text-xs">service.renewed</code>.
                        پاسخ <code class="text-xs">2xx</code> بدهید؛ خطای ۵xx تا چند بار تکرار می‌شود.
                    </div>
                </div>
            @else
                <div class="text-sm leading-7 text-gray-600 dark:text-gray-300">
                    هنوز آدرسی تنظیم نشده است. با دکمه «تنظیم Webhook» در بالای صفحه، آدرس خود را وارد کنید.
                </div>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
