<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\AuditLog;
use App\Models\BotUser;
use App\Support\MessageHtml;
use App\Support\Pager;
use App\Support\PremiumEmoji;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use Throwable;

/**
 * The shop's premium emoji: a named library, and the switch that decides whether they are real.
 *
 * Telegram custom emoji are addressed by a nineteen-digit id. Nobody types one of those into a
 * welcome message twice. So a shop keeps a LIBRARY — `:fire:` means this id with this fallback —
 * and writes shortcodes anywhere the bot speaks: bot texts, plan names, button labels, broadcasts.
 * PremiumEmoji expands them on the way out, for every send, so nothing else in the application has
 * to know the feature exists.
 *
 * ── Nobody is asked to find an emoji id ─────────────────────────────────────────────────────
 *
 * Adding one is: name it, then SEND it. A premium emoji arrives in the message as a `custom_emoji`
 * entity carrying the id and the fallback glyph, so the bot reads both off the message the admin
 * just sent from their own emoji keyboard. Asking for a numeric id would mean explaining where to
 * get one, and the honest answer is «from a bot that extracts them», which is this.
 *
 * ── The switch is earned, not chosen ────────────────────────────────────────────────────────
 *
 * Telegram only lets a bot SEND custom emoji if its owner bought a username on Fragment. Every
 * other bot gets a 400 and the message never arrives — so this cannot be a toggle a hopeful seller
 * flips. Enabling it sends a real message with a real custom emoji in it: Telegram either accepts
 * it, and the shop keeps the setting, or refuses, and the setting goes straight back off with the
 * refusal quoted. Off, every tag still works — it just renders as the fallback glyph, which is what
 * a non-premium viewer would have seen anyway.
 */
class EmojiScreen extends BotScreen
{
    /**
     * The saved emoji, a page at a time, and then every control this screen owns.
     *
     * ── Why this list is paged and the others on this screen are not ────────────────────────
     *
     * It used to draw one row per saved emoji with no cap, which is fine until a shop actually uses
     * the feature. Two buttons per entry — the emoji and its 🗑 — plus six control rows, and a
     * library of forty is a keyboard Telegram will not carry whole. What it drops is the END of the
     * keyboard, which is exactly where «➕ افزودن», «🧪 آزمایش» and every toggle live: the screen
     * turned read-only for the sellers who had used it most, with nothing to say why. Reported as
     * «این دکمه‌ها برای بعضی‌ها ناپدید شده».
     *
     * Pager is what every other list in the bot already does — its own docblock describes this exact
     * failure as the reason it exists — and this screen was the one collection that never adopted it.
     */
    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $tenant = $context->tenant;
        $library = PremiumEmoji::library($tenant);
        $on = PremiumEmoji::enabled($tenant);
        $auto = PremiumEmoji::autoApply($tenant);
        $keep = PremiumEmoji::keepsPosition($tenant);
        $channel = PremiumEmoji::inChannels($tenant);
        $glyphs = PremiumEmoji::glyphMap($library);

        $total = count($library);
        $page = Pager::clamp($page, $total);
        // Keys preserved: the callback data for every row is the entry's NAME, not its position.
        $shown = array_slice($library, Pager::offset($page), Pager::PER_PAGE, preserve_keys: true);

        $kb = InlineKeyboardMarkup::make();
        foreach ($shown as $name => $entry) {
            $covers = PremiumEmoji::glyphsOf($entry);
            // «💰💵👛 :money: · ۳ نشانه» — the count is the whole point of the screen now: an emoji that
            // covers one glyph out of the four the bot actually writes looks broken, and the seller
            // could not see which was which.
            $badge = (($entry['auto'] ?? true) ? '' : '⏸ ').implode('', $covers);
            $kb->addRow(
                InlineKeyboardButton::make("{$badge} :{$name}:", callback_data: "emoji:{$name}"),
                InlineKeyboardButton::make('🗑', callback_data: "emojidelask:{$name}", style: Ui::DESTRUCTIVE),
            );
        }
        // Between the list and the controls, so «بعدی» sits under what it pages and the controls
        // stay together at the bottom where the seller reaches for them.
        Pager::addNav($kb, $total, $page, fn (int $p): string => "emojipage:{$p}");

        $kb->addRow(InlineKeyboardButton::make('➕ افزودن ایموجی پریمیوم', callback_data: 'emojiadd', style: Ui::PRIMARY));
        $kb->addRow(InlineKeyboardButton::make('🔎 استخراج شناسه از یک پیام', callback_data: 'emojiscan'));
        $kb->addRow(InlineKeyboardButton::make(
            $on ? '🟢 نمایش واقعی ایموجی پریمیوم' : '🔴 نمایش واقعی ایموجی پریمیوم',
            callback_data: $on ? 'emojioff' : 'emojitest',
            style: $on ? Ui::CONFIRM : null,
        ));
        // The switch that answers «I saved my emoji and nothing changed».
        $kb->addRow(InlineKeyboardButton::make(
            ($auto ? '🟢' : '🔴').' جایگزینی خودکار ایموجی‌های مشابه',
            callback_data: 'emojiauto',
            style: $auto ? Ui::CONFIRM : null,
        ));
        // The choice Telegram forces: a button's premium emoji is an ICON drawn before the label,
        // so «keep where I typed it» and «show the premium artwork» cannot both hold for an emoji
        // that is not already first.
        $kb->addRow(InlineKeyboardButton::make(
            ($keep ? '🟢' : '🔴').' حفظ جای اموجی در نام دکمه‌ها',
            callback_data: 'emojipos',
            style: $keep ? Ui::CONFIRM : null,
        ));
        // Channels are the one place an owner-Premium bot cannot use them, and the API never says
        // which kind of bot this is — so the seller does. See PremiumEmoji::inChannels().
        $kb->addRow(InlineKeyboardButton::make(
            ($channel ? '🟢' : '🔴').' ایموجی پریمیوم در پست کانال',
            callback_data: 'emojichan',
            style: $channel ? Ui::CONFIRM : null,
        ));
        // Product/category names get an emoji from the keywords saved on each entry.
        $kwOn = PremiumEmoji::keywordAuto($tenant);
        $kb->addRow(InlineKeyboardButton::make(
            ($kwOn ? '🟢' : '🔴').' ایموجی خودکار نام پلن‌ها از کلمات کلیدی',
            callback_data: 'emojikwauto',
            style: $kwOn ? Ui::CONFIRM : null,
        ));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:config'));

        $context->bot->editMessageText(
            text: Ui::screen(
                '✨ ایموجی پریمیوم',
                Ui::field('📚', 'ایموجی‌های ذخیره‌شده', Pager::label($total, $page) ?: (string) $total),
                Ui::field('🔌', 'نمایش واقعی', $on ? '🟢 فعال' : '🔴 غیرفعال (نمایش ایموجی جایگزین)'),
                Ui::field('🔁', 'جایگزینی خودکار', $auto
                    ? '🟢 روشن'.($glyphs !== [] ? ' — '.PremiumEmoji::escape(implode(' ', array_keys($glyphs))) : '')
                    : '🔴 خاموش (فقط جاهایی که <code>:name:</code> نوشته‌اید)'),
                Ui::field('📍', 'جای اموجی در دکمه', $keep
                    ? '🟢 همان‌جا می‌ماند (اموجی عادی نمایش داده می‌شود)'
                    : '🔴 به ابتدای نام می‌رود (نسخهٔ پریمیوم نمایش داده می‌شود)'),
                Ui::field('🔤', 'ایموجی از روی نام پلن', $kwOn
                    ? '🟢 روشن'.(PremiumEmoji::hasKeywords($library) ? '' : ' (هنوز کلمهٔ کلیدی ثبت نشده)')
                    : '🔴 خاموش'),
                Ui::field('📣', 'در پست کانال', $channel
                    ? '🟢 پریمیوم (ربات یوزرنیم Fragment دارد)'
                    : '🔴 ایموجی عادی'),
                '',
                'دو راه برای استفاده هست:',
                '۱) <b>خودکار</b>: هر ایموجی که به‌عنوان «ایموجی جایگزین» ثبت کرده‌اید، هرجای متن‌های ربات '
                    .'باشد به نسخهٔ پریمیومش تبدیل می‌شود — بدون اینکه چیزی را دستی عوض کنید.',
                '۲) <b>با نام</b>: در متن‌ها، نام پلن‌ها یا پیام همگانی بنویسید <code>:name:</code> تا همان‌جا نمایش داده شود.',
                '',
                'ℹ️ طبق قانون تلگرام، ربات فقط وقتی می‌تواند ایموجی پریمیوم بفرستد که یا برایش یوزرنیم از Fragment خریده باشید، '
                    .'یا مالک ربات تلگرام پریمیوم داشته باشد — که در این حالت فقط در پیوی، گروه و سوپرگروه کار می‌کند، <b>نه در کانال</b>. '
                    .'تا وقتی «نمایش واقعی» خاموش است، همه‌جا ایموجی جایگزین (عادی) نشان داده می‌شود و هیچ پیامی خراب نمی‌شود.',
                '📣 در <b>پست کانال</b>، اگر ربات یوزرنیم Fragment ندارد، تلگرام ایموجی پریمیوم متن و آیکن دکمه را نشان نمی‌دهد؛ '
                    .'برای همین ربات آنجا ایموجی عادی را داخل متن دکمه نگه می‌دارد تا دکمه بی‌ایموجی نماند.',
                '',
                '🔘 روی <b>دکمه‌ها</b> هم کار می‌کند: تلگرام برای هر دکمه یک «آیکن» ایموجی پریمیوم می‌پذیرد، '
                    .'و ربات اولین ایموجی متن دکمه را همان‌جا می‌گذارد (مثلاً «🛒 خرید سرویس» با آیکن پریمیوم).',
                'ℹ️ هر دکمه فقط <b>یک</b> آیکن می‌گیرد؛ اگر متن دکمه چند ایموجی داشته باشد، بقیه به‌شکل عادی می‌مانند.',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    public function detail(BotContext $context, string $name): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $entry = PremiumEmoji::library($context->tenant)[$name] ?? null;
        if (! $entry) {
            $context->bot->answerCallbackQuery(text: 'این ایموجی پیدا نشد؛ ممکن است حذف شده باشد.', show_alert: true);

            return;
        }

        $covers = PremiumEmoji::glyphsOf($entry);
        $auto = (bool) ($entry['auto'] ?? true);
        $aliases = array_slice($covers, 1);

        $kb = InlineKeyboardMarkup::make();
        // One row per alias, each with its own 🗑 — a collection, per the admin-UX rules.
        foreach ($aliases as $i => $glyph) {
            $kb->addRow(
                InlineKeyboardButton::make("{$glyph}  →  ".$entry['fallback'], callback_data: "emoji:{$name}"),
                InlineKeyboardButton::make('🗑', callback_data: "emojiglyphdel:{$name}:{$i}", style: Ui::DESTRUCTIVE),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('➕ افزودن نشانهٔ جایگزین', callback_data: "emojiglyphadd:{$name}", style: Ui::PRIMARY));
        // Keywords: words in a product's name that pick THIS emoji. A collection → list + ➕ + 🗑 each.
        $keywords = PremiumEmoji::keywordsOf($entry);
        foreach ($keywords as $i => $word) {
            $kb->addRow(
                InlineKeyboardButton::make('🔤 '.$word, callback_data: "emoji:{$name}"),
                InlineKeyboardButton::make('🗑', callback_data: "emojikwdel:{$name}:{$i}", style: Ui::DESTRUCTIVE),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('➕ افزودن کلمهٔ کلیدی', callback_data: "emojikwadd:{$name}"));
        $kb->addRow(InlineKeyboardButton::make(
            ($auto ? '🟢' : '🔴').' جایگزینی خودکار این ایموجی',
            callback_data: "emojientryauto:{$name}",
            style: $auto ? Ui::CONFIRM : null,
        ));
        $kb->addRow(InlineKeyboardButton::make('🗑 حذف', callback_data: "emojidelask:{$name}", style: Ui::DESTRUCTIVE));
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:emoji'));

        $context->bot->editMessageText(
            text: Ui::screen(
                '✨ '.$entry['fallback'].' :'.$name.':',
                Ui::field('🔤', 'کد کوتاه', '<code>:'.e($name).':</code>'),
                Ui::field('🆔', 'شناسه', '<code>'.e($entry['id']).'</code>'),
                Ui::field('🙂', 'ایموجی اصلی', $entry['fallback']),
                Ui::field('🔁', 'جای این نشانه‌ها می‌نشیند', PremiumEmoji::escape(implode(' ', $covers))),
                Ui::field('⚙️', 'جایگزینی خودکار', $auto ? '🟢 روشن' : '🔴 خاموش — فقط با <code>:'.e($name).':</code>'),
                Ui::field('🔤', 'کلمات کلیدی', $keywords === [] ? 'ندارد' : e(implode('، ', $keywords))),
                '',
                'نمونه در متن: '.PremiumEmoji::tag($entry['id'], $entry['fallback']).' سلام',
                '',
                '🔤 کلمهٔ کلیدی: اگر نام یک پلن یا دسته این کلمه را داشته باشد (فارسی یا انگلیسی، مثلاً «آلمان» یا «germany») و '
                    .'خودش ایموجی نداشته باشد، این ایموجی پریمیوم اول نامش می‌نشیند.',
                '',
                'ℹ️ اگر ربات یک مفهوم را با چند ایموجی می‌نویسد (مثلاً پول: 💰 💵 👛 🪙)، همهٔ آن‌ها را '
                    .'به‌عنوان «نشانهٔ جایگزین» اضافه کنید تا همه‌جا یکسان شود.',
            ),
            reply_markup: $kb,
            parse_mode: 'HTML',
        );
        $context->bot->answerCallbackQuery();
    }

    // ── Adding one ──────────────────────────────────────────────────────────────────────────

    public function askName(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $admin = $context->user();
        $this->ask(
            $context,
            $admin,
            'emojiname',
            "✨ افزودن ایموجی پریمیوم\n━━━━━━━━━━━━━━\n"
                ."یک نام کوتاه انگلیسی برای این ایموجی بفرستید — بعداً با نوشتن «:نام:» در هر متنی از آن استفاده می‌کنید.\n\n"
                .'مثال: fire یا star (فقط حروف انگلیسی، عدد و _)',
            step: 1,
            total: 2,
            edit: true,
        );
    }

    public function saveName(BotContext $context, BotUser $admin, string $name): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $name = mb_strtolower(trim($name));
        if (! preg_match('/^[a-z0-9_]{1,32}$/', $name)) {
            $this->reask($context, $admin, 'emojiname', '❌ نام نامعتبر است. فقط حروف انگلیسی کوچک، عدد و _ (حداکثر ۳۲ نویسه):');

            return;
        }

        $admin->update(['meta' => array_merge($admin->meta ?? [], ['emoji_wizard' => ['name' => $name]])]);
        $this->ask(
            $context,
            $admin,
            'emojicapture',
            "✨ افزودن ایموجی پریمیوم\n━━━━━━━━━━━━━━\n"
                ."حالا خودِ ایموجی پریمیوم را همین‌جا بفرستید (فقط همان ایموجی).\n\n"
                .'از کیبورد ایموجی تلگرام، بخش ایموجی‌های پریمیوم را باز کنید و یکی را بفرستید؛ '
                .'ربات شناسهٔ آن را خودش می‌خواند.',
            step: 2,
            total: 2,
        );
    }

    /**
     * Read the id straight off the message the admin just sent.
     *
     * Takes the Message, not its text, because the id is not in the text: Telegram sends a plain
     * fallback glyph plus a `custom_emoji` entity beside it, and the entity is the whole point.
     */
    public function captureEmoji(BotContext $context, BotUser $admin, string $payload, ?Message $message): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $name = (string) ($admin->meta['emoji_wizard']['name'] ?? '');
        if ($name === '') {
            $context->bot->sendMessage(text: 'مرحله ناقص است؛ دوباره از ابتدا شروع کنید.', reply_markup: $this->backTo('admin:emoji'));

            return;
        }

        $found = self::firstCustomEmoji($message);
        if ($found === null) {
            $this->reask(
                $context,
                $admin,
                'emojicapture',
                "❌ در این پیام ایموجی پریمیوم پیدا نشد.\n"
                    .'یک ایموجی پریمیوم (از بخش پریمیومِ کیبورد ایموجی تلگرام) بفرستید. برای این کار باید اکانت شما Telegram Premium باشد:',
            );

            return;
        }

        [$id, $fallback] = $found;
        $library = PremiumEmoji::library($context->tenant);
        // Re-sending an existing shortcode replaces the ID it points at — that is the point of doing
        // it — but the alias glyphs and the per-entry `auto` flag are separate work the seller did on
        // the detail screen, and a wholesale overwrite silently threw both away.
        $library[$name] = [
            'id' => $id,
            'fallback' => $fallback,
            'glyphs' => array_values((array) ($library[$name]['glyphs'] ?? [])),
            'auto' => (bool) ($library[$name]['auto'] ?? true),
        ];
        PremiumEmoji::save($context->tenant, library: $library);

        $meta = $admin->meta ?? [];
        unset($meta['emoji_wizard']);
        $admin->update(['meta' => $meta]);

        AuditLog::record($context->tenant->id, 'emoji.added', (int) $admin->telegram_id, $context->tenant, ['name' => $name, 'id' => $id]);

        $context->bot->sendMessage(
            text: Ui::screen(
                '✅ ایموجی ذخیره شد',
                Ui::field('🔤', 'کد کوتاه', '<code>:'.e($name).':</code>'),
                Ui::field('🆔', 'شناسه', '<code>'.e($id).'</code>'),
                '',
                'از این پس هرجای ربات بنویسید <code>:'.e($name).':</code> همین ایموجی نمایش داده می‌شود.',
            ),
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('✨ ایموجی‌ها', callback_data: 'admin:emoji'),
            ),
            parse_mode: 'HTML',
        );
    }

    // ── Coverage: the plain glyphs one premium emoji stands in for ───────────────────────────

    /** Ask for another plain glyph this emoji should replace. */
    public function askGlyph(BotContext $context, string $name): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        if (! isset(PremiumEmoji::library($context->tenant)[$name])) {
            $context->bot->answerCallbackQuery(text: 'این ایموجی پیدا نشد.', show_alert: true);

            return;
        }

        $this->ask(
            $context,
            $context->user(),
            "emojiglyph:{$name}",
            Ui::screen(
                '🔁 افزودن نشانهٔ جایگزین',
                'یک یا چند ایموجی <b>عادی</b> بفرستید تا هرجای متن‌های ربات بودند، به این ایموجی پریمیوم تبدیل شوند.',
                '',
                'مثلاً برای پول می‌توانید در یک پیام بفرستید: 💰 💵 👛 🪙',
                '',
                'ℹ️ ایموجی پریمیوم نفرستید؛ اینجا نشانهٔ <b>عادی</b> لازم است.',
            ),
            edit: true,
            parseMode: 'HTML',
        );
    }

    /**
     * Save the glyphs from the admin's message.
     *
     * Several at once on purpose: the case that prompted this is «the bot writes money four different
     * ways», and asking four times for four glyphs is four chances to give up half-way.
     *
     * A glyph another entry already claims is REFUSED rather than stolen. glyphMap keeps the first
     * owner and drops the rest, so a silent steal is what produced «I change one and two change
     * together» — an edit landing on an entry that no longer governs anything.
     */
    public function saveGlyph(BotContext $context, BotUser $admin, string $name, string $text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $library = PremiumEmoji::library($context->tenant);
        if (! isset($library[$name])) {
            $context->bot->sendMessage(text: 'این ایموجی پیدا نشد.', reply_markup: $this->backTo('admin:emoji'));

            return;
        }

        $wanted = self::glyphsIn($text);
        if ($wanted === []) {
            $this->reask($context, $admin, "emojiglyph:{$name}", '❌ در این پیام ایموجی عادی پیدا نشد. یک یا چند ایموجی بفرستید:');

            return;
        }

        $added = [];
        $taken = [];
        foreach ($wanted as $glyph) {
            if ($owner = PremiumEmoji::glyphOwner($library, $glyph, $name)) {
                $taken[] = $glyph.' → :'.$owner.':';

                continue;
            }
            if (in_array($glyph, PremiumEmoji::glyphsOf($library[$name]), true)) {
                continue;   // already covered; not an error, just nothing to do
            }
            $library[$name]['glyphs'][] = $glyph;
            $added[] = $glyph;
        }

        PremiumEmoji::save($context->tenant, library: $library);
        AuditLog::record($context->tenant->id, 'emoji.glyphs_added', (int) $admin->telegram_id, $context->tenant, [
            'name' => $name, 'added' => $added, 'refused' => $taken,
        ]);

        $lines = [];
        if ($added !== []) {
            $lines[] = '✅ اضافه شد: '.PremiumEmoji::escape(implode(' ', $added));
        }
        if ($taken !== []) {
            $lines[] = '⚠️ این نشانه‌ها قبلاً برای ایموجی دیگری ثبت شده‌اند و اضافه نشدند:';
            $lines[] = PremiumEmoji::escape(implode("\n", $taken));
            $lines[] = '';
            $lines[] = 'اگر می‌خواهید به این ایموجی منتقل شوند، ابتدا از آن ایموجی دیگر حذفشان کنید — '
                .'یک نشانه نمی‌تواند هم‌زمان به دو ایموجی وصل باشد.';
        }
        if ($added === [] && $taken === []) {
            $lines[] = 'این نشانه‌ها از قبل برای همین ایموجی ثبت شده بودند.';
        }

        $context->bot->sendMessage(
            text: Ui::screen('🔁 نشانه‌های جایگزین', ...$lines),
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('✨ '.$library[$name]['fallback'].' :'.$name.':', callback_data: "emoji:{$name}"),
            ),
            parse_mode: 'HTML',
        );
    }

    /** Drop one alias. Index-addressed, because the aliases are a list the screen just drew. */
    public function deleteGlyph(BotContext $context, string $name, int $index): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $library = PremiumEmoji::library($context->tenant);
        // Indexed against the SAME list detail() drew its 🗑 buttons from — glyphsOf() de-duplicates
        // (and drops anything with an ASCII byte in it), so the row at position N is not necessarily
        // `glyphs[N]`, and addressing the raw array can delete a different alias than the one tapped.
        $shown = isset($library[$name])
            ? array_slice(PremiumEmoji::glyphsOf($library[$name]), 1)
            : [];

        if (! isset($library[$name], $shown[$index])) {
            $context->bot->answerCallbackQuery(text: 'این نشانه پیدا نشد.', show_alert: true);
            $this->detail($context, $name);

            return;
        }

        $removed = $shown[$index];
        $library[$name]['glyphs'] = array_values(array_filter(
            (array) ($library[$name]['glyphs'] ?? []),
            fn ($glyph) => trim((string) $glyph) !== $removed,
        ));
        PremiumEmoji::save($context->tenant, library: $library);

        $context->bot->answerCallbackQuery(text: $removed.' حذف شد');
        $this->detail($context, $name);
    }

    /**
     * Per-entry auto-apply.
     *
     * The shop-wide switch is «substitute at all»; this is «substitute THIS one». Without it, a single
     * over-eager emoji — one whose glyph the bot happens to print in a screen the seller did not want
     * touched — forced the whole feature off.
     */
    public function toggleEntryAuto(BotContext $context, string $name): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $library = PremiumEmoji::library($context->tenant);
        if (! isset($library[$name])) {
            $context->bot->answerCallbackQuery(text: 'این ایموجی پیدا نشد.', show_alert: true);

            return;
        }

        $library[$name]['auto'] = ! (bool) ($library[$name]['auto'] ?? true);
        PremiumEmoji::save($context->tenant, library: $library);

        $context->bot->answerCallbackQuery(
            text: $library[$name]['auto'] ? 'جایگزینی خودکار روشن شد' : 'خاموش شد؛ فقط با :'.$name.': نمایش داده می‌شود',
        );
        $this->detail($context, $name);
    }

    /**
     * The plain emoji in a message — every one of them, in order, without duplicates.
     *
     * Deliberately not a Unicode-emoji regex: those are long, wrong at the edges, and go stale with
     * every Unicode release. Anything non-ASCII that is not a letter, a digit, whitespace or Persian
     * punctuation is treated as a glyph, which is exactly the set a seller can type here.
     *
     * @return list<string>
     */
    private static function glyphsIn(string $text): array
    {
        $out = [];
        // Grapheme clusters, so a flag or a skin-tone modifier stays one glyph.
        $parts = preg_split('/(\X)/u', trim($text), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($parts as $part) {
            if (preg_match('/[\x00-\x7F]/', $part) || preg_match('/^[\p{L}\p{N}\p{Z}\p{P}]+$/u', $part)) {
                continue;
            }
            if (! in_array($part, $out, true)) {
                $out[] = $part;
            }
        }

        return array_slice($out, 0, 12);
    }

    public function confirmDelete(BotContext $context, string $name): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $entry = PremiumEmoji::library($context->tenant)[$name] ?? null;
        if (! $entry) {
            $context->bot->answerCallbackQuery(text: 'این ایموجی پیدا نشد.', show_alert: true);

            return;
        }

        $context->bot->editMessageText(
            text: "🗑 حذف «:{$name}:»\n━━━━━━━━━━━━━━\n"
                .'هر متنی که از این کد کوتاه استفاده کرده باشد، از این پس همان «:'.$name.':» را عیناً نمایش می‌دهد. مطمئنید؟',
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "emojidel:{$name}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'admin:emoji')),
        );
        $context->bot->answerCallbackQuery();
    }

    public function delete(BotContext $context, string $name): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $library = PremiumEmoji::library($context->tenant);
        if (! isset($library[$name])) {
            $context->bot->answerCallbackQuery(text: 'این ایموجی پیدا نشد.', show_alert: true);

            return;
        }
        unset($library[$name]);
        PremiumEmoji::save($context->tenant, library: $library);
        AuditLog::record($context->tenant->id, 'emoji.removed', (int) $context->bot->userId(), $context->tenant, ['name' => $name]);

        $context->bot->answerCallbackQuery(text: 'حذف شد 🗑');
        $this->index($context);
    }

    // ── Reading ids out of any message ──────────────────────────────────────────────────────

    public function askScan(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $admin = $context->user();
        $this->wizard->arm($admin, 'emojiscan');
        $context->bot->editMessageText(
            text: "🔎 استخراج شناسهٔ ایموجی\n━━━━━━━━━━━━━━\n"
                .'یک پیام حاوی ایموجی پریمیوم بفرستید یا فوروارد کنید تا شناسهٔ همهٔ ایموجی‌های آن را نشان دهم:',
            reply_markup: $this->cancelRow(false),
        );
        $context->bot->answerCallbackQuery();
    }

    public function scan(BotContext $context, BotUser $admin, string $payload, ?Message $message): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }

        $found = self::customEmoji($message);
        if ($found === []) {
            $context->bot->sendMessage(
                text: 'در این پیام ایموجی پریمیومی پیدا نشد.',
                reply_markup: $this->backTo('admin:emoji'),
            );

            return;
        }

        $lines = ['🔎 ایموجی‌های پیدا‌شده', Ui::RULE];
        foreach ($found as [$id, $fallback]) {
            $lines[] = $fallback.' → <code>'.e($id).'</code>';
        }
        $lines[] = '';
        $lines[] = 'برای استفادهٔ آسان‌تر، از «➕ افزودن ایموجی پریمیوم» یک نام کوتاه برایشان بسازید.';

        $context->bot->sendMessage(
            text: implode("\n", $lines),
            reply_markup: InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('✨ ایموجی‌ها', callback_data: 'admin:emoji'),
            ),
            parse_mode: 'HTML',
        );
    }

    // ── The capability probe ────────────────────────────────────────────────────────────────

    /**
     * Turn real rendering on, but only if Telegram actually RENDERED it.
     *
     * The setting is flipped BEFORE the test on purpose: the outgoing normalizer reads it, so with
     * it off the probe message would have its own tag stripped and would prove nothing. If Telegram
     * refuses, the flip is undone in the same call and the refusal is quoted back — that message is
     * usually the clearest statement of the rule the shop just ran into.
     *
     * ── Why «it did not throw» was the wrong question ───────────────────────────────────────
     *
     * This used to pass whenever `sendMessage` returned without an exception, and that proves only
     * that Telegram did not answer 400. Telegram ACCEPTS a `<tg-emoji>` tag from a bot with no
     * entitlement — it answers 200 and silently renders the fallback glyph with no entity behind it.
     * So an ineligible shop was marked capable, and both shops looked identical in `branding`.
     *
     * In text that mistake is invisible: the glyph shows, which is what the seller wanted anyway. On
     * BUTTONS it is not. A button holds no entities, so the emoji travels in `icon_custom_emoji_id`,
     * and lifting it there DELETES the glyph from the label (see PremiumEmoji::splitLabel). Telegram
     * then ignores the icon and the button renders with NOTHING where the seller put an emoji —
     * reported as «اضافه کردن اموجی پریمیوم، دکمه‌هاش نیست», with no API error and nothing logged.
     *
     * So the probe now reads its own message back and asks whether a `custom_emoji` entity survived.
     * That is the same entitlement the icon slot needs, tested the only way it can be observed.
     *
     * The fix is HERE and not in the lifting. Removing the lifting was tried and
     * took the premium set away from every eligible shop; it was reverted after one of
     * them reported the loss. An eligible shop must keep lifting — only an ineligible one must stop
     * being told it is eligible.
     */
    public function test(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $library = PremiumEmoji::library($context->tenant);
        if ($library === []) {
            $context->bot->answerCallbackQuery(text: 'اول حداقل یک ایموجی پریمیوم اضافه کنید.', show_alert: true);

            return;
        }

        $entry = reset($library);
        PremiumEmoji::save($context->tenant, enabled: true);

        try {
            $sent = $context->bot->sendMessage(
                text: '🧪 آزمایش ایموجی پریمیوم: '.PremiumEmoji::tag((string) $entry['id'], (string) $entry['fallback']),
                chat_id: (int) $context->user()->telegram_id,
                parse_mode: 'HTML',
            );

            // The question the old probe never asked. A 200 says the tag was accepted, not that it
            // was honoured — so the message is read back, and only an entity that SURVIVED counts.
            if (! MessageHtml::keptCustomEmoji($sent)) {
                PremiumEmoji::save($context->tenant, enabled: false);
                AuditLog::record($context->tenant->id, 'emoji.not_eligible', (int) $context->bot->userId(), $context->tenant);
                $context->bot->answerCallbackQuery(
                    text: 'تلگرام ایموجی را نگه نداشت — این ربات اجازهٔ ایموجی پریمیوم ندارد.',
                    show_alert: true,
                );
                $context->bot->sendMessage(
                    text: Ui::screen('ℹ️ ایموجی پریمیوم روی این ربات کار نمی‌کند',
                        'پیام آزمایشی فرستاده شد و تلگرام آن را پذیرفت، ولی ایموجی را به شکل معمولی نشان داد.',
                        '',
                        'تلگرام ایموجی پریمیوم را فقط برای ربات‌هایی اجازه می‌دهد که:',
                        '• نام کاربری‌شان از Fragment خریداری شده باشد، یا',
                        '• صاحب ربات اشتراک Telegram Premium داشته باشد.',
                        '',
                        '✅ نمایش واقعی خاموش ماند، و این به نفع شماست: با روشن‌بودنش، ایموجی روی'
                            .' دکمه‌ها به‌کلی ناپدید می‌شد. حالا همان ایموجی عادی سر جایش می‌ماند.',
                    ),
                    chat_id: (int) $context->user()->telegram_id,
                );
                $this->index($context);

                return;
            }
        } catch (Throwable $e) {
            PremiumEmoji::save($context->tenant, enabled: false);
            report($e);
            $context->bot->answerCallbackQuery(
                text: "تلگرام این ایموجی را نپذیرفت:\n".mb_substr($e->getMessage(), 0, 150),
                show_alert: true,
            );
            $this->index($context);

            return;
        }

        AuditLog::record($context->tenant->id, 'emoji.enabled', (int) $context->bot->userId(), $context->tenant);
        $context->bot->answerCallbackQuery(text: 'کار کرد ✅ نمایش واقعی روشن شد.');
        $this->index($context);
    }

    /**
     * «جایگزینی خودکار» — the shop's saved emoji applied wherever their glyph already appears.
     *
     * The setting the feature was missing. A seller saves a premium 🔥 whose fallback is 🔥 and
     * expects the bot's own 🔥 to become it; without this they have to go and re-type `:fire:` into
     * every text the bot owns, which for the ~600 built-in messages is not possible at all. So the
     * library doubles as a substitution table, and this is where a shop opts out of that.
     */
    public function toggleAuto(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $next = ! PremiumEmoji::autoApply($context->tenant);
        PremiumEmoji::save($context->tenant, auto: $next);
        AuditLog::record($context->tenant->id, 'emoji.auto', (int) $context->bot->userId(), $context->tenant, ['auto' => $next]);

        $context->bot->answerCallbackQuery(text: $next
            ? 'روشن شد ✅ ایموجی‌های مشابه در متن‌ها پریمیوم می‌شوند.'
            : 'خاموش شد؛ فقط جاهایی که :name: نوشته‌اید.');
        $this->index($context);
    }

    // ── Keywords ────────────────────────────────────────────────────────────────────────────

    /** Ask for ONE keyword for this emoji (one word per prompt; add again for more). */
    public function askKeyword(BotContext $context, string $name): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $library = PremiumEmoji::library($context->tenant);
        if (! isset($library[$name])) {
            $context->bot->answerCallbackQuery(text: 'این ایموجی پیدا نشد.', show_alert: true);

            return;
        }
        if (count(PremiumEmoji::keywordsOf($library[$name])) >= PremiumEmoji::MAX_KEYWORDS) {
            $context->bot->answerCallbackQuery(text: 'حداکثر '.PremiumEmoji::MAX_KEYWORDS.' کلمه برای هر ایموجی. یکی را حذف کنید.', show_alert: true);

            return;
        }

        $this->ask(
            $context,
            $context->user(),
            "emojikw:{$name}",
            Ui::screen(
                '🔤 افزودن کلمهٔ کلیدی',
                'یک کلمه یا عبارت بفرستید؛ هر پلن یا دسته‌ای که نامش شامل آن باشد، این ایموجی را می‌گیرد.',
                '',
                'مثلاً «آلمان» یا «germany». فارسی و انگلیسی فرقی ندارد و بزرگی و کوچکی حروف مهم نیست.',
                'برای کلمهٔ بعدی دوباره «➕ افزودن کلمهٔ کلیدی» را بزنید.',
            ),
            edit: true,
            parseMode: 'HTML',
        );
    }

    public function saveKeyword(BotContext $context, BotUser $admin, string $name, string $text): void
    {
        if (! $this->guards->isAdmin($context->tenant, (int) $admin->telegram_id)) {
            return;
        }
        $library = PremiumEmoji::library($context->tenant);
        if (! isset($library[$name])) {
            $context->bot->sendMessage(text: 'این ایموجی پیدا نشد.', reply_markup: $this->backTo('admin:emoji'));

            return;
        }

        $word = PremiumEmoji::foldKeyword($text);
        if ($word === '' || mb_strlen($word) > PremiumEmoji::MAX_KEYWORD_LENGTH || preg_match('/[<>]/', $word)) {
            $this->reask($context, $admin, "emojikw:{$name}", '❌ کلمه خالی یا بیش از '.PremiumEmoji::MAX_KEYWORD_LENGTH.' حرف است. یک کلمهٔ کوتاه بفرستید:');

            return;
        }
        if ($owner = PremiumEmoji::keywordOwner($library, $word, $name)) {
            $this->reask($context, $admin, "emojikw:{$name}", "⚠️ «{$word}» قبلاً برای :{$owner}: ثبت شده. کلمهٔ دیگری بفرستید:");

            return;
        }

        $words = PremiumEmoji::keywordsOf($library[$name]);
        if (in_array($word, $words, true)) {
            $context->bot->sendMessage(text: 'این کلمه از قبل ثبت شده بود.', reply_markup: $this->kwBack($name));

            return;
        }
        $words[] = $word;
        $library[$name]['keywords'] = $words;
        PremiumEmoji::save($context->tenant, library: $library);
        AuditLog::record($context->tenant->id, 'emoji.keyword_added', (int) $admin->telegram_id, $context->tenant, ['name' => $name, 'keyword' => $word]);

        $context->bot->sendMessage(
            text: Ui::screen('🔤 کلمهٔ کلیدی', '✅ «'.e($word).'» اضافه شد.'),
            reply_markup: $this->kwBack($name),
            parse_mode: 'HTML',
        );
    }

    private function kwBack(string $name): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ کلمهٔ دیگر', callback_data: "emojikwadd:{$name}", style: Ui::PRIMARY))
            ->addRow(InlineKeyboardButton::make('✨ بازگشت به این ایموجی', callback_data: "emoji:{$name}"));
    }

    /** Drop one keyword, addressed by its position in the list detail() just drew. */
    public function deleteKeyword(BotContext $context, string $name, int $index): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $library = PremiumEmoji::library($context->tenant);
        $words = isset($library[$name]) ? PremiumEmoji::keywordsOf($library[$name]) : [];
        if (! isset($words[$index])) {
            $context->bot->answerCallbackQuery(text: 'این کلمه پیدا نشد.', show_alert: true);
            if (isset($library[$name])) {
                $this->detail($context, $name);
            }

            return;
        }

        $removed = $words[$index];
        unset($words[$index]);
        $library[$name]['keywords'] = array_values($words);
        PremiumEmoji::save($context->tenant, library: $library);

        $context->bot->answerCallbackQuery(text: '«'.$removed.'» حذف شد');
        $this->detail($context, $name);
    }

    /** Shop switch: product/category names get an emoji from the saved keywords. */
    public function toggleKeywordAuto(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        $next = ! PremiumEmoji::keywordAuto($context->tenant);
        PremiumEmoji::save($context->tenant, keywordAuto: $next);
        AuditLog::record($context->tenant->id, 'emoji.keyword_auto', (int) $context->bot->userId(), $context->tenant, ['on' => $next]);

        $context->bot->answerCallbackQuery(text: $next
            ? 'روشن شد ✅ نام پلن‌ها و دسته‌ها از روی کلمات کلیدی ایموجی می‌گیرند.'
            : 'خاموش شد.');
        $this->index($context);
    }

    /**
     * «جای اموجی» — the one thing about premium emoji Telegram will not let a shop have both ways.
     *
     * A button label carries no entities; the premium version can only be an `icon_custom_emoji_id`,
     * which every client draws BEFORE the text. So an emoji the seller typed at the END is either
     * moved to the front (and premium) or left where it is (and plain). Both were asked for on the
     * same day, by different shops, so it is a switch rather than a rule.
     */
    public function togglePosition(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $next = ! PremiumEmoji::keepsPosition($context->tenant);
        PremiumEmoji::save($context->tenant, keepPosition: $next);
        AuditLog::record($context->tenant->id, 'emoji.position', (int) $context->bot->userId(), $context->tenant, ['keep' => $next]);

        $context->bot->answerCallbackQuery(text: $next
            ? 'اموجی همان‌جا که نوشته‌اید می‌ماند — ولی روی دکمه‌ها به‌شکل عادی دیده می‌شود.'
            : 'اموجی به ابتدای نام دکمه می‌رود تا نسخهٔ پریمیومش نمایش داده شود.',
            show_alert: true);
        $this->index($context);
    }

    /**
     * «ایموجی پریمیوم در پست کانال» — only the seller knows whether the bot holds a Fragment username,
     * and that is the one thing that decides it. Turning it on for a bot without one costs the channel
     * its button emoji (Telegram drops the icon), so the alert says exactly that.
     */
    public function toggleChannel(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }

        $next = ! PremiumEmoji::inChannels($context->tenant);
        PremiumEmoji::save($context->tenant, channel: $next);
        AuditLog::record($context->tenant->id, 'emoji.channel', (int) $context->bot->userId(), $context->tenant, ['channel' => $next]);

        $context->bot->answerCallbackQuery(text: $next
            ? 'روشن شد. فقط اگر برای ربات یوزرنیم Fragment خریده‌اید روشن بماند؛ وگرنه تلگرام در کانال ایموجی دکمه‌ها را حذف می‌کند.'
            : 'خاموش شد؛ در پست کانال ایموجی عادی (داخل متن دکمه) نمایش داده می‌شود.',
            show_alert: true);
        $this->index($context);
    }

    public function disable(BotContext $context): void
    {
        if (! $this->requireOwner($context, 'settings')) {
            return;
        }
        PremiumEmoji::save($context->tenant, enabled: false);
        AuditLog::record($context->tenant->id, 'emoji.disabled', (int) $context->bot->userId(), $context->tenant);
        $context->bot->answerCallbackQuery(text: 'خاموش شد؛ از این پس ایموجی جایگزین نمایش داده می‌شود.');
        $this->index($context);
    }

    // ── Reading entities ────────────────────────────────────────────────────────────────────

    /** @return array{0:string,1:string}|null [id, fallback glyph] */
    private static function firstCustomEmoji(?Message $message): ?array
    {
        return self::customEmoji($message)[0] ?? null;
    }

    /**
     * Every custom emoji in a message, as [id, fallback].
     *
     * The fallback is sliced out of the text by the entity's own UTF-16 offsets — the same arithmetic
     * MessageHtml does, and for the same reason: an emoji is two UTF-16 code units and Persian text
     * is three bytes a character, so slicing the UTF-8 string by those numbers returns rubbish.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function customEmoji(?Message $message): array
    {
        if (! $message) {
            return [];
        }

        $text = (string) ($message->text ?? $message->caption ?? '');
        $entities = $message->entities ?? $message->caption_entities ?? [];
        if ($text === '' || ! is_array($entities)) {
            return [];
        }

        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $found = [];

        foreach ($entities as $entity) {
            $type = $entity->type ?? null;
            $type = is_object($type) ? ($type->value ?? '') : (string) $type;
            if ($type !== 'custom_emoji') {
                continue;
            }
            $id = preg_replace('/\D+/', '', (string) ($entity->custom_emoji_id ?? ''));
            if ($id === '') {
                continue;
            }
            $glyph = (string) mb_convert_encoding(
                substr($utf16, ((int) $entity->offset) * 2, ((int) $entity->length) * 2),
                'UTF-8',
                'UTF-16LE',
            );
            $found[] = [$id, $glyph !== '' ? mb_substr($glyph, 0, 8) : '⭐'];
        }

        return $found;
    }
}
