<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A migration that `use`s an App class this edition deleted is a fatal the moment it runs on a database
 * that already has rows (the crypto-cap migration called CryptoShop::put for every shop). Docblock mentions
 * are fine; only real `use App\…;` imports are checked.
 */
class MigrationsUseOnlyExistingClassesTest extends TestCase
{
    public function test_every_app_class_a_migration_imports_exists(): void
    {
        $root = dirname(__DIR__, 2);
        $missing = [];

        foreach (glob($root.'/database/migrations/*.php') as $file) {
            preg_match_all('/^use (App\\\\[A-Za-z0-9_\\\\]+);/m', file_get_contents($file), $m);
            foreach ($m[1] as $class) {
                if (! file_exists($root.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php')) {
                    $missing[] = basename($file).' → '.$class;
                }
            }
        }

        $this->assertSame([], $missing, 'migrations import classes that no longer exist');
    }
}
