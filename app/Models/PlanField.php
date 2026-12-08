<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\Num;
use App\Support\TelegramUsername;
use App\Support\Ui;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One question a product asks before it can be sold.
 *
 * ── Validation lives here, not on the screen ────────────────────────────────────────────────
 *
 * The screen that asks a question and the screen that shows the answer are different screens, and
 * an admin previewing a form is a third. If «is this a valid answer» lived on the asking screen,
 * the preview would accept what checkout refuses. So a field validates its own answer, once, and
 * everything that needs to know asks the field.
 *
 * ── Why `tg_username` is its own type ───────────────────────────────────────────────────────
 *
 * Most supplier failures are a mistyped username. Catching one before payment is worth more than
 * every other validation in this file combined: the alternative is a paid order that cannot be
 * delivered, a refund, and a customer who thinks the shop took their money.
 *
 * ── What a field does NOT do ────────────────────────────────────────────────────────────────
 *
 * It does not decide what the answer MEANS. A field called «شناسهٔ بازیکن» is a string to this code
 * and a player id to the seller reading the queue card; nothing here knows the difference, and
 * nothing should. Encoding one provider's rules here was tried and rejected.
 */
class PlanField extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = [
        'options' => 'array',
        'is_required' => 'bool',
        'sort_order' => 'int',
        'min_value' => 'int',
        'max_value' => 'int',
    ];

    public const TEXT = 'text';

    public const TEXTAREA = 'textarea';

    public const USERNAME = 'tg_username';

    public const EMAIL = 'email';

    public const PHONE = 'phone';

    public const NUMBER = 'number';

    public const CHOICE = 'choice';

    public const FILE = 'file';

    /** Sealed at entry, shown only on the delivery card, purged once delivered — see FormSecrets. */
    public const SECRET = 'secret';

    /** What the seller picks from, in the order a seller thinks of them. */
    public const TYPES = [
        self::TEXT => '✏️ یک خط متن',
        self::TEXTAREA => '📄 متن بلند',
        self::NUMBER => '🔢 عدد',
        self::CHOICE => '🔘 انتخاب از چند گزینه',
        self::USERNAME => '🆔 نام کاربری تلگرام',
        self::EMAIL => '📧 ایمیل',
        self::PHONE => '📱 شمارهٔ تماس',
        self::FILE => '📎 فایل یا عکس',
        self::SECRET => '🔒 اطلاعات محرمانه',
    ];

    /** The one-line hint the seller sees beside each type while choosing. */
    public const TYPE_HINTS = [
        self::TEXT => 'نام، شناسه، کد — هر چیزی که در یک خط جا می‌شود',
        self::TEXTAREA => 'توضیح، سفارش اختصاصی، آدرس',
        self::NUMBER => 'فقط رقم؛ می‌توانید کمترین و بیشترین را هم تعیین کنید',
        self::CHOICE => 'مشتری روی دکمه می‌زند و نمی‌تواند چیز دیگری بنویسد',
        self::USERNAME => '@username تلگرام با اعتبارسنجی، و دکمهٔ «خودم» — جلوی نصف خطاهای تحویل را می‌گیرد',
        self::EMAIL => 'یک نشانی ایمیل',
        self::PHONE => 'شماره؛ اگر شمارهٔ مشتری را داشته باشیم، دکمهٔ «خودم» هم می‌بیند',
        self::FILE => 'مشتری فایل یا عکس می‌فرستد و شما همان را می‌بینید',
        self::SECRET => 'کد یک‌بارمصرف یا رمز موقتی که فقط برای همین تحویل لازم است؛ رمزنگاری می‌شود، فقط روی کارت تحویل دیده می‌شود و بعد از تحویل پاک می‌شود. هرگز رمز ایمیل اصلی مشتری را نخواهید.',
    ];

    /** How long an answer may be. Telegram's own cap is far higher; a queue card's is not. */
    public const MAX_LENGTH = [
        self::TEXT => 120,
        self::TEXTAREA => 1000,
        self::EMAIL => 120,
        self::SECRET => 120,
    ];

    /** More than this and the buttons stop being a choice and start being a list. */
    public const MAX_OPTIONS = 12;

    /**
     * Does a question's wording ask for a password or a code? Used to steer the seller to SECRET —
     * and, for the primary email's password, to say plainly that it should not be asked at all.
     */
    public static function soundsSecret(string $label): bool
    {
        return preg_match('/رمز|پسورد|گذرواژه|کلمه.?ی?\s?عبور|password|passcode|\bpass\b|\bpin\b|کد\s?(ورود|تای?ید|تأیید|یک.?بار)|\botp\b|2fa/iu', $label) === 1;
    }

    public static function asksForEmailPassword(string $label): bool
    {
        return self::soundsSecret($label) && preg_match('/ایمیل|جیمیل|email|e-mail|gmail|mail|گوگل|google|outlook|یاهو|yahoo/iu', $label) === 1;
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function typeLabel(): string
    {
        return self::TYPES[(string) $this->type] ?? self::TYPES[self::TEXT];
    }

    /** Does answering this need a file rather than a typed message? */
    public function wantsFile(): bool
    {
        return (string) $this->type === self::FILE;
    }

    /** Does answering this mean tapping a button? */
    public function wantsChoice(): bool
    {
        return (string) $this->type === self::CHOICE && $this->choices() !== [];
    }

    /** @return list<string> */
    public function choices(): array
    {
        $options = is_array($this->options) ? $this->options : [];

        return array_values(array_filter(array_map(
            fn ($option) => is_string($option) ? trim($option) : null,
            $options,
        ), fn (?string $option) => $option !== null && $option !== ''));
    }

    /**
     * Is this a usable answer? Returns the value to STORE, or a Persian reason to re-ask.
     *
     * The normalised value is the return rather than the input, because half these types tidy what
     * they accept: «@Ali» and «ali» are one username, «۰۹۱۲…» and «0912…» are one phone. Storing
     * what the customer typed would leave the seller comparing two spellings of one answer.
     *
     * @return array{0:?string, 1:?string} [value, error]
     */
    public function validate(string $raw): array
    {
        $value = trim($raw);
        if ($value === '') {
            return [null, '❌ چیزی نفرستادید. دوباره امتحان کنید:'];
        }

        return match ((string) $this->type) {
            self::TEXTAREA => $this->clamp($value, self::TEXTAREA),
            self::NUMBER => $this->number($value),
            self::CHOICE => $this->choice($value),
            self::USERNAME => $this->username($value),
            self::EMAIL => $this->email($value),
            self::PHONE => $this->phone($value),
            // A file is never validated from text: the handler that receives a document answers it,
            // and a typed message arriving at a file step is the customer misunderstanding it.
            self::FILE => [null, '❌ این سؤال فایل می‌خواهد. یک فایل یا عکس بفرستید:'],
            // Kept exactly as typed (a password's spaces and symbols are the password), only bounded.
            self::SECRET => $this->clamp($value, self::SECRET),
            default => $this->clamp(Ui::clean($value), self::TEXT),
        };
    }

    /** @return array{0:?string, 1:?string} */
    private function clamp(string $value, string $type): array
    {
        $max = self::MAX_LENGTH[$type] ?? 120;
        if (mb_strlen($value) > $max) {
            return [null, '❌ پاسخ خیلی بلند است. حداکثر '.Num::persian((string) $max).' نویسه بفرستید:'];
        }

        return [$value, null];
    }

    /** @return array{0:?string, 1:?string} */
    private function number(string $value): array
    {
        $number = Num::intOrNull($value);
        if ($number === null) {
            return [null, '❌ فقط عدد بفرستید:'];
        }

        $min = $this->min_value;
        $max = $this->max_value;
        if ($min !== null && $number < $min) {
            return [null, '❌ عدد باید حداقل '.Num::persian((string) $min).' باشد:'];
        }
        if ($max !== null && $number > $max) {
            return [null, '❌ عدد باید حداکثر '.Num::persian((string) $max).' باشد:'];
        }

        return [(string) $number, null];
    }

    /**
     * A typed answer to a button question.
     *
     * Accepted when it matches an option exactly, because a customer whose keyboard is gone — an old
     * message, a cleared chat — can still finish by typing what they see. Anything else is refused
     * rather than stored, which is the whole reason this type exists.
     *
     * @return array{0:?string, 1:?string}
     */
    private function choice(string $value): array
    {
        foreach ($this->choices() as $option) {
            if ($option === $value) {
                return [$option, null];
            }
        }

        return [null, '❌ یکی از گزینه‌ها را انتخاب کنید:'];
    }

    /** @return array{0:?string, 1:?string} */
    private function username(string $value): array
    {
        $username = TelegramUsername::normalise($value);

        return $username === null
            ? [null, '❌ نام کاربری معتبر نیست. مثل @username بفرستید:']
            : ['@'.$username, null];
    }

    /** @return array{0:?string, 1:?string} */
    private function email(string $value): array
    {
        $email = filter_var($value, FILTER_VALIDATE_EMAIL);

        return $email === false
            ? [null, '❌ ایمیل معتبر نیست. مثل name@example.com بفرستید:']
            : [mb_strtolower((string) $email), null];
    }

    /**
     * A phone number, in the one shape a seller can dial.
     *
     * Persian digits are converted first — a customer typing on a Persian keyboard sends «۰۹۱۲…»,
     * and a regex over latin digits would tell them their own phone number is invalid.
     *
     * @return array{0:?string, 1:?string}
     */
    private function phone(string $value): array
    {
        $digits = preg_replace('/\D+/', '', Num::normalize($value)) ?? '';

        if (mb_strlen($digits) < 8 || mb_strlen($digits) > 15) {
            return [null, '❌ شماره معتبر نیست. مثل ۰۹۱۲۳۴۵۶۷۸۹ بفرستید:'];
        }

        return [$digits, null];
    }

    /**
     * A slug for `$label`, unique within `$plan`.
     *
     * Persian labels have no ascii slug, and inventing a transliteration would produce keys nobody
     * can read in either language. So a label that yields nothing usable falls back to a positional
     * key — `f1`, `f2` — which is honest: the key is an address, and only the label is ever shown.
     */
    public static function keyFor(Plan $plan, string $label): string
    {
        $slug = preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(trim($label))) ?? '';
        $slug = trim((string) $slug, '_');
        $slug = mb_substr($slug, 0, 30);

        $taken = self::where('plan_id', $plan->id)->pluck('key')->all();
        if ($slug === '' || in_array($slug, $taken, true)) {
            $n = count($taken) + 1;
            do {
                $candidate = ($slug === '' ? 'f' : mb_substr($slug, 0, 28).'_').$n;
                $n++;
            } while (in_array($candidate, $taken, true));

            return $candidate;
        }

        return $slug;
    }
}
