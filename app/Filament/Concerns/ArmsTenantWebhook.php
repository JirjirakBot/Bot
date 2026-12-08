<?php

namespace App\Filament\Concerns;

use App\Models\Tenant;
use App\Services\Provisioning\TenantProvisioner;
use Filament\Notifications\Notification;

/**
 * Arms the shop's webhook as part of saving the shop-settings page, like the first-install command and
 * the reseller own-bot flow do, and tells the admin what happened either way.
 *
 * The outcome is always reported. A silent failure here is the worst case — the record looks saved
 * and correct while the bot answers nobody, which is indistinguishable from a broken token, a wrong
 * TELEGRAM_WEBHOOK_BASE_URL, or a tunnel that is down.
 */
trait ArmsTenantWebhook
{
    protected function armWebhookFor(Tenant $tenant): void
    {
        $result = app(TenantProvisioner::class)->armOrFinishLater($tenant->refresh());

        if ($result['ok']) {
            Notification::make()
                ->success()
                ->title('وبهوک ربات تنظیم شد')
                ->body('ربات @'.($result['username'] ?? '—').' به این سرور وصل شد و آماده پاسخ‌دهی است.')
                ->send();

            return;
        }

        // Silence is not a refusal. Saying «تلگرام توکن را نپذیرفت» for a timeout is what sends an
        // operator to revoke a good token — and the retry is already queued, so say that instead.
        if ($result['queued']) {
            Notification::make()
                ->warning()
                ->title('تلگرام برای این ربات پاسخ نداد')
                ->body('توکن رد نشده است. اتصال وبهوک تا یک ساعت، هر پنج دقیقه دوباره امتحان می‌شود و به‌محض پاسخ تلگرام برقرار خواهد شد.')
                ->persistent()
                ->send();

            return;
        }

        [$title, $body] = match ($result['error']) {
            'no_token' => [
                'توکن ربات وارد نشده است',
                'تا زمانی که توکن ربات ثبت نشود، این فروشگاه ربات فعالی ندارد. توکن را در بخش «اتصال و تنظیمات پیشرفته» وارد کنید.',
            ],
            'no_base_url' => [
                'آدرس عمومی سرور تنظیم نشده است',
                'مقدار TELEGRAM_WEBHOOK_BASE_URL در .env خالی است، بنابراین آدرسی برای تحویل پیام‌ها به تلگرام وجود ندارد. پس از تنظیم آن، دستور «php artisan bot:set-webhook '.$tenant->slug.'» را اجرا کنید.',
            ],
            'set_webhook_failed' => [
                'تنظیم وبهوک ناموفق بود',
                'تلگرام آدرس وبهوک را نپذیرفت. آدرس عمومی سرور باید HTTPS و از اینترنت قابل دسترسی باشد.',
            ],
            default => [
                'تلگرام توکن ربات را نپذیرفت',
                'خطای تلگرام: '.($result['error'] ?? 'نامشخص').' — توکن را بررسی کنید و ذخیره را دوباره انجام دهید.',
            ],
        };

        Notification::make()
            ->warning()
            ->title($title)
            ->body($body)
            ->persistent()   // a bot that cannot receive updates must not be dismissed by a timer
            ->send();
    }
}
