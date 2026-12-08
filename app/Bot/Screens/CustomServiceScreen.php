<?php

namespace App\Bot\Screens;

use App\Bot\Kernel\BotContext;
use App\Bot\Kernel\BotScreen;
use App\Models\BotUser;
use App\Models\Location;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\Tenant;
use App\Services\PricingService;
use App\Support\ButtonGrid;
use App\Support\CustomServiceLimits;
use App\Support\CustomServiceName;
use App\Support\Num;
use App\Support\OfferCode;
use App\Support\PaymentKeyboard;
use App\Support\ResellerPricing;
use App\Support\ServiceTargets;
use App\Support\Ui;
use App\Support\UserCount;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «سرویس دلخواه» — a customer building their own service instead of picking a plan.
 *
 * Four answers (volume, days, name, location) priced by the shop's stepped tiers rather than by a
 * catalogue entry. It is the only purchase path with no Plan behind it, which is why it carries its
 * own copy of the eligibility rules: finish() re-checks that the chosen location is sellable, on an
 * enabled panel of an allowed audience, exactly as the plan checkout does — the comment there was
 * already explicit that a loc id from callback_data is untrusted, and it is the place that lesson was
 * learned first.
 *
 * Two optional variations on the four answers:
 *
 *  · entered from a plan's location page (`custom:loc:{id}`), the location is already chosen and the
 *    last step is skipped — startAt();
 *  · on a server whose panel enforces a device cap, and with the seller's «👥 تعداد کاربر» switched
 *    on, a fifth answer: how many users (UserCount). It is priced per user above an included base,
 *    stored on the order and applied by ProvisioningService.
 *
 * Only servers the seller left the custom build ON for (Panel::sellsCustom()) are offered, and a
 * server's own custom price (Panel::customPerGb/customPerDay) outranks the tiers.
 *
 * 0 GB means «unlimited» here, which is why the volume step refuses a non-number rather than reading
 * it as zero: «ده گیگ» typed in words would otherwise hand over an uncapped service billed for the
 * days alone.
 */
class CustomServiceScreen extends BotScreen
{
    /** Why a buyer on their level alone is not sold an unlimited build — see levelOnly(). */
    private const NO_UNLIMITED = 'سرویس نامحدود با قیمت سطح نمایندگی ساخته نمی‌شود — قیمت سطح برای حجم است.';

    /**
     * Is the builder open to this buyer? To everybody when the shop's «سرویس دلخواه» switch is on,
     * and always to a trading reseller on a «💲 سطح قیمت»: pricing their volume is what the shop put
     * them on a level for, and «حجم دلخواه با قیمت نمایندگی» is the feature they were promised —
     * whether or not retail customers are offered it.
     */
    public static function availableTo(Tenant $tenant, ?BotUser $user): bool
    {
        return $tenant->switch('custom_service', false)
            || $user?->activeReseller()?->levelPerGb() !== null;
    }

    /**
     * Is the builder open to this buyer ONLY because of their «💲 سطح قیمت» — the shop does not sell
     * custom builds to anybody else?
     *
     * Then it builds a VOLUME and nothing else. A level prices gigabytes; an unlimited (0 GB) build
     * has none, so it fell through to the days alone (a few thousand toman at the shop's per-day
     * rate, or the 1٬000 fallback) — an uncapped service the shop never offered anyone, for almost
     * nothing. With the retail switch on, unlimited is the shop's own offer and stays open to them.
     */
    public static function levelOnly(Tenant $tenant, ?BotUser $user): bool
    {
        return ! $tenant->switch('custom_service', false)
            && $user?->activeReseller()?->levelPerGb() !== null;
    }

    /**
     * Is «سرویس دلخواه» still on offer? Asked on EVERY step, not only the first.
     *
     * The switch used to be read by start() alone, and every step after it — the random name, the
     * location picker, the three typed answers, the confirm that CREATES the order — took the
     * customer's word for it. So a half-finished wizard, or any `customrand`/`customloc:` button in a
     * chat from last week, walked straight through a feature the shop had switched off and built a
     * service at a price nobody was offering any more.
     *
     * Refuses in the shape of whatever arrived: a tap gets an alert, a typed answer gets a message —
     * `answerCallbackQuery()` on a text update answers a query that does not exist.
     */
    private function offered(BotContext $context): bool
    {
        if (self::availableTo($context->tenant, $context->user())) {
            return true;
        }

        $name = CustomServiceName::of($context->tenant);
        $context->bot->isCallbackQuery()
            ? $context->bot->answerCallbackQuery(text: "{$name} فعال نیست.", show_alert: true)
            : $context->bot->sendMessage(text: "{$name} در حال حاضر فعال نیست.");

        return false;
    }

    public function start(BotContext $context): void
    {
        if (! $this->offered($context)) {
            return;
        }
        if (! $this->requireBuyer($context)) {
            return;
        }
        $user = $context->user();
        $user->update(['meta' => array_merge($user->meta ?? [], ['custom_wizard' => []])]);
        $this->askVolume($context, $user->fresh() ?? $user);
    }

    /**
     * «🛠 سرویس دلخواه» on a plan's location page — the same wizard with the location already chosen.
     *
     * The location comes from callback data, so it is resolved through the same eligibility query the
     * picker uses (customTargets) before it is written into the wizard, and again when the order is
     * created: a server switched out of the custom build after the button was drawn refuses here, and
     * a location the customer was never shown cannot be smuggled in.
     */
    public function startAt(BotContext $context, int $locId): void
    {
        if (! $this->offered($context)) {
            return;
        }
        if (! $this->requireBuyer($context)) {
            return;
        }
        $user = $context->user();
        if (! $this->customTargets($context, $user)->whereKey($locId)->exists()) {
            $context->bot->answerCallbackQuery(
                text: CustomServiceName::of($context->tenant).' روی این لوکیشن در دسترس نیست.',
                show_alert: true,
            );

            return;
        }
        $user->update(['meta' => array_merge($user->meta ?? [], ['custom_wizard' => ['location' => $locId]])]);
        $this->askVolume($context, $user->fresh() ?? $user);
    }

    /**
     * Which of these locations a custom build may start on — for the location page's entry buttons.
     * The same query startAt() and finish() ask, so a button is never drawn for a tap that refuses.
     *
     * @param  list<int>  $locIds
     * @return list<int>
     */
    public function offeredAmong(BotContext $context, BotUser $user, array $locIds): array
    {
        if ($locIds === [] || ! self::availableTo($context->tenant, $user)) {
            return [];
        }

        return $this->customTargets($context, $user)->whereKey($locIds)->pluck('locations.id')->map(fn ($id) => (int) $id)->all();
    }

    /** Step 1 — the range is in the question, not only in the refusal. */
    private function askVolume(BotContext $context, BotUser $user): void
    {
        $this->ask(
            $context,
            $user,
            'customgb',
            $this->title($context)."\nحجم موردنظر را به گیگابایت ارسال کنید.\n📏 حجم مجاز: ".CustomServiceLimits::gbRange($this->limits($context, $user)),
            1,
            $this->totalSteps($user),
            edit: true,

            extraRows: [[$this->backButton()]],
        );
    }

    /**
     * «🔙 بازگشت» under the volume question. It is step one, so the step keyboard offers only «لغو»;
     * `wizback` with nothing before it leaves the wizard for the buy menu, which is what back means here.
     */
    private function backButton(): InlineKeyboardButton
    {
        return InlineKeyboardButton::make('🔙 بازگشت', callback_data: 'wizback');
    }

    /** The wizard is headed with the shop's own button wording — «🛠 سرویس دلخواه» by default. */
    private function title(BotContext $context): string
    {
        return CustomServiceName::button($context->tenant);
    }

    /** Three answers when the location page already chose the server, four otherwise. */
    private function totalSteps(BotUser $user): int
    {
        return isset($user->meta['custom_wizard']['location']) ? 3 : 4;
    }

    /**
     * Where a custom build may land: every location a sale may land on (ServiceTargets), on a server
     * the seller has not switched out of the custom build (Panel::sellsCustom()).
     *
     * @return Relation<Location, Tenant, Collection<int, Location>>
     */
    private function customTargets(BotContext $context, BotUser $user): Relation
    {
        return $this->targetsFor($context->tenant, $user);
    }

    /**
     * customTargets() without a Telegram update — the mini app's location list and its order check
     * ask the very query the bot's picker and `finish()` ask.
     *
     * @return Relation<Location, Tenant, Collection<int, Location>>
     */
    public function targetsFor(Tenant $tenant, BotUser $user): Relation
    {
        return ServiceTargets::query($tenant, $user)
            ->whereHas('panel', fn ($p) => $p->sellsCustom())
            // …and never a seller's own MikroTik profile: the router enforces that profile's volume and length, so a
            // custom size would be recorded by the bot and not given by the router. Per-account mode is the exception.
            ->where(fn ($q) => $q
                ->whereDoesntHave('panel', fn ($p) => $p->where('type', 'mikrotik'))
                ->orWhere('locations.external_ref', \App\Panels\MikroTik\MikroTikAdapter::OWN))
            ->with('panel');
    }

    /**
     * The seller's range for this wizard — read off the OFFER SOURCE, like the price.
     *
     * Inside a reseller's sub-bot the custom build is priced off the parent's list (see finish()),
     * so its bounds are the parent's too: a reseller cannot sell a size the owner does not.
     *
     * For a buyer the builder is open to only through their level (levelOnly()), the floor is raised
     * off 0: no unlimited build, and the range they are shown no longer offers one.
     *
     * @return array{min_gb:float,max_gb:float,min_days:int,max_days:int,min_users:int,max_users:int,base_users:int}
     */
    private function limits(BotContext $context, ?BotUser $user = null): array
    {
        return $this->limitsFor($context->tenant, $user ?? $context->user());
    }

    /**
     * limits() without a Telegram update — what the mini app shows and enforces.
     *
     * @return array{min_gb:float,max_gb:float,min_days:int,max_days:int,min_users:int,max_users:int,base_users:int}
     */
    public function limitsFor(Tenant $tenant, ?BotUser $user): array
    {
        $limits = CustomServiceLimits::forTenant(OfferCode::source($tenant));
        if (self::levelOnly($tenant, $user)) {
            $limits['min_gb'] = CustomServiceLimits::smallestCapped($limits);
        }

        return $limits;
    }

    public function randomName(BotContext $context): void
    {
        if (! $this->offered($context)) {
            return;
        }
        $user = $context->user();
        $wiz = array_merge($user->meta['custom_wizard'] ?? [], ['name' => $this->randomConfigName()]);
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null, 'custom_wizard' => $wiz])]);
        $context->bot->answerCallbackQuery();
        $this->afterName($context, $user->fresh() ?? $user, edit: true);
    }

    public const NOT_A_NUMBER = '❌ این یک عدد نیست. حجم را با رقم بفرستید — عدد صحیح یا اعشاری مثل ۰.۵ (۰ برای نامحدود):';

    /**
     * What a typed volume means, or the sentence that refuses it — the chat-free half of saveVolume().
     *
     * 0 means «unlimited» in this wizard (the prompt says so), which is exactly why a non-number must
     * not become 0: customPrice() charges gb × per-GB, so «ده گیگ» typed in words used to hand the
     * customer unlimited traffic and bill them for the days only. Self-service, no admin in the loop.
     *
     * Read as a DECIMAL, the way a plan's volume is: «۰٫۵» is half a gigabyte. intOrNull() stripped
     * the point and quoted the customer FIVE gigabytes at five times the price. The unrounded
     * figure goes to the range check, so «۰.۰۰۰۱» is refused as too small instead of rounding to
     * 0 — unlimited — and the ceiling there keeps the price arithmetic bounded.
     *
     * @return float|string the volume in GB (0 = unlimited), or the refusal
     */
    public function volumeFrom(Tenant $tenant, BotUser $user, string $input): float|string
    {
        $typed = Num::decimalOrNull((string) preg_replace('/\s*(گیگابایت|گیگ|gb|g)\s*$/iu', '', trim($input)));
        if ($typed === null) {
            return self::NOT_A_NUMBER;
        }
        // The shop's own range (CustomServiceLimits), not a constant: 0 («unlimited») is only on offer
        // while the seller's minimum is 0 — and never to a buyer here on their level alone.
        $limits = $this->limitsFor($tenant, $user);
        if ($typed == 0.0 && self::levelOnly($tenant, $user)) {
            return '❌ '.self::NO_UNLIMITED."\nحجم را به گیگ بفرستید: ".CustomServiceLimits::gbRange($limits);
        }
        if (! CustomServiceLimits::acceptsGb($limits, $typed)) {
            return '❌ این حجم در محدودهٔ فروشگاه نیست. حجم مجاز: '.CustomServiceLimits::gbRange($limits)."\nدوباره بفرستید:";
        }

        return $typed;
    }

    /**
     * What a typed number of days means, or the sentence that refuses it — the chat-free half of saveDays().
     *
     * A whole number of days: «۱٫۵» through intOrNull() is fifteen.
     *
     * @return int|string the days, or the refusal
     */
    public function daysFrom(Tenant $tenant, BotUser $user, string $input): int|string
    {
        if (Num::hasFraction($input)) {
            return '❌ مدت به روز کامل است؛ عدد صحیح بفرستید (مثلاً ۳۰):';
        }
        $days = Num::wholeOrNull($input) ?? 0;
        $limits = $this->limitsFor($tenant, $user);
        if (! CustomServiceLimits::acceptsDays($limits, $days)) {
            return '❌ این مدت در محدودهٔ فروشگاه نیست. مدت مجاز: '.CustomServiceLimits::daysRange($limits)."\nدوباره بفرستید:";
        }

        return $days;
    }

    public function saveVolume(BotContext $context, BotUser $user, string $input): void
    {
        if (! $this->offered($context)) {
            return;
        }
        $typed = $this->volumeFrom($context->tenant, $user, $input);
        if (is_string($typed)) {
            $this->wizard->arm($user, 'customgb');
            // The retry keeps the way back the question had; the generic step keyboard has none on step one.
            $context->bot->sendMessage(text: $typed, reply_markup: $this->steps->keyboard(false, 'customgb', [[$this->backButton()]]));

            return;
        }
        $limits = $this->limits($context, $user);
        $gb = round($typed, 3);
        // A fresh bag from here on — except the location a location-page entry chose, which is an
        // answer given BEFORE this one and has to survive it.
        $wiz = ['gb' => $gb] + array_intersect_key($user->meta['custom_wizard'] ?? [], ['location' => true]);
        $user->update(['meta' => array_merge($user->meta ?? [], ['custom_wizard' => $wiz])]);
        $user = $user->fresh() ?? $user;
        $this->ask(
            $context,
            $user,
            'customdays',
            $this->title($context)."\nحجم: ".($gb > 0 ? Num::persian(Ui::gb($gb)).' گیگ' : 'نامحدود')."\n\nمدت را به روز ارسال کنید.\n📏 مدت مجاز: ".CustomServiceLimits::daysRange($limits),
            2,
            $this->totalSteps($user),
        );
    }

    public function saveDays(BotContext $context, BotUser $user, string $input): void
    {
        if (! $this->offered($context)) {
            return;
        }
        $days = $this->daysFrom($context->tenant, $user, $input);
        if (is_string($days)) {
            $this->wizard->arm($user, 'customdays');
            $context->bot->sendMessage(text: $days, reply_markup: $this->stepKeyboard($user));

            return;
        }
        $wiz = array_merge($user->meta['custom_wizard'] ?? [], ['days' => $days]);
        // Step 3: let the buyer name the service (or take a random name).
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => 'customname', 'custom_wizard' => $wiz])]);
        $kb = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🎲 نام تصادفی', callback_data: 'customrand'))
            // Back re-asks the days (the trail's tail); a typo there no longer costs the whole build.
            ->addRow(
                InlineKeyboardButton::make('◀️ مرحله قبل', callback_data: 'wizback'),
                InlineKeyboardButton::make('❌ لغو', callback_data: 'menu:buy'),
            );
        $context->bot->sendMessage(
            text: $this->title($context).' (۳ از '.Num::persian((string) $this->totalSteps($user)).")\nیک نام دلخواه برای سرویس بفرستید، یا «نام تصادفی» را بزنید:",
            reply_markup: $kb,
        );
    }

    public function saveName(BotContext $context, BotUser $user, string $input): void
    {
        if (! $this->offered($context)) {
            return;
        }
        $name = mb_substr(trim($input), 0, 40);
        $wiz = array_merge($user->meta['custom_wizard'] ?? [], ['name' => $name !== '' ? $name : $this->randomConfigName()]);
        $user->update(['meta' => array_merge($user->meta ?? [], ['awaiting' => null, 'custom_wizard' => $wiz])]);
        $this->afterName($context, $user->fresh() ?? $user, edit: false);
    }

    /** After the name: the location picker — or, when the location page already chose it, straight on. */
    private function afterName(BotContext $context, BotUser $user, bool $edit): void
    {
        $locId = (int) ($user->meta['custom_wizard']['location'] ?? 0);
        if ($locId > 0) {
            $this->atLocation($context, $user, $locId, $edit);

            return;
        }
        $this->pickLocation($context, $user, $edit);
    }

    public function pickLocation(BotContext $context, BotUser $user, bool $edit = false): void
    {
        // One predicate, ServiceTargets'. The copy that used to live here was missing the reseller
        // hidden-panel list, so «سرویس دلخواه» offered a sub-bot's customers servers the owner had
        // specifically hidden from that reseller — the only picker in the bot that did. Narrowed to
        // the servers the custom build is switched on for.
        $locations = $this->customTargets($context, $user)->get();

        if ($locations->isEmpty()) {
            $context->bot->sendMessage(text: 'لوکیشنی برای ساخت سرویس موجود نیست.', reply_markup: $this->backTo('menu:buy'));

            return;
        }

        // Same duplicate-name problem as the buy flow, same fix — see Ui::locationLabels.
        $labels = Ui::locationLabels($locations);

        $kb = ButtonGrid::addTo(InlineKeyboardMarkup::make(), $locations->map(
            fn ($l) => InlineKeyboardButton::make($labels[$l->id], callback_data: "customloc:{$l->id}"),
        )->values()->all());
        $kb->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'menu:buy'));

        $name = $user->meta['custom_wizard']['name'] ?? '';
        $text = $this->title($context).' (۴ از ۴)'.($name !== '' ? "\n🏷 نام: {$name}" : '')."\nلوکیشن را انتخاب کنید:";
        $edit ? $context->bot->editMessageText(text: $text, reply_markup: $kb) : $context->bot->sendMessage(text: $text, reply_markup: $kb);
    }

    /** `customloc:{id}` — the location picked from the wizard's own list. */
    public function confirm(BotContext $context, int $locId): void
    {
        if (! $this->offered($context)) {
            return;
        }
        $this->atLocation($context, $context->user(), $locId, edit: true);
    }

    /**
     * The location is known: ask for the user count when this server takes one, else build the order.
     *
     * Re-resolved through customTargets() whichever way the id arrived — a tap on the picker, or the
     * one the location page wrote into the wizard minutes ago. Both are only as current as the
     * message they came from.
     */
    private function atLocation(BotContext $context, BotUser $user, int $locId, bool $edit): void
    {
        $location = $this->customTargets($context, $user)->whereKey($locId)->first();
        if (! $location) {
            $this->refuse($context, 'لوکیشن نامعتبر.');

            return;
        }
        $wiz = array_merge($user->meta['custom_wizard'] ?? [], ['location' => $location->id]);
        unset($wiz['users']);
        $user->update(['meta' => array_merge($user->meta ?? [], ['custom_wizard' => $wiz])]);
        $user = $user->fresh() ?? $user;

        if (UserCount::customStep($context->tenant, $location->panel)) {
            $this->askUsers($context, $edit);

            return;
        }
        $this->finish($context, $user, $edit);
    }

    /**
     * «👥 تعداد کاربر» — a grid of the counts the shop allows, with what an extra one costs said above
     * it. Only on a server whose panel enforces the cap, and only once the seller switched the step
     * on (UserCount::customStep).
     */
    private function askUsers(BotContext $context, bool $edit): void
    {
        $range = UserCount::range($context->tenant);
        $per = UserCount::perUser($context->tenant);
        $kb = ButtonGrid::addTo(InlineKeyboardMarkup::make(), array_map(
            fn (int $n) => InlineKeyboardButton::make(Num::persian((string) $n).' کاربر', callback_data: "customusr:{$n}"),
            UserCount::choices($range['min'], $range['max']),
        ));
        $kb->addRow(InlineKeyboardButton::make('❌ لغو', callback_data: 'menu:buy'));

        $text = $this->title($context)." — 👥 تعداد کاربر\n"
            ."چند دستگاه هم‌زمان از این سرویس استفاده کنند؟\n"
            .'📏 مجاز: '.self::usersRange($range)."\n"
            .($per > 0
                ? '💵 '.Num::persian((string) $range['base']).' کاربر شامل قیمت است؛ هر کاربر بیشتر: '.number_format($per).' تومان'
                : '💵 تعداد کاربر هزینهٔ جداگانه ندارد.');
        $edit ? $context->bot->editMessageText(text: $text, reply_markup: $kb) : $context->bot->sendMessage(text: $text, reply_markup: $kb);
        if ($context->bot->isCallbackQuery()) {
            $context->bot->answerCallbackQuery();
        }
    }

    /** `customusr:{n}` — the count, checked against the shop's range at the moment of the tap. */
    public function chooseUsers(BotContext $context, int $users): void
    {
        if (! $this->offered($context)) {
            return;
        }
        $user = $context->user();
        $locId = (int) ($user->meta['custom_wizard']['location'] ?? 0);
        $location = $locId > 0 ? $this->customTargets($context, $user)->whereKey($locId)->first() : null;
        if (! $location || ! UserCount::customStep($context->tenant, $location->panel)) {
            $context->bot->answerCallbackQuery(text: 'نشست منقضی شد. دوباره شروع کنید.', show_alert: true);

            return;
        }
        $range = UserCount::range($context->tenant);
        if ($users < $range['min'] || $users > $range['max']) {
            $context->bot->answerCallbackQuery(text: 'این تعداد در محدودهٔ فروشگاه نیست. مجاز: '.self::usersRange($range), show_alert: true);

            return;
        }
        $user->update(['meta' => array_merge($user->meta ?? [], [
            'custom_wizard' => array_merge($user->meta['custom_wizard'] ?? [], ['users' => $users]),
        ])]);
        $this->finish($context, $user->fresh() ?? $user, edit: true);
    }

    /** @param  array{min:int,max:int,base:int}  $range */
    private static function usersRange(array $range): string
    {
        return CustomServiceLimits::usersRange(['min_users' => $range['min'], 'max_users' => $range['max']]);
    }

    /** A refusal in the shape of whatever arrived — see offered(). */
    private function refuse(BotContext $context, string $text): void
    {
        $context->bot->isCallbackQuery()
            ? $context->bot->answerCallbackQuery(text: $text, show_alert: true)
            : $context->bot->sendMessage(text: '❌ '.$text, reply_markup: $this->backTo('menu:buy'));
    }

    /**
     * Every answer is in: re-check them all, price the build and say what it would cost.
     *
     * The chat-free half of finish(), so the bot's last step and the mini app's quote/order are one
     * rule set. Nothing is created here. A refusal is `['error' => sentence, 'code' => slug]` — the
     * slugs are what finish() needs to answer in the shape of the update it came from:
     *
     *  · session  — no days in the answers (a wizard that expired)
     *  · unlimited— an unlimited build for a buyer here on a price level alone
     *  · range    — the seller narrowed the range after the answers were given
     *  · location — the server is not a custom-build target for this buyer
     *  · users    — this server counts users and the answer is missing or outside the shop's range
     *
     * @param  array{gb?: float|int|string, days?: int|string, location?: int|string, users?: int|string}  $wiz
     * @return array{error: string, code: string}|array{gb: float, days: int, location: Location, users: ?int, extraUsers: int, price: int}
     */
    public function quoteFor(Tenant $tenant, BotUser $user, array $wiz): array
    {
        $gb = round((float) ($wiz['gb'] ?? 0), 3);
        $days = (int) ($wiz['days'] ?? 0);
        if ($days < 1) {
            return ['error' => 'نشست منقضی شد. دوباره شروع کنید.', 'code' => 'session'];
        }
        // An unlimited build for a buyer here on their level alone — a wizard begun while the shop's
        // switch was on, or a bag written some other way. Refused by name, not as «out of range».
        if ($gb == 0.0 && self::levelOnly($tenant, $user)) {
            return ['error' => self::NO_UNLIMITED.' لطفاً دوباره شروع کنید و حجم را به گیگ بفرستید.', 'code' => 'unlimited'];
        }
        // Checked again at the step that creates the order: the answers were given against the range
        // as it was then, and a seller who narrowed it since must not have an order written outside it.
        $limits = $this->limitsFor($tenant, $user);
        if (! CustomServiceLimits::acceptsGb($limits, $gb) || ! CustomServiceLimits::acceptsDays($limits, $days)) {
            return [
                'error' => 'محدودهٔ '.CustomServiceName::of($tenant).' تغییر کرده است. حجم مجاز: '.CustomServiceLimits::gbRange($limits)
                    .' · مدت مجاز: '.CustomServiceLimits::daysRange($limits).'. لطفاً دوباره شروع کنید.',
                'code' => 'range',
            ];
        }
        // Re-apply the picker's eligibility filter. The loc id from callback_data is untrusted;
        // without this a customer could build a service on a reseller-only / inactive /
        // shop-hidden panel they were never shown. Same resolver as the picker, so the two
        // cannot drift apart the way the hand-written pair did.
        $location = $this->targetsFor($tenant, $user)->whereKey((int) ($wiz['location'] ?? 0))->first();
        if (! $location) {
            return ['error' => 'لوکیشن نامعتبر.', 'code' => 'location'];
        }

        // The user count, when this server takes one: required, and inside the range as it is NOW.
        // A wizard that reached here without one (the seller switched the step on mid-wizard) is
        // asked for it rather than built without it.
        $users = null;
        $range = UserCount::range($tenant);
        if (UserCount::customStep($tenant, $location->panel)) {
            $users = (int) ($wiz['users'] ?? 0);
            if ($users < $range['min'] || $users > $range['max']) {
                return ['error' => 'تعداد کاربر باید '.self::usersRange($range).' باشد.', 'code' => 'users'];
            }
        }

        // Priced off the OFFER SOURCE, not off the buyer's tenant. Inside a reseller's sub-bot the
        // locations above come from the parent's catalogue (ServiceTargets reads source()), while
        // the price tiers and `branding['price_per_gb']/['price_per_day']` were being looked up on
        // the reseller's own empty tenant — so a custom build on the owner's panel fell through to
        // PricingService' hardcoded 5000/1000 defaults instead of the owner's price list. TopUpPrice
        // and MeteredBilling::rateForPlan read the source for exactly this reason.
        //
        // The customer group only travels with it when the two are the same tenant: `group_id`
        // names a row in the BUYER's tenant, and matching it against the parent's tiers would pair
        // a reseller's group with whichever of the owner's groups happens to share its id.
        $source = OfferCode::source($tenant);
        $groupId = $source->id === $tenant->id ? $user->group_id : null;

        $pricing = app(PricingService::class);
        $extraUsers = $users !== null ? max(0, $users - $range['base']) : 0;
        $userCharge = $users !== null ? UserCount::customCharge($tenant, $users) : 0;

        // A reseller on a «💲 سطح قیمت» buys the volume at the level's per-GB price — the days and
        // the extra users still at the shop's rates, with their percent (customLevelPrice()).
        $reseller = $user->activeReseller();
        $level = $reseller ? $pricing->customLevelPrice($source, $gb, $days, $reseller, $location->panel->type, $location->panel) : null;
        if ($level !== null) {
            $price = $level + $pricing->forBuyer($user, $userCharge);
        } else {
            $price = $pricing->customPrice($source, $gb, $days, $groupId, $location->panel->type, $location->panel);
            // The extra users ride on the same total, so the buyer's own discount covers them too —
            // exactly as it covers «خرید کاربر اضافه» bought later.
            $price = $pricing->forBuyer($user, $price + $userCharge);
        }

        // A reseller's own tariff replaces the shop's tiers for THEIR customers. The shop's tiers are
        // never shown there, and the build is never priced under what it costs the reseller
        // (customWholesale — the very figure OrderService debits), so a low rate cannot sell at a loss.
        // Only for a customer of the reseller's bot: a reseller buying in the shop's bot is `$reseller`.
        if ($reseller === null && ResellerPricing::appliesTo($tenant) && ($tariff = ResellerPricing::customTariff($tenant)) !== null
            && ($owner = Reseller::owning($tenant)) !== null) {
            $own = ResellerPricing::customBuildPrice($tariff, $gb, $days) + $userCharge;
            $cost = $pricing->customWholesale($source, $owner, $gb, $days, $extraUsers * UserCount::perUser($tenant), $location->panel);
            $price = max($own, $cost);
        }

        return ['gb' => $gb, 'days' => $days, 'location' => $location, 'users' => $users, 'extraUsers' => $extraUsers, 'price' => (int) $price];
    }

    /**
     * Create the pending order for a quote, and spend whatever offer this customer is carrying.
     *
     * The same order the bot builds at the end of the wizard — no plan, `meta.custom`, the seller's
     * reseller attribution — and the same offer spend before the price is shown (the welcome
     * code a referral link gave them).
     *
     * @param  array{gb: float, days: int, location: Location, users: ?int, extraUsers: int, price: int}  $quote
     */
    public function createOrder(Tenant $tenant, BotUser $user, array $quote, ?string $name): Order
    {
        $order = Order::create([
            'tenant_id' => $tenant->id,
            'bot_user_id' => $user->id,
            'plan_id' => null,
            'reseller_id' => $user->activeReseller()?->id,
            'type' => 'new',
            'status' => 'pending',
            'amount' => $quote['price'],
            'currency' => $tenant->currency ?? 'IRT',
            'meta' => ['custom' => true, 'custom_gb' => $quote['gb'], 'custom_days' => $quote['days'], 'location_id' => $quote['location']->id, 'custom_name' => $name]
                + ($quote['users'] !== null ? ['ip_limit' => $quote['users'], 'users_extra' => $quote['extraUsers']] : []),
        ]);

        app(DiscountEntryScreen::class)->spendPendingOffer($tenant, $user, $order);

        return $order->fresh() ?? $order;
    }

    /** Every answer is in: re-check them all, price the build and create the order. */
    private function finish(BotContext $context, BotUser $user, bool $edit): void
    {
        // The step that CREATES the order asks the door's questions again. A wizard begun while the shop
        // was open, or one armed some other way, must not outlive a closed shop or a gate (rules, channel,
        // phone) — start() is only the first step, and the answers in between are typed, not tapped.
        if (! $context->tenant->switch('sales', true)) {
            $this->refuse($context, 'فروش موقتاً غیرفعال است.');

            return;
        }
        if (! $this->requireBuyer($context)) {
            return;
        }

        $wiz = $user->meta['custom_wizard'] ?? [];
        $quote = $this->quoteFor($context->tenant, $user, $wiz);
        if (isset($quote['error'])) {
            // The user count is the one answer that is ASKED for again rather than refused.
            $quote['code'] === 'users' ? $this->askUsers($context, $edit) : $this->refuse($context, $quote['error']);

            return;
        }
        ['gb' => $gb, 'days' => $days, 'location' => $location, 'users' => $users, 'extraUsers' => $extraUsers] = $quote;

        $order = $this->createOrder($context->tenant, $user, $quote, $wiz['name'] ?? null);
        $price = (int) $order->amount;

        $meta = $user->meta ?? [];
        unset($meta['custom_wizard']);
        $user->update(['meta' => $meta]);

        $nameLine = ! empty($wiz['name']) ? "🏷 نام: {$wiz['name']}\n" : '';
        $usersLine = $users !== null
            ? '👥 تعداد کاربر: '.Num::persian((string) $users).($extraUsers > 0 ? ' (شامل '.Num::persian((string) $extraUsers).' کاربر اضافه)' : '')."\n"
            : '';
        $text = $this->title($context)."\n".$nameLine
            .($gb > 0 ? '📊 حجم: '.Num::persian(Ui::gb($gb))." گیگ\n" : "📊 حجم: نامحدود\n")
            ."📅 مدت: {$days} روز\n🧩 لوکیشن: {$location->name}\n".$usersLine
            .'💰 مبلغ: '.number_format($price)." تومان\n\nروش پرداخت را انتخاب کنید:";
        $kb = PaymentKeyboard::forOrder($context->tenant, $order->id, 'menu:buy');
        $edit ? $context->bot->editMessageText(text: $text, reply_markup: $kb) : $context->bot->sendMessage(text: $text, reply_markup: $kb);
        if ($context->bot->isCallbackQuery()) {
            $context->bot->answerCallbackQuery();
        }
    }

    /** A friendly random service name, e.g. "Nova-7Q2K". */
    public function randomConfigName(): string
    {
        $words = ['Sky', 'Nova', 'Pulse', 'Comet', 'Orbit', 'Falcon', 'Titan', 'Echo', 'Vortex', 'Nimbus'];

        return $words[array_rand($words)].'-'.Str::upper(Str::random(4));
    }
}
