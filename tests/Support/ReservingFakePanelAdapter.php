<?php

namespace Tests\Support;

use App\Panels\Contracts\ReservesNextPlan;
use App\Panels\Data\AccountResult;

/** The fake panel, with PasarGuard's `next_plan`. Steerable: it can refuse, like a role without the feature. */
class ReservingFakePanelAdapter extends FakePanelAdapter implements ReservesNextPlan
{
    /** @var list<array{0:string,1:?float,2:int,3:bool}> */
    public static array $reserved = [];

    /** @var list<string> */
    public static array $cleared = [];

    public static bool $refuse = false;

    public static bool $failClear = false;

    /** @var list<string> every extend() the fallback path made */
    public static array $extended = [];

    public function reserveNextPlan(string $externalId, ?float $dataLimitGb, int $expireSeconds, bool $addRemaining): void
    {
        if (self::$refuse) {
            throw new \RuntimeException('Next plan is not allowed for your role');
        }
        self::$reserved[] = [$externalId, $dataLimitGb, $expireSeconds, $addRemaining];
    }

    public function clearNextPlan(string $externalId): void
    {
        if (self::$failClear) {
            throw new \RuntimeException('panel down');
        }
        self::$cleared[] = $externalId;
    }

    public function extend(string $externalId, \DateTimeInterface $newExpiry): AccountResult
    {
        self::$extended[] = $externalId;

        return parent::extend($externalId, $newExpiry);
    }
}
