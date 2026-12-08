<?php

namespace App\Bot\Kernel;

/**
 * The answer to «may this person do this», carrying WHY when the answer is no.
 *
 * The reason matters because the refusals are not interchangeable. A non-admin gets a flat «no
 * access» alert; an admin whose access was narrowed needs to be told which section to ask for, by
 * name; and a reseller who tried to open the owner's catalog is not being refused so much as
 * redirected — their own admin menu is drawn instead. One boolean could not express that, which is
 * why the guards used to render the refusal themselves.
 */
final class Verdict
{
    public const NOT_ADMIN = 'not_admin';

    public const OUT_OF_SCOPE = 'out_of_scope';

    public const RESELLER_NOT_OWNER = 'reseller_not_owner';

    public const NOT_FULL_ADMIN = 'not_full_admin';

    private function __construct(
        public readonly bool $allowed,
        public readonly ?string $reason = null,
        /** The human-readable section name, for OUT_OF_SCOPE. */
        public readonly string $scopeLabel = '',
    ) {}

    public static function allow(): self
    {
        return new self(true);
    }

    public static function deny(string $reason, string $scopeLabel = ''): self
    {
        return new self(false, $reason, $scopeLabel);
    }

    public function denied(): bool
    {
        return ! $this->allowed;
    }

    /**
     * What to tell the person, or null when the refusal is not a message.
     *
     * RESELLER_NOT_OWNER returns null deliberately: the caller answers it by drawing the reseller's
     * own menu, not by popping an alert.
     */
    public function alert(): ?string
    {
        return match ($this->reason) {
            self::NOT_ADMIN => 'دسترسی ندارید.',
            self::OUT_OF_SCOPE => "این بخش در دسترسی شما نیست.\n"
                ."بخش «{$this->scopeLabel}» را باید یکی از ادمین‌های اصلی برای شما فعال کند.",
            self::NOT_FULL_ADMIN => 'مدیریت ادمین‌ها فقط در دسترس ادمین‌های اصلی است.',
            default => null,
        };
    }
}
