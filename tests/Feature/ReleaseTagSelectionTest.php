<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * install.sh and update.sh must pick the newest VERSION TAG, with or without a GitHub Release object
 * behind it: the owner publishes `v0.0.1` as a plain `git tag`, and the Releases API answers 404 for
 * that. This runs the scripts' own tag pipeline (lifted out of the file, so the test cannot drift
 * from it) against a throwaway repository.
 */
class ReleaseTagSelectionTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = sys_get_temp_dir().'/jir-tags-'.bin2hex(random_bytes(4));
        mkdir($this->repo);
        $this->sh('git init -q && git -c user.name=t -c user.email=t@t commit -q --allow-empty -m one', $this->repo);
    }

    protected function tearDown(): void
    {
        $this->sh('rm -rf '.escapeshellarg($this->repo), sys_get_temp_dir());
        parent::tearDown();
    }

    private function sh(string $cmd, string $cwd): string
    {
        $p = Process::fromShellCommandline($cmd, $cwd);
        $p->run();

        return trim($p->getOutput());
    }

    /** The scripts' pipeline: `git ls-remote … | sed … | sort -V … | cut …`, pointed at the temp repo. */
    private function pipeline(string $script): string
    {
        $src = (string) file_get_contents(base_path("scripts/{$script}"));
        $this->assertSame(1, preg_match('/REL_TAG=\$\((git ls-remote --tags --refs [^\n]*\\\\\n(?:[^\n]*\\\\\n)*[^\n]*?)\s*\|\| true\)/', $src, $m), "{$script} has no tag pipeline");

        return preg_replace('/git ls-remote --tags --refs \S+/', 'git ls-remote --tags --refs '.escapeshellarg($this->repo), str_replace("\\\n", ' ', $m[1]));
    }

    private function newest(string $script): string
    {
        return $this->sh('set -o pipefail; '.$this->pipeline($script).' || true', sys_get_temp_dir());
    }

    /** @return list<string> */
    public static function scripts(): array
    {
        return [['install.sh'], ['update.sh']];
    }

    #[DataProvider('scripts')]
    public function test_a_plain_tag_is_enough_and_versions_sort_numerically(string $script): void
    {
        foreach (['v0.0.1', 'v0.0.2', 'v0.0.10', 'nightly', 'v1.0.0-rc1', 'latest'] as $tag) {
            $this->sh("git tag {$tag}", $this->repo);
        }

        $this->assertSame('v0.0.10', $this->newest($script), 'v0.0.10 is newer than v0.0.2, and pre-releases / words never win');
    }

    #[DataProvider('scripts')]
    public function test_no_version_tag_means_no_answer_so_the_script_falls_back(string $script): void
    {
        $this->sh('git tag nightly', $this->repo);

        $this->assertSame('', $this->newest($script));
    }

    #[DataProvider('scripts')]
    public function test_a_mix_of_v_prefixed_and_bare_tags_compares_the_numbers(string $script): void
    {
        foreach (['v0.0.10', '2.0.0'] as $tag) {
            $this->sh("git tag {$tag}", $this->repo);
        }

        $this->assertSame('2.0.0', $this->newest($script));
    }
}
