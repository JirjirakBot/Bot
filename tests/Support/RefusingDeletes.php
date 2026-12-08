<?php

namespace Tests\Support;

use App\Panels\Exceptions\PanelRequestFailed;

/** A panel whose deletes can be refused the way PasarGuard refuses an admin without `users.delete`. */
class RefusingDeletes extends FakePanelAdapter
{
    /** @var array{0: string, 1: int}|null */
    public static ?array $refusal = null;

    /** @var list<string> every external id a delete was asked for */
    public static array $asked = [];

    public static function refuse(string $message, int $status): void
    {
        self::$refusal = [$message, $status];
    }

    public function deleteAccount(string $externalId): void
    {
        self::$asked[] = $externalId;
        if (self::$refusal !== null) {
            throw new PanelRequestFailed(self::$refusal[0], self::$refusal[1]);
        }
    }
}
