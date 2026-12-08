<?php

namespace Tests\Support;

use App\Panels\Data\AccountResult;
use DateTimeInterface;
use RuntimeException;

/** x-ui-like, keeping each client's cap, and able to commit an add or an extend and then time out reading it back. */
class TimeoutAfterAddAdapter extends XuiLikeAdapter
{
    /** @var array<string, float> */
    public static array $limits = [];

    public static bool $timeout = false;

    /** The panel unreachable: a write throws before it changes anything. */
    public static bool $down = false;

    /** Only the cap write refused: a renewal's date lands and its volume does not. */
    public static bool $failCap = false;

    public function getAccount(string $externalId): AccountResult
    {
        $state = parent::getAccount($externalId);

        return new AccountResult($externalId, null, [], 0, self::$limits[$externalId] ?? null, $state->expiresAt, $state->status);
    }

    public function addTraffic(string $externalId, int $extraGb): AccountResult
    {
        self::refuseWhileDown();
        self::$calls[] = 'addTraffic';
        self::$limits[$externalId] = (self::$limits[$externalId] ?? 0) + $extraGb;
        if (self::$timeout) {
            throw new RuntimeException('cURL error 28: read-back timed out');
        }

        return $this->getAccount($externalId);
    }

    public function setDataLimit(string $externalId, ?float $dataLimitGb): AccountResult
    {
        self::refuseWhileDown();
        if (self::$failCap) {
            throw new RuntimeException('cURL error 7: Failed to connect');
        }
        self::$limits[$externalId] = (float) $dataLimitGb;

        return parent::setDataLimit($externalId, $dataLimitGb);
    }

    public function extend(string $externalId, DateTimeInterface $newExpiry): AccountResult
    {
        self::refuseWhileDown();
        $result = parent::extend($externalId, $newExpiry);
        if (self::$timeout) {
            throw new RuntimeException('cURL error 28: read-back timed out');
        }

        return $result;
    }

    private static function refuseWhileDown(): void
    {
        if (self::$down) {
            throw new RuntimeException('cURL error 7: Failed to connect');
        }
    }
}
