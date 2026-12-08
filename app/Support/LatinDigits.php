<?php

namespace App\Support;

use App\Models\Tenant;
use Throwable;

/**
 * «🔢 اعداد لاتین» — every digit the bot shows a customer as 0–9 instead of ۰–۹.
 *
 * «کاش تمام اعداد ربات رو لاتین میکردی. تو ذوق می‌زنه بعضی از اعداد فارسی، تو بخش‌های مختلف ربات»:
 * the bot mixes the two today — prices come out of number_format() Latin, counts and dates come out
 * of Num::persian() and Jalali Persian, and the shop's own texts are whatever the seller typed — so
 * one screen can read «۳۰ روز · 150,000 تومان». The digits come from ~650 call sites, a date helper
 * and every string a seller ever saved; converting them one by one would miss some, and the ones
 * missed are what the customer reads.
 *
 * So it is done where everything leaves: BotFactory::normalizeOutgoing() runs every API call through
 * normalizeRequest(), the same boundary that already handles premium emoji. A shop that turns the
 * switch on gets Latin digits in message text, captions, button labels and callback alerts — the
 * places a reader sees — and nothing else is touched: callback data, URLs and ids never carry a
 * Persian digit this would have to leave alone.
 *
 * Off by default: it changes how every message of a shop that is happy with Persian digits looks.
 *
 * The bottom keyboard is the one place a converted label comes BACK: a tap sends the label's text
 * as a message. PremiumEmoji::buttonLabel() — «the label as the phone sends it» — applies the same
 * conversion, so the keyboard maps keep recognising their own buttons.
 */
final class LatinDigits
{
    public const SWITCH = 'latin_digits';

    /** Persian (U+06F0…) and Arabic-Indic (U+0660…) digits, and the Arabic decimal/thousands marks. */
    private const MAP = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '٫' => '.', '٬' => ',',
    ];

    /** Fields that are text a person reads. Everything else in a request is left exactly as it was. */
    private const FIELDS = ['text', 'caption', 'title', 'description', 'question', 'explanation'];

    public static function enabled(?Tenant $tenant): bool
    {
        try {
            return $tenant !== null && $tenant->switch(self::SWITCH, false);
        } catch (Throwable) {
            return false;
        }
    }

    public static function apply(string $text): string
    {
        return strtr($text, self::MAP);
    }

    /** apply(), only for a shop that turned it on. */
    public static function for(?Tenant $tenant, string $text): string
    {
        return self::enabled($tenant) ? self::apply($text) : $text;
    }

    /**
     * One outgoing request with its readable digits made Latin. Never throws: digits are cosmetic,
     * and a normalizer that raised inside the send path would turn that into a lost message.
     *
     * @param  array{json?: array<string,mixed>, multipart?: list<array{name:string,contents:mixed}>}  $request
     */
    public static function normalizeRequest(array $request, ?Tenant $tenant): array
    {
        if (! self::enabled($tenant)) {
            return $request;
        }

        try {
            if (isset($request['json']) && is_array($request['json'])) {
                $request['json'] = self::rewrite($request['json']);
            }

            if (isset($request['multipart']) && is_array($request['multipart'])) {
                foreach ($request['multipart'] as $i => $part) {
                    if (! is_array($part) || isset($part['filename'])) {
                        continue;
                    }
                    $name = (string) ($part['name'] ?? '');
                    $contents = $part['contents'] ?? null;
                    if ($name !== '' && is_string($contents)) {
                        $request['multipart'][$i]['contents'] = self::rewrite([$name => $contents])[$name];
                    }
                }
            }
        } catch (Throwable) {
            // leave whatever was not yet rewritten as it was
        }

        return $request;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function rewrite(array $params): array
    {
        foreach (self::FIELDS as $key) {
            if (isset($params[$key]) && is_string($params[$key])) {
                $params[$key] = self::apply($params[$key]);
            }
        }
        if (isset($params['reply_markup'])) {
            $params['reply_markup'] = self::keyboard($params['reply_markup']);
        }

        return $params;
    }

    /**
     * Button labels only — the Nutgram object on the JSON path, an encoded string on multipart.
     */
    private static function keyboard(mixed $markup): mixed
    {
        if (is_string($markup)) {
            $decoded = json_decode($markup, true);

            return is_array($decoded)
                ? json_encode(self::keyboard($decoded), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : $markup;
        }

        foreach (['inline_keyboard', 'keyboard'] as $grid) {
            if (is_array($markup) && is_array($markup[$grid] ?? null)) {
                foreach ($markup[$grid] as $r => $row) {
                    foreach ((array) $row as $c => $button) {
                        if (is_string($button)) {
                            $markup[$grid][$r][$c] = self::apply($button);
                        } elseif (is_array($button) && is_string($button['text'] ?? null)) {
                            $markup[$grid][$r][$c]['text'] = self::apply($button['text']);
                        }
                    }
                }
            } elseif (is_object($markup) && is_array($markup->{$grid} ?? null)) {
                foreach ($markup->{$grid} as $row) {
                    foreach ((array) $row as $button) {
                        if (is_object($button) && is_string($button->text ?? null)) {
                            $button->text = self::apply($button->text);
                        }
                    }
                }
            }
        }

        return $markup;
    }
}
