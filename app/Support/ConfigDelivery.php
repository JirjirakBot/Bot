<?php

namespace App\Support;

use App\Models\Account;
use App\Panels\Data\ConfigFile;
use App\Panels\PanelAdapterFactory;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/**
 * Delivers a service's connection details to a chat according to the tenant's delivery
 * mode: the subscription link, the individual configs, or both. Each item is its own
 * message with a QR image and a copyable (tap-to-copy) caption.
 *
 * Delivery is not one message — it is one or two per config, so a customer with five configs gets
 * up to ten. Multiply that by a bulk gift that provisions thousands of services and this becomes
 * the largest single source of Telegram traffic in the system, which is why every send here goes
 * through the tenant's shared rate budget. Ungated, a campaign 429'd its own config deliveries and
 * customers were left holding an "activated" message with no config behind it.
 */
class ConfigDelivery
{
    /** @return 'sublink'|'configs'|'both' */
    public static function mode(Account $account): string
    {
        // Per-panel override (set from the panel edit screen) wins over the tenant default:
        // an admin can turn the "send sub" / "send config" buttons on or off for each panel.
        $meta = $account->panel?->meta ?? [];
        if (array_key_exists('send_sub', $meta) || array_key_exists('send_config', $meta)) {
            $sub = (bool) ($meta['send_sub'] ?? true);
            $cfg = (bool) ($meta['send_config'] ?? true);

            return $sub && $cfg ? 'both' : ($sub ? 'sublink' : 'configs');
        }

        $mode = $account->tenant?->branding['delivery_mode'] ?? 'both';

        return in_array($mode, ['sublink', 'configs', 'both'], true) ? $mode : 'both';
    }

    /**
     * `$wayBack` false leaves the closing «✅ تمام شد» to the caller — the provisioning job, which
     * closes a new service's delivery itself.
     */
    public static function send(Nutgram $bot, int|string $chatId, Account $account, bool $wayBack = true): bool
    {
        $mode = self::mode($account);
        // The bot-hosted link when the shop turned it on (BotSubscription), else the panel's own.
        $subUrl = BotSubscription::deliveredUrl($account);
        $hasSub = $subUrl && str_starts_with((string) $subUrl, 'http');
        $allConfigs = array_values(array_filter($account->configs ?? []));
        // A username + password service (MikroTik, IBSng) has no link to scan: it gets its own message,
        // whatever the delivery mode — a «فقط لینک اشتراک» shop has no link for such a service to send.
        $configs = LoginCredential::links($allConfigs);

        $sent = false;

        if (($login = LoginCredential::in($allConfigs)) !== null) {
            $sent = self::credentials($bot, (string) $account->tenant_id, $chatId, $account, $login) || $sent;
        }

        // The account carries its tenant, so the delivery can draw on that tenant's send budget
        // without the caller having to thread a bucket through.
        $bucket = (string) $account->tenant_id;

        // The install buttons ride on the subscription message only. They hand a *subscription* URL
        // to the client app, so pinning them to the one message that carries it keeps the button
        // and the thing it installs from ever drifting apart.
        $install = ClientApps::buttons($account);
        // WGPanel's own mobile page rides with the link when the link is sent, and with the .conf's QR
        // when it is not («فقط کانفیگ») — once either way, never both.
        $page = WgSubscriptionPage::button($account);
        $pageOnSub = $page !== null && $hasSub && $mode !== 'configs';
        if ($page !== null) {
            $install = [$page, ...$install];
        }
        // «📚 کانال آموزش» — the shop's tutorial channel, on every message below that hands the
        // customer their service (TutorialButton). Null when the shop has it off or set no link.
        $tutorial = TutorialButton::button($account->tenant);
        // «🧭 راهنمای اتصال» rides with the link, after the app buttons: which app for which device,
        // the steps, and the copy-paste fallback when an import does not take (ConnectGuideScreen).
        if ($hasSub && $account->exists) {
            $install = [...$install, InlineKeyboardButton::make('🧭 راهنمای اتصال', callback_data: "cguide:{$account->id}")];
        }

        // `$sent` is «Telegram accepted something», not «we tried». It used to be the second, set
        // beside each call whatever the call answered — so a delivery to a customer who had blocked
        // the bot, or one the rate gate gave up on, reported exactly as a successful one. That is
        // the ordinary way a config fails to arrive: an exception is the rare way. The caller can
        // only tell the shop what it is told here.
        if (($mode === 'sublink' || $mode === 'both') && $hasSub) {
            $sent = self::qr($bot, $bucket, $chatId, (string) $subUrl, '🔗 لینک اشتراک (Subscription)', $install, $tutorial) || $sent;
        }

        // Always fall back to configs if there is no usable sub link.
        if ($mode === 'configs' || $mode === 'both' || ! $hasSub) {
            $total = count($configs);

            if ($total === 1) {
                $sent = self::qr($bot, $bucket, $chatId, $configs[0], '🔧 کانفیگ', tutorial: $tutorial) || $sent;
            } elseif ($total > 1) {
                // A list to choose from, not a pile to scroll through.
                //
                // Every config used to arrive as its own QR photo, so a panel offering eight
                // inbounds delivered eight photo messages in a row and buried the menu the customer
                // came from. Worse, the photos are indistinguishable at a glance: the customer is
                // told «کانفیگ ۳ از ۸» and has no idea which of those is the one on the CDN they
                // need. The names are in the links the whole time — the fragment after «#» is what
                // the panel's admin called that inbound — so the picker can say «CDN XHTTP» and let
                // them tap the one they want.
                $sent = self::picker($bot, $bucket, $chatId, $account, $configs, $tutorial) || $sent;
            }
        }

        // The protocols that have no URI at all — OpenVPN, WireGuard, AmneziaWG, GRE, SSH and the
        // five dial-in VPNs — arrive as FILES, and only from a panel that has any (see
        // PanelAdapter::configFiles; every URI-only panel inherits an empty list). They ride with
        // the configs rather than with the sub link: a customer who asked for configs is the one
        // who needs the .ovpn, and a subscription link already carries these accounts by itself.
        if ($mode === 'configs' || $mode === 'both' || ! $hasSub) {
            $sent = self::files($bot, $bucket, $chatId, $account, pageButton: $pageOnSub ? null : $page, tutorial: $tutorial) || $sent;
        } elseif (self::carriesWireguard($account)) {
            // …except WireGuard, which rides in EVERY mode. «A subscription link already carries
            // these accounts» is true for the apps that read one, and the official WireGuard app is
            // not one of them: it imports a `.conf` and nothing else. A shop on «فقط لینک اشتراک»
            // was handing a WireGuard customer the one thing their app cannot open.
            $sent = self::files($bot, $bucket, $chatId, $account, only: 'wireguard', tutorial: $tutorial) || $sent;
        }

        // A pool-sold item's own file (a .ovpn, a .conf, a credentials sheet the seller attached to
        // the stock row). Not gated by the delivery mode: a product has no subscription link for
        // the mode to prefer, and the file IS the product as often as the text is.
        $sent = self::attachment($bot, $bucket, $chatId, $account, $tutorial) || $sent;

        // …and the other way round: a panel can legitimately hand back no per-config URIs (a
        // PasarGuard/Marzban panel generates them per HOST, so a panel with none returns an empty
        // list). In `configs` mode that used to deliver literally nothing to a paying customer and
        // tell them to contact support, while a perfectly good subscription link sat unused.
        if (! $sent && $hasSub) {
            $sent = self::qr($bot, $bucket, $chatId, (string) $subUrl, '🔗 لینک اشتراک (Subscription)', $install, $tutorial) || $sent;
        }

        if (! $sent) {
            $sent = TelegramSender::send($bucket, fn () => $bot->sendMessage(
                text: '✅ سرویس شما فعال شد. لینکی برای نمایش موجود نیست؛ با پشتیبانی تماس بگیرید.',
                chat_id: $chatId,
            ))[0] === 'sent';
        }

        if ($wayBack) {
            self::wayBack($bot, $bucket, $chatId, $account);
        }

        return $sent;
    }

    /**
     * Send each downloadable profile as a Telegram document.
     *
     * A document, not a QR and not a code block, because that is the only form these are usable
     * in: the customer taps the `.ovpn` or `.conf` and their client app imports it. A QR of a
     * 1.6KB OpenVPN profile with an embedded certificate is unreadable, and the same text pasted
     * into a message is something they would have to save by hand into a correctly-named file.
     *
     * Best-effort and non-fatal: the panel read happens here rather than at provisioning time, so
     * a panel that has gone away must not turn a delivery into an exception — the customer still
     * gets their URI configs and their subscription link.
     */
    /**
     * Just the WireGuard profiles, freshly read — for after a link change.
     *
     * A rotation on PasarGuard mints a NEW WireGuard keypair, so the `.conf` the customer imported is
     * dead the moment it succeeds. Sending the new one at once, rather than leaving it behind a
     * «دریافت لینک جدید» tap, is the difference between a working tunnel and a support ticket from
     * somebody whose VPN stopped for no reason they can see.
     */
    public static function wireguardFiles(Nutgram $bot, int|string $chatId, Account $account): bool
    {
        return self::carriesWireguard($account)
            && self::files($bot, (string) $account->tenant_id, $chatId, $account, only: 'wireguard', pageButton: WgSubscriptionPage::button($account), tutorial: TutorialButton::button($account->tenant));
    }

    /**
     * Is this a WireGuard service, as far as the bot already knows without asking the panel?
     *
     * Asked before the panel, because «فقط لینک اشتراک» used to cost a delivery NO panel request at
     * all, and fetching profiles for every service would have made every PasarGuard delivery — the
     * «دریافت لینک» tap, on the webhook — wait on the panel, up to two 15-second timeouts when it is
     * slow or down. A WireGuard service says so locally: its configs carry the panel's
     * `wireguard://` link, or it was built on a location whose protocol is WireGuard.
     */
    private static function carriesWireguard(Account $account): bool
    {
        foreach ((array) ($account->configs ?? []) as $config) {
            if (is_string($config) && str_starts_with(strtolower(ltrim($config)), 'wireguard://')) {
                return true;
            }
        }

        return strtolower((string) ($account->location?->protocol ?? '')) === 'wireguard';
    }

    /** @param  string|null  $only  one protocol's files, or all of them */
    private static function files(Nutgram $bot, string $bucket, int|string $chatId, Account $account, ?string $only = null, ?InlineKeyboardButton $pageButton = null, ?InlineKeyboardButton $tutorial = null): bool
    {
        if (! $account->panel) {
            return false;
        }

        try {
            $files = app(PanelAdapterFactory::class)->make($account->panel)->configFiles((string) $account->external_id);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        $sent = false;

        foreach ($files as $file) {
            if (! $file instanceof ConfigFile || $file->contents === '' || ($only !== null && $file->protocol !== $only)) {
                continue;
            }

            // The shop's own filename and caption, when it set any (ConfigFileTemplate).
            $file = ConfigFileTemplate::apply($file, $account);

            TelegramSender::send($bucket, function () use ($bot, $chatId, $file, $tutorial) {
                $stream = fopen('php://temp', 'r+');
                fwrite($stream, $file->contents);
                rewind($stream);

                return $bot->sendDocument(
                    document: InputFile::make($stream, $file->filename),
                    chat_id: $chatId,
                    caption: '📄 '.$file->label,
                    // The file is the service here, so it carries the tutorial; its QR twin below does not.
                    reply_markup: self::keyboard([], $tutorial),
                );
            });

            // The same profile as a QR, for the panels that ask for one: the WireGuard app's
            // «Create from QR code» imports it on a phone that never sees the file.
            if ($file->qr) {
                try {
                    $png = QrService::png($file->contents);
                    TelegramSender::send($bucket, function () use ($bot, $chatId, $file, $png, $pageButton) {
                        $stream = fopen('php://temp', 'r+');
                        fwrite($stream, $png);
                        rewind($stream);

                        return $bot->sendPhoto(
                            photo: InputFile::make($stream, 'wireguard-qr.png'),
                            chat_id: $chatId,
                            caption: '🔳 QR — '.$file->label,
                            reply_markup: $pageButton ? InlineKeyboardMarkup::make()->addRow($pageButton) : null,
                        );
                    });
                } catch (Throwable $e) {
                    report($e);   // the file above already carries the config
                }
            }

            $sent = true;
        }

        return $sent;
    }

    /**
     * The file the seller attached to the stock item this service was sold from, by the file_id
     * Telegram gave the bot when the seller uploaded it — nothing is stored on disk and nothing is
     * re-downloaded. Public because the product card's «📎 دریافت فایل» and a replacement re-send
     * the same thing the same way.
     */
    public static function attachment(Nutgram $bot, string $bucket, int|string $chatId, Account $account, ?InlineKeyboardButton $tutorial = null): bool
    {
        $fileId = trim((string) ($account->meta['file_id'] ?? ''));
        if ($fileId === '') {
            return false;
        }

        $name = trim((string) ($account->meta['file_name'] ?? ''));

        TelegramSender::send($bucket, fn () => $bot->sendDocument(
            document: $fileId,
            chat_id: $chatId,
            caption: '📎 '.($name !== '' ? $name : 'فایل سرویس'),
            reply_markup: self::keyboard([], $tutorial),
        ));

        return true;
    }

    /**
     * The last message of a delivery: how to get back to the menu.
     *
     * A config arrives as two or three messages, each with a QR image, and they push the menu the
     * customer came from off the top of the screen. The inline keyboard is attached to that message,
     * so «where do I go now» is answered by scrolling up — which on a phone, after three photos, is
     * far enough that people simply stop and message support instead.
     *
     * So every delivery ends by saying it, with a button for the tap and the command for the people
     * who have learned to type it. One extra message per delivery, at the one moment the customer is
     * definitely reading.
     */
    public static function wayBack(Nutgram $bot, string $bucket, int|string $chatId, ?Account $account = null): void
    {
        // The service's own screen beside the menu: most people who asked for their link again were
        // in the middle of something on that service (a renewal, the connection guide), and the menu
        // alone sent them three taps back to it. Only for the service's owner — a gift's link can go
        // to the buyer, whose tap on someone else's service would be refused.
        $kb = InlineKeyboardMarkup::make();
        if ($account !== null && (string) ($account->botUser?->telegram_id ?? '') === (string) $chatId) {
            $kb->addRow(
                InlineKeyboardButton::make('📦 صفحهٔ این سرویس', callback_data: "svc:{$account->id}"),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main'),
            );
        } else {
            $kb->addRow(InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:main'));
        }

        TelegramSender::send($bucket, fn () => $bot->sendMessage(
            text: "✅ تمام شد.\nبرای ادامه، یکی از دکمه‌های زیر را بزنید یا دستور /start را بفرستید.",
            chat_id: $chatId,
            reply_markup: $kb,
        ));
    }

    /**
     * Two per row: with four apps enabled that is two rows instead of four, under a message the
     * shop sends for every config it ever delivers. Telegram wraps a long label itself.
     *
     * The tutorial button, when the shop has one, is the LAST row and alone on it: it is about the
     * shop, not this link, and a full-width row keeps its label whole whatever the seller wrote.
     *
     * @param  list<InlineKeyboardButton>  $buttons
     */
    private static function keyboard(array $buttons, ?InlineKeyboardButton $tutorial = null): ?InlineKeyboardMarkup
    {
        if ($buttons === [] && $tutorial === null) {
            return null;
        }

        $kb = InlineKeyboardMarkup::make();
        foreach (array_chunk($buttons, 2) as $row) {
            $kb->addRow(...$row);
        }
        if ($tutorial !== null) {
            $kb->addRow($tutorial);
        }

        return $kb;
    }

    /**
     * One message listing every config by name, each with its own «دریافت» button.
     *
     * @param  list<string>  $configs
     */
    private static function picker(Nutgram $bot, string $bucket, int|string $chatId, Account $account, array $configs, ?InlineKeyboardButton $tutorial = null): bool
    {
        $kb = InlineKeyboardMarkup::make();
        $lines = ['🔧 کانفیگ‌های سرویس شما', Ui::RULE, ''];

        foreach ($configs as $i => $config) {
            $label = self::label($config, $i);
            $lines[] = '• '.$label;
            $kb->addRow(InlineKeyboardButton::make('📥 '.Ui::clip($label, 40), callback_data: "svccfg:{$account->id}:{$i}"));
        }

        $lines[] = '';
        $lines[] = 'یکی را انتخاب کنید تا لینک و QR آن فرستاده شود.';

        // …or all of them at once, as one copyable block — for the customer pasting eight configs
        // into a client that takes a list, eight taps and eight QR photos is the wrong shape.
        $kb->addRow(InlineKeyboardButton::make('📋 کپی همه کانفیگ‌ها', callback_data: "svccopy:{$account->id}"));
        if ($tutorial !== null) {
            $kb->addRow($tutorial);
        }

        return TelegramSender::send($bucket, fn () => $bot->sendMessage(
            text: implode("\n", $lines),
            chat_id: $chatId,
            reply_markup: $kb,
        ))[0] === 'sent';
    }

    /**
     * What the panel's admin called this inbound — the «#» fragment of the link.
     *
     * Every v2ray-family URI carries its display name there, percent-encoded, which is why the
     * customer's own app shows «CDN XHTTP» rather than a hash. Falling back to a number keeps a
     * nameless link selectable rather than blank.
     */
    public static function label(string $config, int $index): string
    {
        // SubscriptionLinks::remark also reads a vmess link's `ps`, which is where vmess keeps its
        // name — a vmess service used to list as «کانفیگ ۱، کانفیگ ۲…».
        $name = SubscriptionLinks::remark($config);

        return $name !== '' ? Ui::label($name, 60) : 'کانفیگ '.($index + 1);
    }

    /** Rows of per-link buttons on one page of the subscription picker. */
    public const SUB_PAGE = 20;

    /**
     * One page of «🔗 همهٔ لینک‌های ساب»: every link read from the service's subscription, by name.
     *
     * Paged where the stored-config picker is not, because a subscription is whatever the panel puts
     * in it — a shop with forty inbounds hands out forty links — and Telegram refuses a keyboard of
     * more than a hundred buttons outright, which would turn the busiest services into the ones that
     * show nothing.
     *
     * @param  list<string>  $links
     * @return array{0:string, 1:InlineKeyboardMarkup}
     */
    public static function subPickerView(Account $account, array $links, int $page): array
    {
        $total = count($links);
        $pages = max(1, (int) ceil($total / self::SUB_PAGE));
        $page = min(max(0, $page), $pages - 1);
        $offset = $page * self::SUB_PAGE;

        $kb = InlineKeyboardMarkup::make();
        $lines = ['🔗 همهٔ لینک‌های اشتراک «'.Ui::accountName($account).'»', Ui::RULE, ''];

        foreach (array_slice($links, $offset, self::SUB_PAGE, true) as $i => $link) {
            $label = self::label($link, $i);
            $lines[] = Num::persian((string) ($i + 1)).'. '.$label;
            // One tap copies it, the way the customer actually uses a link: into their app. Telegram
            // caps a copy button at 256 characters, and a long vmess is past that — that one keeps
            // the old button, which sends the link and its QR as a message. The QR stays beside every
            // copy button too: a link scanned onto another device is still how some customers connect.
            $send = InlineKeyboardButton::make('🔳 QR', callback_data: "svcsubc:{$account->id}:{$i}");
            // Half a row each: past ~18 characters the copy label is cut by the phone anyway.
            $copy = CopyButton::for('📋 '.Ui::clip($label, 18), $link);
            $copy !== null
                ? $kb->addRow($copy, $send)
                : $kb->addRow(InlineKeyboardButton::make('📥 '.Ui::clip($label, 40), callback_data: "svcsubc:{$account->id}:{$i}"));
        }

        $lines[] = '';
        $lines[] = Num::persian((string) $total).' لینک'
            .($pages > 1 ? ' — صفحهٔ '.Num::persian((string) ($page + 1)).' از '.Num::persian((string) $pages) : '')
            .'. روی 📋 بزنید تا لینک کپی شود؛ 🔳 QR آن را می‌فرستد.';

        if ($pages > 1) {
            $nav = [];
            if ($page > 0) {
                $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: "svcsubp:{$account->id}:".($page - 1));
            }
            if ($page < $pages - 1) {
                $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: "svcsubp:{$account->id}:".($page + 1));
            }
            $kb->addRow(...$nav);
        }

        $kb->addRow(InlineKeyboardButton::make('📋 کپی همه', callback_data: "svcsubcp:{$account->id}"));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "svc:{$account->id}"));

        return [implode("\n", $lines), $kb];
    }

    /** Send one link from the subscription picker, as a QR with its copyable text. */
    public static function sendLink(Nutgram $bot, int|string $chatId, Account $account, string $link, int $index): bool
    {
        return self::qr($bot, (string) $account->tenant_id, $chatId, $link, '🔧 '.self::label($link, $index), tutorial: TutorialButton::button($account->tenant));
    }

    /**
     * Telegram's limit, in the units Telegram counts: UTF-16 code units of the text AFTER the HTML has
     * been parsed (tags gone, entities one character each). Kept a little under the real 4096 so a
     * client that counts slightly differently never sees an edge case.
     */
    public const MESSAGE_BUDGET = 4000;

    /**
     * Every link as tap-to-copy `<pre>` blocks, split so no message passes Telegram's limit.
     *
     * Pure, so the split is tested without a bot: each returned string is a complete HTML message.
     * Links are never broken across messages unless one link alone is longer than a message — a
     * vmess with a huge JSON payload — and then that one is cut, because a cut link the customer can
     * still reassemble beats a send Telegram refuses.
     *
     * @param  list<string>  $links
     * @return list<string>
     */
    public static function copyAllMessages(array $links, string $title): array
    {
        $links = array_values(array_filter(array_map('trim', $links), fn ($l) => $l !== ''));
        if ($links === []) {
            return [];
        }

        // Room for the title line and a «(۱۲ از ۱۲)» counter on every part.
        $room = self::MESSAGE_BUDGET - self::utf16($title) - 16;

        $chunks = [];
        $done = [];   // per chunk: how many links are complete once it has been sent
        $current = [];
        $size = 0;

        foreach ($links as $n => $link) {
            foreach (self::cut($link, $room) as $piece) {
                $len = self::utf16($piece) + 1; // + the newline that joins it
                if ($current !== [] && $size + $len > $room) {
                    $chunks[] = $current;
                    $done[] = $n;   // links before this one are complete
                    $current = [];
                    $size = 0;
                }
                $current[] = $piece;
                $size += $len;
            }
        }
        $chunks[] = $current;
        $done[] = count($links);

        // A cap on the parts. Each one is a sendMessage made while the customer's tap waits, and a
        // 500-link subscription is ~50 of them: Telegram throttles one chat long before that, the
        // retries hold a web worker for a minute, and nobody pastes fifty messages into a client
        // anyway. What did not fit is SAID, on the last part — the footer is under the ~96 units
        // MESSAGE_BUDGET keeps in hand below Telegram's 4096.
        $footer = '';
        if (count($chunks) > self::MAX_COPY_PARTS) {
            $chunks = array_slice($chunks, 0, self::MAX_COPY_PARTS);
            $left = count($links) - $done[self::MAX_COPY_PARTS - 1];
            $footer = "\n⚠️ ".Num::persian((string) $left).' کانفیگ دیگر جا نشد؛ آن‌ها را یکی‌یکی از فهرست بگیرید.';
        }

        $count = count($chunks);

        return array_map(function (array $chunk, int $i) use ($title, $count, $footer): string {
            $head = $count > 1 ? $title.' ('.Num::persian((string) ($i + 1)).' از '.Num::persian((string) $count).')' : $title;

            return '<b>'.e($head)."</b>\n<pre>".htmlspecialchars(implode("\n", $chunk), ENT_QUOTES).'</pre>'
                .($i === $count - 1 ? e($footer) : '');
        }, $chunks, array_keys($chunks));
    }

    /** How many parts the copy is ever sent as. See copyAllMessages(). */
    public const MAX_COPY_PARTS = 10;

    /**
     * Send copyAllMessages() — one message, or as many as the links need.
     *
     * @param  list<string>  $links
     */
    public static function copyAll(Nutgram $bot, int|string $chatId, Account $account, array $links): bool
    {
        $bucket = (string) $account->tenant_id;
        $links = LoginCredential::texts($links, ConnectAddress::forAccount($account));
        $title = '📋 همهٔ کانفیگ‌های «'.Ui::accountName($account).'» — '.Num::persian((string) count($links)).' عدد';
        $sent = false;

        foreach (self::copyAllMessages($links, $title) as $html) {
            $sent = TelegramSender::send($bucket, fn () => $bot->sendMessage(
                text: $html,
                chat_id: $chatId,
                parse_mode: 'HTML',
            ))[0] === 'sent' || $sent;
        }

        return $sent;
    }

    /** Length as Telegram counts it: UTF-16 code units. An emoji is two, a Persian letter one. */
    public static function utf16(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * One link, in pieces no longer than $room UTF-16 units — almost always the link itself, whole.
     *
     * @return list<string>
     */
    private static function cut(string $link, int $room): array
    {
        if (self::utf16($link) <= $room) {
            return [$link];
        }

        $pieces = [];
        $piece = '';
        $size = 0;
        foreach (mb_str_split($link) as $char) {
            $len = strlen($char) === 4 ? 2 : 1; // a 4-byte UTF-8 character is a surrogate pair
            if ($size + $len > $room) {
                $pieces[] = $piece;
                $piece = '';
                $size = 0;
            }
            $piece .= $char;
            $size += $len;
        }
        $pieces[] = $piece;

        return $pieces;
    }

    /**
     * «🔐 اطلاعات اتصال» — a username and password service, as a message of its own.
     *
     * Not a QR: there is nothing to scan. The two values sit in <code> blocks (tap to copy anywhere) and
     * each gets a copy button, so a customer pastes them into the VPN client's two fields without
     * retyping a random password. Used by the delivery, the «دریافت لینک و QR» resend and the picker.
     *
     * @param  array{username:string,password:string}  $login
     */
    public static function credentials(Nutgram $bot, string $bucket, int|string $chatId, Account $account, array $login): bool
    {
        $lines = ['🔐 <b>اطلاعات اتصال سرویس</b>', ''];
        $lines[] = '🌿 سرویس: '.e(Ui::accountName($account));
        if ($account->panel?->name) {
            $lines[] = '🇺🇳 لوکیشن: '.e((string) ($account->location?->name ?: $account->panel->name));
        }
        $lines[] = '';
        $address = ConnectAddress::forAccount($account);
        if ($address !== null) {
            $lines[] = '🌐 آدرس سرور: <code>'.htmlspecialchars($address, ENT_QUOTES).'</code>';
        }
        $lines[] = '👤 نام کاربری: <code>'.htmlspecialchars($login['username'], ENT_QUOTES).'</code>';
        $lines[] = '🔑 رمز عبور: <code>'.htmlspecialchars($login['password'], ENT_QUOTES).'</code>';
        $lines[] = '';
        $lines[] = $address !== null
            ? 'این سه مورد را در برنامهٔ VPN خود (سرور، نام کاربری و رمز) وارد کنید.'
            : 'این دو را در برنامهٔ VPN خود (بخش نام کاربری و رمز) وارد کنید.';

        $kb = InlineKeyboardMarkup::make();
        if ($address !== null && ($copy = CopyButton::for('📋 کپی آدرس', $address)) !== null) {
            $kb->addRow($copy);
        }
        $kb->addRow(...array_values(array_filter([
            CopyButton::for('📋 کپی نام کاربری', $login['username']),
            CopyButton::for('📋 کپی رمز عبور', $login['password']),
        ])));
        if (($tutorial = TutorialButton::button($account->tenant)) !== null) {
            $kb->addRow($tutorial);
        }

        return TelegramSender::send($bucket, fn () => $bot->sendMessage(
            text: implode("\n", $lines),
            chat_id: $chatId,
            parse_mode: 'HTML',
            reply_markup: $kb,
        ))[0] === 'sent';
    }

    /** Send one chosen config — the other half of picker(). */
    public static function sendOne(Nutgram $bot, int|string $chatId, Account $account, int $index): bool
    {
        $configs = LoginCredential::links(array_values(array_filter($account->configs ?? [])));

        if (! isset($configs[$index])) {
            return false;
        }

        // The config picked from the list is a delivery of its own, so it carries the tutorial too.
        self::qr($bot, (string) $account->tenant_id, $chatId, $configs[$index], '🔧 '.self::label($configs[$index], $index), tutorial: TutorialButton::button($account->tenant));

        return true;
    }

    /**
     * Send one QR photo with a copyable caption (falls back to text if the caption is too long).
     *
     * @param  list<InlineKeyboardButton>  $buttons  one-tap install buttons, attached to whichever
     *                                               message ends up carrying the link itself
     * @param  InlineKeyboardButton|null  $tutorial  the shop's «📚 کانال آموزش» (TutorialButton), same message
     */
    private static function qr(Nutgram $bot, string $bucket, int|string $chatId, string $text, string $title, array $buttons = [], ?InlineKeyboardButton $tutorial = null): bool
    {
        // Blank line between the title and the copyable block so the two don't crowd.
        //
        // The title is ESCAPED, and it is not decoration that it must be: for a per-config send it is
        // `label()`, which is the config's own URI fragment — the remark whoever runs the panel typed
        // on that inbound, rawurldecoded. «آلمان <VIP>» is an ordinary thing for an operator to
        // write, and Telegram REJECTS a message whose HTML it cannot parse — so an unescaped `<`
        // there did not garble the caption, it killed the send outright. That send is the one that
        // hands a paying customer their config, and the failure looked like a provisioning bug on the
        // one panel whose remarks happened to contain a bracket. `$text` was escaped here from the
        // start; the title beside it was not.
        $copyable = '<b>'.e($title)."</b>\n\n<code>".htmlspecialchars($text, ENT_QUOTES).'</code>';
        $kb = self::keyboard($buttons, $tutorial);

        try {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, QrService::png($text));

            // rewind() inside the closure, not once above it. TelegramSender re-invokes this on a
            // 429 or a transient error, and the first attempt leaves the stream at EOF — so the
            // retry uploaded a ZERO-BYTE photo, Telegram refused it as an invalid image, and the
            // config was lost for exactly the customers whose delivery brushed the rate limit.
            $photo = function () use ($stream) {
                rewind($stream);

                return InputFile::make($stream, 'qr.png');
            };

            // Telegram caption limit is 1024 chars — for a long config, caption the QR with
            // just the title and send the copyable config as a follow-up message.
            //
            // Measured as Telegram measures it: UTF-16 units of the text after the HTML is parsed.
            // mb_strlen() of the markup counted a flag emoji (two surrogate pairs) as two where
            // Telegram counts four, so a long link under an emoji-heavy remark passed «≤ 1000» and was
            // REFUSED as a caption over 1024 — the config never arrived.
            if (self::utf16($title) + 2 + self::utf16($text) <= 1000) {
                return TelegramSender::send($bucket, fn () => $bot->sendPhoto(
                    photo: $photo(),
                    chat_id: $chatId,
                    caption: $copyable,
                    parse_mode: 'HTML',
                    reply_markup: $kb,
                ))[0] === 'sent';
            } else {
                TelegramSender::send($bucket, fn () => $bot->sendPhoto(
                    photo: $photo(),
                    chat_id: $chatId,
                    caption: $title,
                ));

                // Buttons go on the follow-up, not the photo: this is the message holding the link,
                // and an install button separated from the link it installs reads as unrelated.
                // The follow-up is the one that carries the config, so IT decides the outcome.
                return TelegramSender::send($bucket, fn () => $bot->sendMessage(
                    text: '<code>'.htmlspecialchars($text, ENT_QUOTES).'</code>',
                    chat_id: $chatId,
                    parse_mode: 'HTML',
                    reply_markup: $kb,
                ))[0] === 'sent';
            }
        } catch (Throwable $e) {
            // QR rendering itself failed (TelegramSender never throws) — deliver the text instead,
            // so the customer still gets something they can paste into their client.
            report($e);

            return TelegramSender::send($bucket, fn () => $bot->sendMessage(
                text: $copyable,
                chat_id: $chatId,
                parse_mode: 'HTML',
                reply_markup: $kb,
            ))[0] === 'sent';
        }
    }
}
