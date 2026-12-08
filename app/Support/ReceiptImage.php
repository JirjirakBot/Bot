<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A receipt's bytes, wherever they are: a mini-app upload is a file on disk, a receipt sent to the
 * bot is a Telegram file_id fetched through the shop's own bot. Used by the mini app's staff receipt page.
 */
final class ReceiptImage
{
    /** @return array{bytes:string, mime:string}|null */
    public static function fetch(Tenant $tenant, Payment $payment): ?array
    {
        $path = (string) $payment->receipt_path;
        if ($path === '') {
            return null;
        }

        try {
            if (Storage::exists($path)) {
                return ['bytes' => (string) Storage::get($path), 'mime' => (string) (Storage::mimeType($path) ?: 'image/jpeg')];
            }

            $url = TelegramSender::bot($tenant)?->getFile($path)?->url();
            if (! $url) {
                return null;
            }

            $request = Http::timeout(20);
            if ($proxy = config('services.telegram.proxy')) {
                $request = $request->withOptions(['proxy' => $proxy]);
            }
            $response = $request->get($url);

            // Telegram serves a photo's largest rendition as JPEG, whatever was uploaded.
            return $response->successful() && $response->body() !== ''
                ? ['bytes' => $response->body(), 'mime' => 'image/jpeg']
                : null;
        } catch (Throwable $e) {
            report(SecretScrubber::throwable($e));   // both Telegram file URLs carry the bot token

            return null;
        }
    }
}
