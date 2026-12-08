<?php

namespace Tests\Unit;

use App\Models\Panel;
use App\Models\PanelTransferRule;
use App\Support\TransferRules;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TransferRulesTest extends TestCase
{
    public static function ratios(): array
    {
        return [
            'ascii decimal' => ['0.8', 0.8],
            'persian decimal' => ['۰٫۸', 0.8],
            'comma decimal' => ['1,5', 1.5],
            'integer' => ['2', 2.0],
            'with x' => ['x1.25', 1.25],
            'lower bound' => ['0.1', 0.1],
            'upper bound' => ['10', 10.0],
            'too small' => ['0.05', null],
            'too big' => ['10.5', null],
            'zero' => ['0', null],
            'words' => ['نصف', null],
            'negative' => ['-1', null],
            'empty' => ['', null],
        ];
    }

    #[DataProvider('ratios')]
    public function test_parse_ratio(string $text, ?float $expected): void
    {
        $this->assertSame($expected, TransferRules::parseRatio($text));
    }

    public function test_scale_volume_both_ways_and_keeps_unlimited(): void
    {
        $this->assertSame(8.0, TransferRules::scaleVolume(10.0, 0.8));
        $this->assertSame(15.0, TransferRules::scaleVolume(10.0, 1.5));
        $this->assertSame(10.0, TransferRules::scaleVolume(10.0, 1.0));
        $this->assertSame(10.0, TransferRules::scaleVolume(10.0, null));
        $this->assertNull(TransferRules::scaleVolume(null, 0.5), 'unlimited stays unlimited');
        $this->assertSame(0.001, TransferRules::scaleVolume(0.001, 0.1), 'never shrinks to a zero cap');
    }

    public function test_scale_expiry_scales_the_time_left_only(): void
    {
        $now = Carbon::parse('2026-09-26 12:00:00');
        $expires = $now->copy()->addDays(20);

        $this->assertEquals($now->copy()->addDays(15), TransferRules::scaleExpiry($expires, 0.75, $now));
        $this->assertEquals($now->copy()->addDays(40), TransferRules::scaleExpiry($expires, 2.0, $now));
        $this->assertSame($expires, TransferRules::scaleExpiry($expires, null, $now));
        $this->assertNull(TransferRules::scaleExpiry(null, 0.5, $now));

        $past = $now->copy()->subDay();
        $this->assertSame($past, TransferRules::scaleExpiry($past, 2.0, $now), 'an expired service gains nothing');
    }

    public function test_clamp_and_label(): void
    {
        $this->assertSame(10.0, TransferRules::clamp(50.0));
        $this->assertSame(0.1, TransferRules::clamp(0.01));
        $this->assertNull(TransferRules::clamp(null));
        $this->assertSame('×۰٫۸', TransferRules::label(0.8));
        $this->assertSame('×۲', TransferRules::label(2.0));
        $this->assertSame('بدون ضریب', TransferRules::label(null));
    }

    public function test_allows_precedence(): void
    {
        $from = new Panel(['meta' => ['no_move_out' => true]]);
        $from->id = 1;
        $to = new Panel(['meta' => ['no_move_in' => true]]);
        $to->id = 2;

        $this->assertFalse(TransferRules::allows($from, $to, null), 'no rule: both flags refuse');
        $this->assertTrue(TransferRules::allows($from, $to, new PanelTransferRule(['allowed' => true])), 'a route outranks the flags');

        $open = new Panel(['meta' => []]);
        $open->id = 3;
        $this->assertFalse(TransferRules::allows($open, (clone $open)->forceFill(['id' => 4]), new PanelTransferRule(['allowed' => false])));
        $this->assertTrue(TransferRules::allows($from, $from, null), 'a sideways move on a no-move-out box is not leaving it');
        $this->assertFalse(TransferRules::allows($to, $to, null), 'same panel still asks the arrival flag');
        $this->assertTrue(TransferRules::allows($open, $open, null), 'a sideways move on an open box is fine');
    }

    public function test_preview_lines(): void
    {
        Carbon::setTestNow('2026-09-26 12:00:00');
        $lines = TransferRules::previewLines(10.0, 0.8, now()->addDays(20)->addMinute(), 0.75);

        $this->assertSame('📊 حجم باقی‌مانده: ۱۰ گیگ ← ۸ گیگ', $lines[0]);
        $this->assertSame('📅 زمان باقی‌مانده: ۲۰ روز ← ۱۵ روز', $lines[1]);
        Carbon::setTestNow();
    }

    public function test_scale_hold_days_rounds_up_and_never_reaches_zero(): void
    {
        $this->assertSame(15, TransferRules::scaleHoldDays(30, 0.5));
        $this->assertSame(4, TransferRules::scaleHoldDays(7, 0.5), '3.5 days held → 4');
        $this->assertSame(1, TransferRules::scaleHoldDays(1, 0.1));
        $this->assertSame(60, TransferRules::scaleHoldDays(30, 2.0));
        $this->assertSame(30, TransferRules::scaleHoldDays(30, null));
        $this->assertNull(TransferRules::scaleHoldDays(null, 0.5));
    }

    public function test_changes_sees_a_held_service(): void
    {
        $this->assertTrue(TransferRules::changes(null, 1.0, null, 30, 0.5), 'the hold shrinks');
        $this->assertFalse(TransferRules::changes(null, 0.5, null, null, 0.5), 'unlimited everything: nothing to scale');
        $this->assertFalse(TransferRules::changes(10.0, 1.0, null, null, 1.0));
        $this->assertTrue(TransferRules::changes(10.0, 0.8, null, null, 1.0));
    }

    public function test_preview_lines_for_a_held_service(): void
    {
        $lines = TransferRules::previewLines(null, 1.0, null, 0.5, 30);

        $this->assertSame('📅 زمان (از اولین اتصال): ۳۰ روز ← ۱۵ روز', $lines[1]);
    }
}
