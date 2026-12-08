<x-filament-panels::page>
    <div class="space-y-6" dir="rtl">
        <div class="grid gap-4 lg:grid-cols-2">
            <x-filament::section icon="heroicon-o-arrow-down-tray">
                <x-slot name="heading">پشتیبان‌گیری</x-slot>
                <x-slot name="description">دریافت یک فایل فشرده (‎.sql.gz‎) از کل پایگاه‌داده.</x-slot>

                <div class="space-y-3 text-sm leading-7 text-gray-600 dark:text-gray-300">
                    <p>روی «دانلود پشتیبان» بالای صفحه بزنید تا نسخه‌ی کامل پایگاه‌داده تهیه و دانلود شود.</p>
                    <p>فایل شامل ساختار همه‌ی جدول‌ها و داده‌های آن‌هاست و با همین ابزار قابل بازیابی است.</p>
                </div>
            </x-filament::section>

            <x-filament::section icon="heroicon-o-shield-exclamation">
                <x-slot name="heading">بازیابی</x-slot>
                <x-slot name="description">بازگرداندن پایگاه‌داده از یک فایل پشتیبان.</x-slot>

                <div class="space-y-3 text-sm leading-7 text-gray-600 dark:text-gray-300">
                    <p class="rounded-xl bg-danger-50 p-3 font-medium text-danger-700 dark:bg-danger-500/10 dark:text-danger-300">
                        ⚠️ بازیابی، کل داده‌های فعلی را با محتوای فایل جایگزین می‌کند و بازگشت‌ناپذیر است. پیش از بازیابی حتماً یک پشتیبان تازه بگیرید.
                    </p>
                    <p>روی «بازیابی از فایل» بالای صفحه بزنید، فایل ‎.sql.gz‎ را بارگذاری کنید و عبارت تأیید را وارد کنید.</p>
                </div>
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>
