<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Support\AdminNav;
use App\Support\CustomGateways;
use App\Support\HelpEntries;
use App\Support\Num;
use App\Support\Pager;
use App\Support\PremiumEmoji;
use App\Support\Ui;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The self-service half of support: an FAQ, and links to the client apps a customer needs.
 *
 * Every ticket that this screen prevents is one a human does not answer, and the two collections here
 * are what most tickets are actually about — «how do I connect» and «where do I get the app».
 *
 * Both are lists with an add button and a per-item delete, per the project's UX rule. An FAQ entry is
 * question-then-answer over two steps rather than one message split on a separator, because an answer
 * containing a colon or a pipe is completely ordinary and would silently lose half of itself.
 *
 * App URLs are validated as URLs. A store link with a typo is worse than no link: the customer
 * follows it, lands nowhere, and opens the ticket this screen existed to prevent.
 *
 * ── Categories and app cards ────────────────────────────────────────────────────────────────
 *
 * A long FAQ is a wall of questions, so questions can be grouped: «🗂 دسته‌بندی سؤال‌ها» is its own
 * collection (list + ➕ + card with name / emoji / colour / order + 🗑), and a question joins one by a
 * picker, never a typed name. A question in no category — every question written before categories
 * existed — is «بدون دسته»; deleting a category moves its questions there rather than deleting them.
 *
 * An app is a card: its name and link, the platform the customer's help groups it under, the
 * colour of its button, and its place in the list.
 *
 * Owner-only: a reseller's sub-bot shows the PARENT's help (HomeScreen and the mini app
 * both read OfferCode::source), so help written on the sub-bot was saved and never shown.
 */
class HelpAdminScreen extends BotScreen
{
    private const STALE = 'این فهرست قدیمی بود و آن مورد دیگر آن‌جا نیست؛ فهرست به‌روز شد.';

    private const SCOPE = 'tickets';

    /** Entries per page of the admin list — two buttons each (✏️, 🗑). */
    public const PER_PAGE = 10;

    /**
     * Every question, then every app, PAGED: two buttons an entry, and a long FAQ with its apps
     * passed Telegram's hundred-button cap — the list was refused whole, so nothing on it could be
     * edited or deleted, and the ➕ above it went with it. The ➕ row heads every page.
     */
    public function index(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        // Every entry by its id, never its position — see Support\HelpEntries. A list written before
        // ids existed gets them here, the first time it is drawn.
        $faqs = HelpEntries::withIds($context->tenant, HelpEntries::FAQS);
        $apps = HelpEntries::withIds($context->tenant, HelpEntries::APPS);
        $categories = HelpEntries::withIds($context->tenant, HelpEntries::CATEGORIES);
        $items = $this->items($faqs, $apps);
        $total = count($items);
        $page = Pager::clamp($page, $total, self::PER_PAGE);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('➕ افزودن سؤال', callback_data: 'hfaqadd'),
                InlineKeyboardButton::make('➕ افزودن اپلیکیشن', callback_data: 'happadd'),
            )
            ->addRow(InlineKeyboardButton::make('🗂 دسته‌بندی سؤال‌ها ('.Num::persian((string) count($categories)).')', callback_data: 'hcats'));
        foreach (array_slice($items, Pager::offset($page, self::PER_PAGE), self::PER_PAGE) as [$kind, $entry]) {
            $kb->addRow(...($kind === HelpEntries::FAQS
                ? [
                    InlineKeyboardButton::make('✏️ '.$this->faqMark($entry, $categories).PremiumEmoji::truncate((string) ($entry['q'] ?? ''), 30), callback_data: "faqedit:{$entry['id']}"),
                    InlineKeyboardButton::make('🗑', callback_data: "faqdelask:{$entry['id']}"),
                ]
                : [
                    // The app's CARD: name and link, platform, button colour, order.
                    InlineKeyboardButton::make('📱 '.($entry['name'] ?? ''), callback_data: "appcard:{$entry['id']}"),
                    InlineKeyboardButton::make('🗑', callback_data: "appdelask:{$entry['id']}"),
                ]));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "hadmpg:{$pg}", self::PER_PAGE);
        $kb->addRow(AdminNav::sectionBack($context->tenant, 'admin:people'));
        $context->bot->editMessageText(
            text: "📚 مدیریت راهنما\n━━━━━━━━━━━━━━\n❓ سؤال‌های متداول: ".count($faqs)
                .($categories !== [] ? ' (در '.count($categories).' دسته)' : '')
                ."\n📱 اپلیکیشن‌ها: ".count($apps)
                .($total > self::PER_PAGE ? "\n📄 ".Pager::label($total, $page, self::PER_PAGE) : ''),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * ➕ سؤال — with categories, the category comes first, as a picker; without any, straight to the
     * question as it always was. The picker is paged like the category list (faqnewpg:{page}).
     */
    public function createFaq(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['help_wizard' => []])]);

        $categories = HelpEntries::withIds($context->tenant, HelpEntries::CATEGORIES);
        if ($categories !== []) {
            $total = count($categories);
            $page = Pager::clamp($page, $total, self::PER_PAGE);
            $kb = InlineKeyboardMarkup::make();
            foreach (array_slice($categories, Pager::offset($page, self::PER_PAGE), self::PER_PAGE) as $category) {
                $kb->addRow(InlineKeyboardButton::make(
                    PremiumEmoji::truncate(HelpEntries::categoryLabel($category), 40),
                    callback_data: "faqnewcat:{$category['id']}",
                    style: HelpEntries::style($category),
                ));
            }
            Pager::addNav($kb, $total, $page, fn (int $pg) => "faqnewpg:{$pg}", self::PER_PAGE);
            $kb->addRow(InlineKeyboardButton::make('📂 بدون دسته', callback_data: 'faqnewcat:'.HelpEntries::NONE))
                ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:help'));

            $context->bot->editMessageText(text: Ui::screen('📝 سؤال متداول', 'این سؤال در کدام دسته باشد؟'), reply_markup: $kb);
            $context->bot->answerCallbackQuery();

            return;
        }

        $this->ask(
            $context, $u->fresh() ?? $u, 'faqq', "📝 سؤال متداول\nمتن سؤال را ارسال کنید:", 1, 2, edit: true);
    }

    /** The category picked for a new question (or ➕ from a category's own card) — then the question. */
    public function createFaqIn(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $categories = HelpEntries::withIds($context->tenant, HelpEntries::CATEGORIES);
        if ($ref !== HelpEntries::NONE && HelpEntries::indexOf($categories, $ref) === null) {
            $context->bot->answerCallbackQuery(text: 'این دسته دیگر وجود ندارد؛ فهرست به‌روز شد.', show_alert: true);
            $this->categories($context);

            return;
        }

        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['help_wizard' => $ref === HelpEntries::NONE ? [] : ['cat' => $ref]])]);
        $this->ask(
            $context, $u->fresh() ?? $u, 'faqq', "📝 سؤال متداول\nمتن سؤال را ارسال کنید:", 1, 2, edit: true);
    }

    public function editFaq(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (($id = $this->locate($context, HelpEntries::FAQS, $ref)) === null) {
            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['help_wizard' => ['edit_ref' => $id]])]);
        $this->ask(
            $context, $u->fresh() ?? $u, 'faqq', "✏️ ویرایش سؤال\nمتن جدید سؤال را ارسال کنید:", 1, 2, edit: true);
    }

    public function editApp(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (($id = $this->locate($context, HelpEntries::APPS, $ref)) === null) {
            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['help_wizard' => ['edit_ref' => $id]])]);
        $this->ask(
            $context, $u->fresh() ?? $u, 'appname', "✏️ ویرایش اپلیکیشن\nنام جدید اپلیکیشن را ارسال کنید:", 1, 2, edit: true);
    }

    public function saveQuestion(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        // A blank question is stored, then drawn into the customer help screen as a button labelled
        // «❓ » with nothing behind it — and its answer becomes unreachable.
        if (trim($text) === '') {
            $this->wizard->arm($admin, 'faqq');
            $context->bot->sendMessage(text: 'متن سؤال خالی است. دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $wiz = $admin->meta['help_wizard'] ?? [];
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => 'faqa',
            // truncate(), not mb_substr(): the text may carry a <tg-emoji> tag, and a cut through its
            // markup leaves half a tag that Telegram prints or refuses.
            'help_wizard' => array_merge($wiz, ['q' => PremiumEmoji::truncate($text, 120)]), // keep edit_ref
        ])]);
        $context->bot->sendMessage(text: "📝 سؤال متداول (۲ از ۲)\nمتن پاسخ را ارسال کنید:", reply_markup: $this->cancelRow(false));
    }

    public function saveAnswer(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $wiz = $admin->meta['help_wizard'] ?? [];
        $q = $wiz['q'] ?? null;
        if (! $q) {
            $context->bot->sendMessage(text: '❌ اطلاعات سؤال ناقص است. لطفاً دوباره از «افزودن سؤال» شروع کنید.', reply_markup: $this->backTo('admin:help'));

            return;
        }
        // The category picked first, when there was one — a question with no `cat` is «بدون دسته».
        $cat = is_string($wiz['cat'] ?? null) ? ['cat' => $wiz['cat']] : [];
        $result = $this->store($context, $admin, HelpEntries::FAQS, ['q' => $q, 'a' => PremiumEmoji::truncate($text, 1500)] + $cat);
        // Clearing only the payload left `awaiting` and the step trail behind. Inert — handleFallback
        // disarms before dispatch — but a finished wizard should leave nothing that reads as live.
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
        $context->bot->sendMessage(
            text: $result['lost'] ? '✅ ذخیره شد — سؤالی که ویرایشش می‌کردید در این فاصله حذف شده بود، پس به‌عنوان سؤال تازه اضافه شد.' : '✅ ذخیره شد.',
            reply_markup: InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:help')),
        );
    }

    public function createApp(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['help_wizard' => []])]);
        $this->ask(
            $context, $u->fresh() ?? $u, 'appname', "📥 افزودن اپلیکیشن\nنام اپلیکیشن را ارسال کنید (برای نمونه: v2rayNG اندروید):", 1, 2, edit: true);
    }

    public function saveAppName(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        if (trim($text) === '') {
            $this->wizard->arm($admin, 'appname');
            $context->bot->sendMessage(text: 'نام اپلیکیشن خالی است. دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $wiz = $admin->meta['help_wizard'] ?? [];
        $admin->update(['meta' => array_merge($admin->meta ?? [], [
            'awaiting' => 'appurl',
            'help_wizard' => array_merge($wiz, ['name' => PremiumEmoji::truncate($text, 40)]), // keep edit_ref
        ])]);
        $context->bot->sendMessage(text: "📥 افزودن اپلیکیشن (۲ از ۲)\nلینک دانلود را ارسال کنید (https://...):", reply_markup: $this->cancelRow(false));
    }

    public function saveAppUrl(BotContext $context, BotUser $admin, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $name = $admin->meta['help_wizard']['name'] ?? null;
        $url = trim($text);
        if (! $name) {
            $context->bot->sendMessage(text: 'خطا رخ داد. دوباره از «افزودن اپ» شروع کنید.');

            return;
        }
        if (! str_starts_with($url, 'http')) {
            $this->wizard->arm($admin, 'appurl');
            $context->bot->sendMessage(text: 'لینک باید با http شروع شود. دوباره بفرستید:', reply_markup: $this->stepKeyboard($admin));

            return;
        }
        $editing = is_string($admin->meta['help_wizard']['edit_ref'] ?? null);
        $result = $this->store($context, $admin, HelpEntries::APPS, ['name' => $name, 'url' => $url]);
        // Clearing only the payload left `awaiting` and the step trail behind. Inert — handleFallback
        // disarms before dispatch — but a finished wizard should leave nothing that reads as live.
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        // A NEW app is saved already, and asked one more thing on the same message: its platform, which
        // is what the customer's help groups it by. A tap, and skippable — the card can set it later.
        $kb = InlineKeyboardMarkup::make();
        if (! $editing && $result['id'] !== null) {
            foreach (array_chunk(array_keys(HelpEntries::PLATFORMS), 3) as $row) {
                $kb->addRow(...array_map(
                    fn (string $p) => InlineKeyboardButton::make(HelpEntries::platformLabel($p), callback_data: "appplatset:{$result['id']}:{$p}"),
                    $row,
                ));
            }
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:help'));

        $context->bot->sendMessage(
            text: ($result['lost'] ? '✅ ذخیره شد — اپلیکیشنی که ویرایشش می‌کردید در این فاصله حذف شده بود، پس به‌عنوان مورد تازه اضافه شد.' : '✅ ذخیره شد.')
                .(! $editing && $result['id'] !== null ? "\n\n📱 این اپ برای کدام پلتفرم است؟ (در راهنمای مشتری بر همین اساس دسته می‌شود)" : ''),
            reply_markup: $kb,
        );
    }

    // ── an app's card ───────────────────────────────────────────────────

    public function appCard(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (($id = $this->locate($context, HelpEntries::APPS, $ref)) === null) {
            return;
        }
        $app = $this->entry($context, HelpEntries::APPS, $id);
        $color = (string) ($app['color'] ?? '');

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✏️ نام و لینک', callback_data: "appedit:{$id}"))
            ->addRow(
                InlineKeyboardButton::make('📱 پلتفرم', callback_data: "appplat:{$id}"),
                InlineKeyboardButton::make('🎨 رنگ دکمه', callback_data: "appcolor:{$id}"),
            )
            ->addRow(
                InlineKeyboardButton::make('⬆️ بالاتر', callback_data: "appmv:{$id}:up"),
                InlineKeyboardButton::make('⬇️ پایین‌تر', callback_data: "appmv:{$id}:down"),
            )
            ->addRow(InlineKeyboardButton::make('🗑 حذف', callback_data: "appdelask:{$id}", style: Ui::DESTRUCTIVE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: $this->listAt($context, HelpEntries::APPS, $id)));

        $context->bot->editMessageText(
            text: Ui::screen('📱 '.($app['name'] ?? ''),
                Ui::field('🔗', 'لینک', (string) ($app['url'] ?? '')),
                Ui::field('💻', 'پلتفرم', HelpEntries::platformLabel(HelpEntries::platformOf($app))),
                Ui::field('🎨', 'رنگ دکمه', CustomGateways::COLORS[$color] ?? CustomGateways::COLORS['']),
                '',
                'در راهنمای مشتری، اپ‌ها بر اساس پلتفرم کنار هم و به همین ترتیب نشان داده می‌شوند.',
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function appPlatforms(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (($id = $this->locate($context, HelpEntries::APPS, $ref)) === null) {
            return;
        }
        $current = HelpEntries::platformOf($this->entry($context, HelpEntries::APPS, $id) ?? []);

        $kb = InlineKeyboardMarkup::make();
        foreach (array_keys(HelpEntries::PLATFORMS) as $platform) {
            $kb->addRow(InlineKeyboardButton::make(
                ($platform === $current ? '✅ ' : '').HelpEntries::platformLabel($platform),
                callback_data: "appplatset:{$id}:{$platform}",
            ));
        }
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "appcard:{$id}"));

        $context->bot->editMessageText(text: Ui::screen('📱 پلتفرم', 'این اپ برای کدام سیستم‌عامل است؟'), reply_markup: $kb);
        $context->bot->answerCallbackQuery();
    }

    public function setAppPlatform(BotContext $context, string $ref, string $platform): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (! isset(HelpEntries::PLATFORMS[$platform])) {
            $context->bot->answerCallbackQuery(text: 'پلتفرم نامعتبر.', show_alert: true);

            return;
        }
        if ($this->change($context, HelpEntries::APPS, $ref, fn (array $app) => ['platform' => $platform] + $app)) {
            $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
            $this->appCard($context, $ref);
        }
    }

    public function appColors(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (($id = $this->locate($context, HelpEntries::APPS, $ref)) === null) {
            return;
        }
        $current = (string) (($this->entry($context, HelpEntries::APPS, $id) ?? [])['color'] ?? '');

        $context->bot->editMessageText(
            text: Ui::screen('🎨 رنگ دکمهٔ دانلود', 'دکمهٔ این اپ در راهنمای مشتری چه رنگی باشد؟'),
            reply_markup: $this->colorKeyboard($current, fn (string $choice) => "appcolset:{$id}:{$choice}", "appcard:{$id}", '🔙 بازگشت'),
        );
        $context->bot->answerCallbackQuery();
    }

    public function setAppColor(BotContext $context, string $ref, string $choice): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (($color = self::color($choice)) === null) {
            $context->bot->answerCallbackQuery(text: 'رنگ نامعتبر.', show_alert: true);

            return;
        }
        if ($this->change($context, HelpEntries::APPS, $ref, fn (array $app) => ['color' => $color] + $app)) {
            $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
            $this->appCard($context, $ref);
        }
    }

    public function moveApp(BotContext $context, string $ref, string $direction): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if ($this->reorder($context, HelpEntries::APPS, $ref, $direction)) {
            $this->appCard($context, $ref);
        }
    }

    // ── FAQ categories ──────────────────────────────────────────────────

    /**
     * The category collection: each one's card, its 🗑, a ➕, and «بدون دسته» — PAGED. Two buttons a
     * category, so past fifty of them the keyboard passed Telegram's hundred-button cap and the whole
     * screen was refused, ➕ included. The ➕ heads every page.
     */
    public function categories(BotContext $context, int $page = 0): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $categories = HelpEntries::withIds($context->tenant, HelpEntries::CATEGORIES);
        $counts = $this->counts($context, $categories);
        $total = count($categories);
        $page = Pager::clamp($page, $total, self::PER_PAGE);

        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ دستهٔ تازه', callback_data: 'hcatadd'));
        foreach (array_slice($categories, Pager::offset($page, self::PER_PAGE), self::PER_PAGE) as $category) {
            $kb->addRow(
                InlineKeyboardButton::make(
                    PremiumEmoji::truncate(HelpEntries::categoryLabel($category), 28).' ('.Num::persian((string) ($counts[$category['id']] ?? 0)).')',
                    callback_data: "hcat:{$category['id']}",
                    style: HelpEntries::style($category),
                ),
                InlineKeyboardButton::make('🗑', callback_data: "hcatdelask:{$category['id']}"),
            );
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "hcatlist:{$pg}", self::PER_PAGE);
        $kb->addRow(InlineKeyboardButton::make('📂 بدون دسته ('.Num::persian((string) ($counts[HelpEntries::NONE] ?? 0)).')', callback_data: 'hcat:'.HelpEntries::NONE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'admin:help'));

        $context->bot->editMessageText(
            text: Ui::screen('🗂 دسته‌بندی سؤال‌ها',
                'مشتری اول دسته‌ها را می‌بیند و بعد سؤال‌های همان دسته را. اگر فقط یک دسته سؤال داشته باشد، سؤال‌ها مستقیم نشان داده می‌شوند.',
                '',
                $categories === [] ? 'هنوز دسته‌ای نساخته‌اید.' : '👇 برای ویرایش، ترتیب یا جابه‌جا کردن سؤال‌ها روی هر دسته بزنید:',
            ).($total > self::PER_PAGE ? "\n📄 ".Pager::label($total, $page, self::PER_PAGE) : ''),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /**
     * One category's card — or «بدون دسته»'s, which has questions but nothing to edit. Its questions
     * are PAGED: a shop with a long FAQ from before categories opens «بدون دسته» to sort it, and the
     * first twenty alone left every later question with no 🔀 to move it by.
     */
    public function categoryCard(BotContext $context, string $ref, int $page = 0): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $categories = HelpEntries::withIds($context->tenant, HelpEntries::CATEGORIES);
        $isNone = $ref === HelpEntries::NONE;
        $i = $isNone ? null : HelpEntries::indexOf($categories, $ref);
        if (! $isNone && $i === null) {
            $context->bot->answerCallbackQuery(text: 'این دسته دیگر وجود ندارد؛ فهرست به‌روز شد.', show_alert: true);
            $this->categories($context);

            return;
        }
        $category = $isNone ? ['name' => 'بدون دسته', 'emoji' => '📂', 'color' => ''] : $categories[$i];

        $kb = InlineKeyboardMarkup::make();
        if (! $isNone) {
            $kb->addRow(
                InlineKeyboardButton::make('✏️ نام', callback_data: "hcatname:{$ref}"),
                InlineKeyboardButton::make('😀 ایموجی', callback_data: "hcatemoji:{$ref}"),
                InlineKeyboardButton::make('🎨 رنگ', callback_data: "hcatcolor:{$ref}"),
            )->addRow(
                InlineKeyboardButton::make('⬆️ بالاتر', callback_data: "hcatmv:{$ref}:up"),
                InlineKeyboardButton::make('⬇️ پایین‌تر', callback_data: "hcatmv:{$ref}:down"),
            );
        }
        $kb->addRow(InlineKeyboardButton::make('➕ سؤال در این دسته', callback_data: "faqnewcat:{$ref}"));

        $questions = array_values(array_filter(
            HelpEntries::withIds($context->tenant, HelpEntries::FAQS),
            fn (array $faq) => HelpEntries::categoryOf($faq, $categories) === ($isNone ? HelpEntries::NONE : $ref),
        ));
        // Each question opens the picker that moves it to another category — no retyping.
        $count = count($questions);
        $page = Pager::clamp($page, $count, self::PER_PAGE);
        foreach (array_slice($questions, Pager::offset($page, self::PER_PAGE), self::PER_PAGE) as $faq) {
            $kb->addRow(InlineKeyboardButton::make('🔀 '.PremiumEmoji::truncate((string) ($faq['q'] ?? ''), 40), callback_data: "faqmv:{$faq['id']}"));
        }
        Pager::addNav($kb, $count, $page, fn (int $pg) => "hcatq:{$ref}:{$pg}", self::PER_PAGE);
        if (! $isNone) {
            $kb->addRow(InlineKeyboardButton::make('🗑 حذف دسته', callback_data: "hcatdelask:{$ref}", style: Ui::DESTRUCTIVE));
        }
        // Back to the page of the list this category sits on.
        $listPage = $i === null ? 0 : intdiv($i, self::PER_PAGE);
        $kb->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: $listPage > 0 ? "hcatlist:{$listPage}" : 'hcats'));

        $color = (string) ($category['color'] ?? '');
        $context->bot->editMessageText(
            text: Ui::screen('🗂 '.HelpEntries::categoryLabel($category),
                $isNone ? 'سؤال‌هایی که در هیچ دسته‌ای نیستند.' : Ui::field('🎨', 'رنگ دکمه', CustomGateways::COLORS[$color] ?? CustomGateways::COLORS['']),
                Ui::field('❓', 'سؤال‌ها', Num::persian((string) $count)),
                '',
                $questions === [] ? 'هنوز سؤالی در این دسته نیست.' : '🔀 برای بردن یک سؤال به دستهٔ دیگر، رویش بزنید.'
                    .($count > self::PER_PAGE ? "\n📄 ".Pager::label($count, $page, self::PER_PAGE) : ''),
            ),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    /** ➕ دستهٔ تازه — step 1 of 3: the name. */
    public function createCategory(BotContext $context): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $u = $context->user();
        $u->update(['meta' => array_merge($u->meta ?? [], ['helpcat_wizard' => []])]);
        $this->ask($context, $u->fresh() ?? $u, 'hcatname', "🗂 دستهٔ تازه\nنام دسته را بفرستید (مثلاً «اتصال و راه‌اندازی»):", 1, 3, edit: true);
    }

    /** ✏️ نام on a category's card. */
    public function askCategoryName(BotContext $context, string $ref): void
    {
        if (($category = $this->category($context, $ref)) !== null) {
            $this->ask($context, $context->user(), "hcatname:{$ref}", "✏️ نام تازهٔ دسته را بفرستید:\n\nالان: ".($category['name'] ?? ''), edit: true);
        }
    }

    /** 😀 ایموجی on a category's card. */
    public function askCategoryEmoji(BotContext $context, string $ref): void
    {
        if (($category = $this->category($context, $ref)) !== null) {
            $this->ask($context, $context->user(), "hcatemoji:{$ref}", "😀 ایموجی دسته را بفرستید — یا - برای بدون ایموجی:\n\nالان: ".(($category['emoji'] ?? '') ?: '—'), edit: true);
        }
    }

    /** The name step — of the create wizard (no payload) or of a card's ✏️ (payload = the category). */
    public function saveCategoryName(BotContext $context, BotUser $admin, string $ref, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $state = $ref === '' ? 'hcatname' : "hcatname:{$ref}";
        if (trim(PremiumEmoji::strip($text)) === '') {
            $this->reask($context, $admin, $state, 'نام دسته خالی است. دوباره بفرستید:');

            return;
        }
        $name = PremiumEmoji::truncate(trim($text), 40);

        if ($ref === '') {
            $admin->update(['meta' => array_merge($admin->meta ?? [], [
                'helpcat_wizard' => array_merge($admin->meta['helpcat_wizard'] ?? [], ['name' => $name]),
            ])]);
            $this->ask($context, $admin->fresh() ?? $admin, 'hcatemoji', "🗂 دستهٔ تازه\nیک ایموجی برای دسته بفرستید (مثلاً 🔌) — یا - برای بدون ایموجی:", 2, 3);

            return;
        }

        $this->finishEdit($context, $admin, $ref, ['name' => $name], '✅ نام دسته عوض شد.');
    }

    /** The emoji step — «-» is «none»; anything longer than a few glyphs is not an emoji. */
    public function saveCategoryEmoji(BotContext $context, BotUser $admin, string $ref, string $text): void
    {
        if (! $this->answeredByOwner($context, $admin, self::SCOPE)) {
            return;
        }
        $state = $ref === '' ? 'hcatemoji' : "hcatemoji:{$ref}";
        $text = trim($text);
        $plain = trim(PremiumEmoji::strip($text));
        if ($plain === '' || mb_strlen($plain) > 8 || preg_match('/[\p{L}\p{N}]/u', $plain)) {
            if ($plain !== '-') {
                $this->reask($context, $admin, $state, 'فقط یک ایموجی بفرستید — یا - برای بدون ایموجی:');

                return;
            }
        }
        $emoji = $plain === '-' ? '' : $text;

        if ($ref === '') {
            $wizard = $admin->meta['helpcat_wizard'] ?? [];
            if (empty($wizard['name'])) {
                $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
                $context->bot->sendMessage(text: '❌ اطلاعات دسته ناقص است. دوباره از «➕ دستهٔ تازه» شروع کنید.', reply_markup: $this->backTo('hcats', '🔙 بازگشت'));

                return;
            }
            $admin->update(['meta' => array_merge($this->wizard->withoutTransient($admin->meta ?? []), [
                'helpcat_wizard' => array_merge($wizard, ['emoji' => $emoji]),
            ])]);
            // Step 3 is a picker: the colour is one of four, and four buttons cannot be mistyped.
            $context->bot->sendMessage(
                text: "🗂 دستهٔ تازه (۳ از ۳)\nدکمهٔ این دسته در راهنمای مشتری چه رنگی باشد؟",
                reply_markup: $this->colorKeyboard('', fn (string $choice) => "hcatnewcol:{$choice}", 'hcats', '❌ لغو'),
            );

            return;
        }

        $this->finishEdit($context, $admin, $ref, ['emoji' => $emoji], '✅ ایموجی دسته عوض شد.');
    }

    /** The create wizard's last step: the colour tapped, the category written. */
    public function createCategoryWithColor(BotContext $context, string $choice): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $admin = $context->user();
        $wizard = $admin->meta['helpcat_wizard'] ?? [];
        if (($color = self::color($choice)) === null || empty($wizard['name'])) {
            $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);
            $context->bot->answerCallbackQuery(text: 'اطلاعات دسته ناقص است؛ دوباره از «➕ دستهٔ تازه» شروع کنید.', show_alert: true);
            $this->categories($context);

            return;
        }

        HelpEntries::mutate($context->tenant, HelpEntries::CATEGORIES, fn (array $list) => [...$list, [
            'name' => (string) $wizard['name'],
            'emoji' => (string) ($wizard['emoji'] ?? ''),
            'color' => $color,
        ]]);
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $context->bot->answerCallbackQuery(text: '✅ دسته ساخته شد.');
        $this->categories($context);
    }

    public function categoryColors(BotContext $context, string $ref): void
    {
        if (($category = $this->category($context, $ref)) === null) {
            return;
        }

        $context->bot->editMessageText(
            text: Ui::screen('🎨 رنگ دسته', 'دکمهٔ «'.HelpEntries::categoryLabel($category).'» در راهنمای مشتری چه رنگی باشد؟'),
            reply_markup: $this->colorKeyboard((string) ($category['color'] ?? ''), fn (string $choice) => "hcatcolset:{$ref}:{$choice}", "hcat:{$ref}", '🔙 بازگشت'),
        );
        $context->bot->answerCallbackQuery();
    }

    public function setCategoryColor(BotContext $context, string $ref, string $choice): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (($color = self::color($choice)) === null) {
            $context->bot->answerCallbackQuery(text: 'رنگ نامعتبر.', show_alert: true);

            return;
        }
        if ($this->change($context, HelpEntries::CATEGORIES, $ref, fn (array $c) => ['color' => $color] + $c)) {
            $context->bot->answerCallbackQuery(text: 'ذخیره شد ✅');
            $this->categoryCard($context, $ref);
        }
    }

    public function moveCategory(BotContext $context, string $ref, string $direction): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if ($this->reorder($context, HelpEntries::CATEGORIES, $ref, $direction)) {
            $this->categoryCard($context, $ref);
        }
    }

    public function confirmDeleteCategory(BotContext $context, string $ref): void
    {
        if (($category = $this->category($context, $ref)) === null) {
            return;
        }
        $count = $this->counts($context, HelpEntries::withIds($context->tenant, HelpEntries::CATEGORIES))[$ref] ?? 0;

        $context->bot->editMessageText(
            text: Ui::screen('🗑 حذف دستهٔ «'.HelpEntries::categoryLabel($category).'»',
                $count > 0
                    ? Num::persian((string) $count).' سؤالِ این دسته حذف نمی‌شوند؛ به «بدون دسته» می‌روند.'
                    : 'این دسته سؤالی ندارد.',
                '',
                'حذف شود؟',
            ),
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "hcatdel:{$ref}", style: Ui::DESTRUCTIVE))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: "hcat:{$ref}")),
        );
        $context->bot->answerCallbackQuery();
    }

    /** The confirmed 🗑: the category goes, its questions stay — as «بدون دسته». */
    public function deleteCategory(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $found = false;
        HelpEntries::mutate($context->tenant, HelpEntries::CATEGORIES, function (array $list) use ($ref, &$found): array {
            $i = HelpEntries::indexOf($list, $ref);
            if ($i !== null) {
                $found = true;
                array_splice($list, $i, 1);
            }

            return $list;
        });
        if ($found) {
            HelpEntries::mutate($context->tenant, HelpEntries::FAQS, fn (array $list) => array_map(function (array $faq) use ($ref): array {
                if (($faq['cat'] ?? null) === $ref) {
                    unset($faq['cat']);
                }

                return $faq;
            }, $list));
        }

        $context->bot->answerCallbackQuery(text: $found ? 'حذف شد 🗑' : self::STALE, show_alert: ! $found);
        $this->categories($context);
    }

    /** 🔀 on a question in a category's card: where should it go? */
    /** Paged like the category list (faqmvpg:{id}:{page}) — one button a category. */
    public function moveFaqPicker(BotContext $context, string $ref, int $page = 0): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (($id = $this->locate($context, HelpEntries::FAQS, $ref)) === null) {
            return;
        }
        $categories = HelpEntries::withIds($context->tenant, HelpEntries::CATEGORIES);
        $faq = $this->entry($context, HelpEntries::FAQS, $id) ?? [];
        $current = HelpEntries::categoryOf($faq, $categories);
        $total = count($categories);
        $page = Pager::clamp($page, $total, self::PER_PAGE);

        $kb = InlineKeyboardMarkup::make();
        foreach (array_slice($categories, Pager::offset($page, self::PER_PAGE), self::PER_PAGE) as $category) {
            $kb->addRow(InlineKeyboardButton::make(
                ($category['id'] === $current ? '✅ ' : '').PremiumEmoji::truncate(HelpEntries::categoryLabel($category), 40),
                callback_data: "faqmvto:{$id}:{$category['id']}",
            ));
        }
        Pager::addNav($kb, $total, $page, fn (int $pg) => "faqmvpg:{$id}:{$pg}", self::PER_PAGE);
        $kb->addRow(InlineKeyboardButton::make(($current === HelpEntries::NONE ? '✅ ' : '').'📂 بدون دسته', callback_data: "faqmvto:{$id}:".HelpEntries::NONE))
            ->addRow(InlineKeyboardButton::make('🔙 بازگشت', callback_data: "hcat:{$current}"));

        $context->bot->editMessageText(
            text: Ui::screen('🔀 انتقال سؤال', PremiumEmoji::truncate((string) ($faq['q'] ?? ''), 120), '', 'به کدام دسته برود؟'),
            reply_markup: $kb,
        );
        $context->bot->answerCallbackQuery();
    }

    public function moveFaq(BotContext $context, string $ref, string $cat): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        $categories = HelpEntries::withIds($context->tenant, HelpEntries::CATEGORIES);
        if ($cat !== HelpEntries::NONE && HelpEntries::indexOf($categories, $cat) === null) {
            $context->bot->answerCallbackQuery(text: 'این دسته دیگر وجود ندارد؛ فهرست به‌روز شد.', show_alert: true);
            $this->categories($context);

            return;
        }
        $moved = $this->change($context, HelpEntries::FAQS, $ref, function (array $faq) use ($cat): array {
            unset($faq['cat']);

            return $cat === HelpEntries::NONE ? $faq : $faq + ['cat' => $cat];
        });
        if ($moved) {
            $context->bot->answerCallbackQuery(text: '✅ منتقل شد.');
            $this->categoryCard($context, $cat);
        }
    }

    // ── delete ──────────────────────────────────────────────────────────

    /**
     * Confirm before dropping a help entry.
     *
     * These two were the last unconfirmed one-tap deletes in a list screen, and the content is a
     * question and answer somebody wrote by hand — there is no panel or order behind it to rebuild it
     * from. The 🗑 in the list opens this; the confirm reads «✅ بله، حذف کن» so the emoji still marks
     * only the opener (see BotUiIntegrityTest::test_collection_deletes_ask_before_destroying).
     */
    public function confirmDeleteFaq(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (($id = $this->locate($context, HelpEntries::FAQS, $ref)) === null) {
            return;
        }
        $faq = $this->entry($context, HelpEntries::FAQS, $id);
        $context->bot->editMessageText(
            text: "🗑 حذف سؤال متداول\n━━━━━━━━━━━━━━\n".PremiumEmoji::truncate((string) ($faq['q'] ?? ''), 120)."\n\nحذف شود؟",
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "faqdel:{$id}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: $this->listAt($context, HelpEntries::FAQS, $id))),
        );
        $context->bot->answerCallbackQuery();
    }

    public function confirmDeleteApp(BotContext $context, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        if (($id = $this->locate($context, HelpEntries::APPS, $ref)) === null) {
            return;
        }
        $app = $this->entry($context, HelpEntries::APPS, $id);
        $context->bot->editMessageText(
            text: "🗑 حذف اپلیکیشن\n━━━━━━━━━━━━━━\n".($app['name'] ?? '')."\n\nحذف شود؟",
            reply_markup: InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ بله، حذف کن', callback_data: "appdel:{$id}"))
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: $this->listAt($context, HelpEntries::APPS, $id))),
        );
        $context->bot->answerCallbackQuery();
    }

    public function deleteFaq(BotContext $context, string $ref): void
    {
        $this->delete($context, HelpEntries::FAQS, $ref);
    }

    public function deleteApp(BotContext $context, string $ref): void
    {
        $this->delete($context, HelpEntries::APPS, $ref);
    }

    /** The confirmed 🗑 — by id, found again under the lock, so it removes exactly what was asked. */
    private function delete(BotContext $context, string $key, string $ref): void
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return;
        }
        // The page the entry was on, so the list comes back where the admin was working.
        $page = $this->pageOf($context, $key, $ref) ?? 0;
        $found = false;
        HelpEntries::mutate($context->tenant, $key, function (array $list) use ($ref, &$found): array {
            $i = HelpEntries::indexOf($list, $ref);
            if ($i !== null) {
                $found = true;
                array_splice($list, $i, 1);
            }

            return $list;
        });

        $context->bot->answerCallbackQuery(
            text: $found ? 'حذف شد 🗑' : self::STALE,
            show_alert: ! $found,
        );
        $this->index($context, $page);
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * The list's entries in drawing order — questions, then apps — each as [kind, entry].
     *
     * @param  list<array<string, mixed>>  $faqs
     * @param  list<array<string, mixed>>  $apps
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private function items(array $faqs, array $apps): array
    {
        return [
            ...array_map(fn (array $f) => [HelpEntries::FAQS, $f], $faqs),
            ...array_map(fn (array $a) => [HelpEntries::APPS, $a], $apps),
        ];
    }

    /** A question's category emoji in front of it on the admin list, so the grouping is visible. */
    private function faqMark(array $faq, array $categories): string
    {
        $cat = HelpEntries::categoryOf($faq, $categories);
        if ($cat === HelpEntries::NONE) {
            return '';
        }
        $emoji = (string) ($categories[HelpEntries::indexOf($categories, $cat)]['emoji'] ?? '');

        return $emoji !== '' ? $emoji.' ' : '';
    }

    /** @return array<string, int> category id (or NONE) => questions in it */
    private function counts(BotContext $context, array $categories): array
    {
        $counts = [];
        foreach (HelpEntries::withIds($context->tenant, HelpEntries::FAQS) as $faq) {
            $cat = HelpEntries::categoryOf($faq, $categories);
            $counts[$cat] = ($counts[$cat] ?? 0) + 1;
        }

        return $counts;
    }

    /** The shop's category behind a card button — or null, the tap answered and the list redrawn. */
    private function category(BotContext $context, string $ref): ?array
    {
        if (! $this->requireOwner($context, self::SCOPE)) {
            return null;
        }
        $categories = HelpEntries::withIds($context->tenant, HelpEntries::CATEGORIES);
        $i = HelpEntries::indexOf($categories, $ref);
        if ($i === null) {
            $context->bot->answerCallbackQuery(text: 'این دسته دیگر وجود ندارد؛ فهرست به‌روز شد.', show_alert: true);
            $this->categories($context);

            return null;
        }

        return $categories[$i];
    }

    /** A typed edit of one category field, written under the lock; stale ids are told so. */
    private function finishEdit(BotContext $context, BotUser $admin, string $ref, array $fields, string $done): void
    {
        $found = false;
        HelpEntries::mutate($context->tenant, HelpEntries::CATEGORIES, function (array $list) use ($ref, $fields, &$found): array {
            if (($i = HelpEntries::indexOf($list, $ref)) !== null) {
                $found = true;
                $list[$i] = $fields + $list[$i];
            }

            return $list;
        });
        $admin->update(['meta' => $this->wizard->withoutTransient($admin->meta ?? [])]);

        $context->bot->sendMessage(
            text: $found ? $done : 'این دسته در این فاصله حذف شده بود.',
            reply_markup: $this->backTo($found ? "hcat:{$ref}" : 'hcats', $found ? '🔙 بازگشت' : '🔙 بازگشت'),
        );
    }

    /**
     * Change one entry in place, by id, under the lock. False — the tap answered, the list redrawn —
     * when the entry is gone.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $edit
     */
    private function change(BotContext $context, string $key, string $ref, callable $edit): bool
    {
        $found = false;
        HelpEntries::mutate($context->tenant, $key, function (array $list) use ($ref, $edit, &$found): array {
            if (($i = HelpEntries::indexOf($list, $ref)) !== null) {
                $found = true;
                $list[$i] = $edit($list[$i]);
            }

            return $list;
        });
        if (! $found) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);
            $key === HelpEntries::CATEGORIES ? $this->categories($context) : $this->index($context);
        }

        return $found;
    }

    /** ⬆️ / ⬇️ — moves one place, and says so at the edge rather than silently doing nothing. */
    private function reorder(BotContext $context, string $key, string $ref, string $direction): bool
    {
        if (! in_array($direction, ['up', 'down'], true)) {
            $context->bot->answerCallbackQuery();

            return false;
        }
        $moved = null;
        HelpEntries::mutate($context->tenant, $key, function (array $list) use ($ref, $direction, &$moved): array {
            if (HelpEntries::indexOf($list, $ref) === null) {
                return $list;
            }
            $next = HelpEntries::move($list, $ref, $direction);
            $moved = $next !== $list;

            return $next;
        });
        if ($moved === null) {
            $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);
            $key === HelpEntries::CATEGORIES ? $this->categories($context) : $this->index($context);

            return false;
        }
        $context->bot->answerCallbackQuery(text: $moved ? '✅ جابه‌جا شد' : ($direction === 'up' ? 'همین الان اولی است.' : 'همین الان آخری است.'));

        return true;
    }

    /** The four colours as buttons — CustomGateways' vocabulary, «none» for the unstyled one. */
    private function colorKeyboard(string $current, callable $callback, string $back, string $backLabel): InlineKeyboardMarkup
    {
        $kb = InlineKeyboardMarkup::make();
        foreach (CustomGateways::COLORS as $value => $label) {
            // «none» rather than an empty segment: an empty callback parameter reaches the handler as
            // null, and a route with a missing field matches nothing.
            $choice = $value === '' ? 'none' : $value;
            $kb->addRow(InlineKeyboardButton::make(
                ($current === (string) $value ? '✅ ' : '').$label,
                callback_data: $callback($choice),
                style: $value === '' ? null : $value,
            ));
        }
        $kb->addRow(InlineKeyboardButton::make($backLabel, callback_data: $back));

        return $kb;
    }

    /** A colour choice from a callback — '' for «none», null for anything not in the vocabulary. */
    private static function color(string $choice): ?string
    {
        $color = $choice === 'none' ? '' : $choice;

        return array_key_exists($color, CustomGateways::COLORS) ? $color : null;
    }

    /** The list page an entry is drawn on, or null when it is not there. */
    private function pageOf(BotContext $context, string $key, string $id): ?int
    {
        $faqs = HelpEntries::withIds($context->tenant, HelpEntries::FAQS);
        $i = HelpEntries::indexOf($key === HelpEntries::FAQS ? $faqs : HelpEntries::withIds($context->tenant, HelpEntries::APPS), $id);
        if ($i === null) {
            return null;
        }

        return intdiv(($key === HelpEntries::FAQS ? 0 : count($faqs)) + $i, self::PER_PAGE);
    }

    /** The callback back to the list page holding an entry. */
    private function listAt(BotContext $context, string $key, string $id): string
    {
        $page = $this->pageOf($context, $key, $id) ?? 0;

        return $page > 0 ? "hadmpg:{$page}" : 'admin:help';
    }

    /**
     * The id a ✏️ / 🗑 tap names, when that entry is still there — else null, the tap answered and
     * the list redrawn as it is now. A bare position (a list drawn before ids existed) is stale too:
     * it may well name a different entry by now, which is the whole bug this refuses.
     */
    private function locate(BotContext $context, string $key, string $ref): ?string
    {
        $list = HelpEntries::withIds($context->tenant, $key);
        if (HelpEntries::indexOf($list, $ref) !== null) {
            return $ref;
        }
        $context->bot->answerCallbackQuery(text: self::STALE, show_alert: true);
        $this->index($context);

        return null;
    }

    /** @return array<string, mixed>|null */
    private function entry(BotContext $context, string $key, string $id): ?array
    {
        $list = HelpEntries::withIds($context->tenant, $key);
        $i = HelpEntries::indexOf($list, $id);

        return $i === null ? null : $list[$i];
    }

    /**
     * Write the wizard's entry: over the one being edited (keeping its id, category, platform and
     * colour — everything the wizard does not ask), or as a new one. `lost` is true when the entry
     * being edited had been deleted meanwhile, so it was added instead — the admin's typing is kept,
     * and they are told. `id` is the entry's id as written.
     *
     * @param  array<string, mixed>  $entry
     * @return array{lost: bool, id: ?string}
     */
    private function store(BotContext $context, BotUser $admin, string $key, array $entry): array
    {
        $wiz = $admin->meta['help_wizard'] ?? [];
        $editId = is_string($wiz['edit_ref'] ?? null) ? $wiz['edit_ref'] : null;
        // A wizard begun before ids existed still carries a position; honoured as it always was.
        $editI = is_int($wiz['edit_i'] ?? null) ? $wiz['edit_i'] : null;
        $lost = false;
        $at = null;

        $written = HelpEntries::mutate($context->tenant, $key, function (array $list) use ($entry, $editId, $editI, &$lost, &$at): array {
            $i = $editId !== null ? HelpEntries::indexOf($list, $editId) : ($editI !== null && isset($list[$editI]) ? $editI : null);
            if ($i !== null) {
                $list[$i] = $entry + $list[$i];
                $at = $i;
            } else {
                $lost = $editId !== null || $editI !== null;
                $list[] = $entry;
                $at = count($list) - 1;
            }

            return $list;
        });

        return ['lost' => $lost, 'id' => $at !== null ? (string) ($written[$at]['id'] ?? '') ?: null : null];
    }
}
