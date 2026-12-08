<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Every `use` in app/ names a class that exists.
 *
 * Written after five files spent an unknown length of time importing
 * `SergiX44\Nutgram\Telegram\Types\Input\InputFile`, which has never existed — the real class is
 * under `Types\Internal`. PHP does not resolve a `use` until something touches the name, so the
 * files parsed, `php -l` was clean, Pint was clean, and the suite was green. The failure only
 * appeared at the moment a customer or an admin pressed the button:
 *
 *   🖼 تصویر QR, the receipt photo sent to admins, the
 *   receipt shown in payment review, and the config file the shop sends.
 *
 * And it appeared as nothing useful, because each of those paths wraps its send in
 * `catch (Throwable)` — so an «Error: Class not found» became «ساخت تصویر QR ممکن نشد» with no
 * trace behind it. That is what took a bug report and a reproduction to find something a single
 * `class_exists()` would have caught the minute it was typed.
 */
class ImportsResolveTest extends TestCase
{
    public function test_every_imported_class_in_the_app_actually_exists(): void
    {
        $missing = [];

        foreach ($this->phpFiles(base_path('app')) as $file) {
            $source = (string) file_get_contents($file);

            // Plain class imports only: `use function` and `use const` name things class_exists()
            // cannot answer for, and a grouped or aliased import still leaves the FQCN in place.
            preg_match_all('/^use\s+(?!function\s|const\s)([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*(?:as\s+\w+)?\s*;/m', $source, $m);

            foreach ($m[1] as $fqcn) {
                if (class_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn) || enum_exists($fqcn)) {
                    continue;
                }

                $missing[] = str_replace(base_path().'/', '', $file).' → '.$fqcn;
            }
        }

        $this->assertSame([], $missing, "These imports name classes that do not exist:\n".implode("\n", $missing));
    }

    /** @return list<string> */
    private function phpFiles(string $dir): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        return $files;
    }
}
