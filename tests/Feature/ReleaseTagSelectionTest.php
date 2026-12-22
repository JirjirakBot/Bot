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

    /**
     * update.sh's whole choice, run in a clone that is one commit behind a release while the branch has
     * moved on past it. With $offline, asking the remote for its tags fails.
     *
     * @return array{0: string, 1: string} [the tag or branch it chose, everything it said]
     */
    private function chosenByUpdate(bool $tagged, bool $offline): array
    {
        $commit = 'git -c user.name=t -c user.email=t@t commit -q --allow-empty -m ';
        $clone = $this->repo.'/clone';
        $this->sh('git branch -M main && git clone -q . '.escapeshellarg($clone), $this->repo);
        $this->sh($commit.'release'.($tagged ? ' && git tag v0.0.9' : '').' && '.$commit.'unreleased', $this->repo);

        $src = (string) file_get_contents(base_path('scripts/update.sh'));
        $from = strpos($src, 'git fetch --quiet --tags --force origin "$BRANCH"');
        $to = strpos($src, 'say "updating to ${TARGET_DESC}');
        $this->assertTrue($from !== false && $to > $from, 'update.sh no longer has the part this test runs');

        $git = $offline ? 'git() { [[ $1 == ls-remote ]] && return 128; command git "$@"; }'."\n" : '';
        file_put_contents($this->repo.'/choose.sh', "set -Eeuo pipefail\n".$git
            .'curl() { return 22; }; say() { echo "$*"; }; warn() { echo "$*"; }; die() { echo "DIED $*"; exit 1; }'."\n"
            ."BRANCH=main; BRANCH_FORCED=''; FROM_SHA=\$(git rev-parse HEAD)\n"
            .substr($src, $from, $to - $from).'echo "CHOSE $(git log -1 --format=%s "$TO_SHA")"'."\n");
        $out = $this->sh('bash ../choose.sh 2>&1', $clone);

        return [preg_match('/^CHOSE (.*)$/m', $out, $m) ? $m[1] : '', $out];
    }

    public function test_an_update_installs_the_release_and_not_what_came_after_it_on_the_branch(): void
    {
        $this->assertSame('release', $this->chosenByUpdate(tagged: true, offline: false)[0]);
    }

    public function test_a_failed_tag_lookup_still_installs_the_release(): void
    {
        $this->assertSame('release', $this->chosenByUpdate(tagged: true, offline: true)[0]);
    }

    public function test_an_update_that_cannot_tell_whether_there_is_a_release_changes_nothing(): void
    {
        [$chosen, $said] = $this->chosenByUpdate(tagged: false, offline: true);

        $this->assertSame('', $chosen);
        $this->assertStringContainsString('DIED could not read the list of releases', $said);
    }

    public function test_a_repository_with_no_release_at_all_uses_the_branch(): void
    {
        $this->assertSame('unreleased', $this->chosenByUpdate(tagged: false, offline: false)[0]);
    }
}
