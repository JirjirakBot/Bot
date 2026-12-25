<?php

namespace Tests\Support;

use App\Panels\Data\AccountResult;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * A panel that behaves like x-ui about `enable`: it is the panel's own flag, and every write — a new
 * date, a new ceiling, a zeroed meter — leaves it exactly where it was. Only setEnabled() moves it.
 */
class XuiLikeAdapter extends FakePanelAdapter
{
    /** @var array<string, bool> */
    public static array $enabled = [];

    /** @var list<string> */
    public static array $calls = [];

    public static bool $failEnable = false;

    /** Seconds from now the panel insists an end date is ahead, as Remnawave does; null takes any date. */
    public static ?int $floor = null;

    private function state(string $id, ?DateTimeInterface $expiry = null, ?float $limit = 10): AccountResult
    {
        return new AccountResult($id, null, [], 0, $limit, $expiry ?? Carbon::now()->addDays(30),
            (self::$enabled[$id] ?? true) ? 'active' : 'disabled');
    }

    public function getAccount(string $externalId): AccountResult
    {
        self::$calls[] = 'getAccount';

        return $this->state($externalId);
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        self::$calls[] = 'extend';

        return $this->state($externalId, self::$floor === null ? $newExpiry : Carbon::instance($newExpiry)->max(Carbon::now()->addSeconds(self::$floor)));
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        self::$calls[] = 'addTraffic';

        return $this->state($externalId, null, null);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        self::$calls[] = 'setDataLimit';

        return $this->state($externalId, null, $dataLimitGb);
    }

    public function resetTraffic(string $externalId): AccountResult
    {
        self::$calls[] = 'resetTraffic';

        return $this->state($externalId);
    }

    public function setEnabled(string $externalId, bool $enabled): AccountResult
    {
        if (self::$failEnable) {
            throw new RuntimeException("x-ui: cannot toggle [{$externalId}]");
        }
        self::$calls[] = 'setEnabled';
        self::$enabled[$externalId] = $enabled;

        return $this->state($externalId);
    }
}
