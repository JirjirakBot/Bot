<?php

namespace App\Support;

use App\Models\PlanField;

/**
 * What the customer answered, rendered the one way — wherever the seller reads it.
 *
 * ── Why this is a class and not a loop in two screens ───────────────────────────────────────
 *
 * «جواب سوال فرم کجاست؟؟» — a seller approved a card-to-card receipt for a product that asks a
 * question and the answer was on no screen they had. It was on the ORDER and on the delivery
 * queue's card, and that was the whole problem: a pool-fulfilled product never gets a queue card,
 * so for the commonest kind of product the answers went nowhere at all.
 *
 * Three surfaces need them — the purchase notification the seller reads first, the receipt they
 * approve against a bank statement, and the queue card they work from — and three copies of this
 * loop is how one of them would come to print a raw `file_id` after the others stopped.
 *
 * ── Read from the ORDER, never through `plan_fields` ────────────────────────────────────────
 *
 * Each answer carries the question as it was asked. A seller who rewords or deletes a question must
 * not change what a card says a customer was answering — see `ServiceFormScreen`.
 */
final class FormAnswers
{
    /**
     * The «📝 پاسخ‌های فرم» block, or nothing at all.
     *
     * @param  mixed  $answers  whatever is on the row — validated here rather than at each call site,
     *                          because two of the three callers are notification builders that must
     *                          never throw on a malformed order.
     * @param  bool  $html  true where the surrounding message is sent with an HTML parse mode
     * @return list<string>
     */
    public static function lines(mixed $answers, bool $html = false, ?int $budget = null, bool $reveal = false): array
    {
        if (! is_array($answers) || $answers === []) {
            return [];
        }

        $rows = [];
        foreach ($answers as $answer) {
            if (! is_array($answer) || ! isset($answer['label'])) {
                continue;
            }

            $rows[] = [Ui::label((string) $answer['label'], 40), self::value($answer, $reveal)];
        }
        if ($rows === []) {
            return [];
        }
        if ($budget !== null) {
            $rows = self::fit($rows, $budget);
        }

        $lines = array_map(
            fn (array $row): string => '• '.($html ? e($row[0]).': <b>'.e($row[1]).'</b>' : $row[0].': '.$row[1]),
            $rows,
        );

        return [self::HEADER, ...$lines];
    }

    private const HEADER = '📝 پاسخ‌های فرم:';

    /** The fewest characters of an answer still shown once the block has to be shortened. */
    private const MIN_SHOWN = 12;

    /**
     * Shorten the answers — for display only — until the block fits `$budget` (UTF-16 units, one
     * newline per line, as Telegram counts).
     *
     * For a screen that shares one message with other things, the invoice above all: twelve textarea
     * answers of 200 characters each are most of a message, and with the plan's description and the
     * price lines the invoice passed 4096 and was refused — no invoice at all. Every question stays
     * listed; the LONGEST answers give up characters first (short ones — an id, an email — are
     * usually what the customer is checking), and a cut one ends in «…». The stored answers are not
     * touched: the seller's screens read the order, not this.
     *
     * @param  list<array{0: string, 1: string}>  $rows
     * @return list<array{0: string, 1: string}>
     */
    private static function fit(array $rows, int $budget): array
    {
        $overhead = self::units(self::HEADER) + 1;
        foreach ($rows as $row) {
            $overhead += self::units('• '.$row[0].': ') + 1;
        }

        $room = max(count($rows) * self::MIN_SHOWN, $budget - $overhead);
        $lengths = array_map(fn (array $row): int => self::units($row[1]), $rows);
        if (array_sum($lengths) <= $room) {
            return $rows;
        }

        // Shortest first: each takes what it needs up to an equal share of what is left, so the
        // room a short answer does not use goes to the long ones.
        asort($lengths);
        $left = $room;
        $pending = count($lengths);
        foreach ($lengths as $i => $length) {
            $share = max(self::MIN_SHOWN, intdiv($left, $pending));
            $pending--;
            if ($length <= $share) {
                $left -= $length;

                continue;
            }
            $rows[$i][1] = self::cut($rows[$i][1], $share);
            $left -= $share;
        }

        return $rows;
    }

    /** At most `$units` UTF-16 units of `$text`, the last of them «…». */
    private static function cut(string $text, int $units): string
    {
        $keep = max(1, $units - 1);
        $cut = mb_substr($text, 0, $keep);
        while ($cut !== '' && self::units($cut) > $keep) {
            $cut = mb_substr($cut, 0, -1);
        }

        return rtrim($cut).'…';
    }

    private static function units(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * One answer as the seller should read it.
     *
     * A file's stored value is a Telegram `file_id` — an opaque handle the seller can do nothing
     * with and which has no business being printed. Its NAME is what the line says; opening it is a
     * button on the queue card.
     *
     * @param  array<string,mixed>  $answer
     */
    private static function value(array $answer, bool $reveal = false): string
    {
        // A secret is opened only where the caller is the delivery card (`$reveal`); everywhere else
        // — notifications, receipts, the customer's own card, refunds — it reads as withheld.
        if (FormSecrets::isSecret($answer)) {
            return match (true) {
                ! empty($answer['purged']) => '🔒 پس از تحویل پاک شد',
                $reveal => Ui::label(FormSecrets::open($answer) ?? '— (خوانا نیست)', 200),
                default => '🔒 •••• (فقط روی کارت تحویل)',
            };
        }

        $value = trim((string) ($answer['value'] ?? ''));

        return match (true) {
            // An optional question the customer skipped. Said explicitly, because a blank line reads
            // as a bug and «the customer chose not to say» is the actual answer.
            $value === '' => '— (رد شد)',
            (string) ($answer['type'] ?? '') === PlanField::FILE => '📎 '.Ui::label((string) ($answer['file_name'] ?? 'فایل'), 30),
            default => Ui::label($value, 200),
        };
    }
}
