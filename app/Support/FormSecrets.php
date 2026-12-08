<?php

namespace App\Support;

use App\Models\Order;
use App\Models\PlanField;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Answers to a «🔒 اطلاعات محرمانه» question: sealed the moment they are typed, readable only on the
 * card of the person delivering the order, and gone once the order is delivered or rejected.
 *
 * ── Why a type, and not a rule about labels ─────────────────────────────────────────────────
 *
 * Every other answer is plain JSON shown on six staff surfaces — the sales notification (which can be
 * a staff channel), the receipt caption, the service card, the refund lookup, the export. A shop that
 * collects a login there has spread it across all of them, permanently. A guess from a label
 * is a backstop, not a guarantee. A seller who must ask for
 * something sensitive picks this type and gets a guarantee instead.
 *
 * It is NOT a licence to ask for the customer's primary email password — the type's own hint says
 * so. It exists for the narrow things a delivery can legitimately need for minutes: a one-time code,
 * a temporary password the customer sets for this purpose and changes afterwards.
 *
 * Sealed with the app key (Laravel's encrypter, AES-256-CBC + MAC) — the same protection the panel
 * and supplier credentials already have.
 */
final class FormSecrets
{
    private const PREFIX = 'enc:';

    public static function isSecret(mixed $answer): bool
    {
        return is_array($answer) && (string) ($answer['type'] ?? '') === PlanField::SECRET;
    }

    public static function seal(string $value): string
    {
        return self::PREFIX.Crypt::encryptString($value);
    }

    /** The plain value, for the delivery card only. Null when purged, empty or unreadable. */
    public static function open(array $answer): ?string
    {
        $value = (string) ($answer['value'] ?? '');
        if ($value === '' || ! empty($answer['purged'])) {
            return null;
        }
        if (! str_starts_with($value, self::PREFIX)) {
            return null;   // never stored unsealed; anything else is not ours to print
        }

        try {
            return Crypt::decryptString(substr($value, strlen(self::PREFIX)));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The same answers with every secret emptied and marked purged; everything else untouched.
     *
     * @return array{0: mixed, 1: int} the answers, and how many secrets were purged
     */
    public static function purged(mixed $answers): array
    {
        if (! is_array($answers)) {
            return [$answers, 0];
        }
        $n = 0;
        foreach ($answers as $i => $answer) {
            if (self::isSecret($answer) && empty($answer['purged'])) {
                $answers[$i]['value'] = '';
                $answers[$i]['purged'] = true;
                $n++;
            }
        }

        return [$answers, $n];
    }

    /**
     * Forget the secrets of a finished order — on the order. Idempotent: a
     * second call finds nothing left to purge. Never throws: a delivery is not undone because the
     * clean-up after it failed.
     */
    public static function purgeOrder(Order $order): int
    {
        try {
            [$orderAnswers, $a] = self::purged($order->meta['answers'] ?? null);
            if ($a > 0) {
                $order->stampMeta(['answers' => $orderAnswers]);
            }

            return $a;
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }
}
