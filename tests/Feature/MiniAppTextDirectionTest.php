<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Server text shown in the mini app keeps space-separated digit groups in reading order.
 *
 * The shop's card-to-card wording carries the card number as «6037 9918 1234 5678». Inside a
 * Persian sentence the browser lays those groups out right to left, so the top-up screen showed
 * the card number backwards. JK.fmt.text now holds such a run in a left-to-right isolate.
 */
class MiniAppTextDirectionTest extends TestCase
{
    private function formatterSource(): string
    {
        return (string) file_get_contents(base_path('resources/js/miniapp-v2/app.js'));
    }

    public function test_the_text_formatter_isolates_space_separated_digit_groups(): void
    {
        $js = $this->formatterSource();

        $this->assertStringContainsString("'\\u2066' + m + '\\u2069'", $js, 'digit groups are not held left-to-right');
        $this->assertSame(
            $js,
            (string) file_get_contents(public_path('js/miniapp-v2/app.js')),
            'the served copy is stale: copy resources/js/miniapp-v2/app.js to public/',
        );
    }

    public function test_a_card_number_inside_persian_text_is_wrapped_and_nothing_else_is(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('node is not installed');
        }

        // Run the formatter itself, lifted out of app.js, on three sentences.
        $script = <<<'JS'
const src = require('fs').readFileSync(process.argv[1], 'utf8');
const FA = src.match(/const FA = '([^']+)'/)[1];
const text = eval('s => ' + src.match(/text: s => ([\s\S]*?),\n  \};/)[1]);
console.log(JSON.stringify([
  text('به کارت 6037 9918 1234 5678 واریز کنید'),
  text('مبلغ 25,000 تومان'),
  text('سفارش 1248 ثبت شد'),
]));
JS;
        $process = new Process([$node, '-e', $script, base_path('resources/js/miniapp-v2/app.js')]);
        $process->mustRun();
        [$card, $amount, $single] = json_decode(trim($process->getOutput()), true);

        $this->assertSame("به کارت \u{2066}۶۰۳۷ ۹۹۱۸ ۱۲۳۴ ۵۶۷۸\u{2069} واریز کنید", $card);
        $this->assertSame('مبلغ ۲۵٬۰۰۰ تومان', $amount, 'a grouped amount needs no isolate');
        $this->assertSame('سفارش ۱۲۴۸ ثبت شد', $single, 'a lone number is left alone');
    }
}
