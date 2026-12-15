<?php

/**
 * Reads a change from a git repository.
 *
 * Only git's object store is read. Nothing is checked out and no code from the
 * change is run, so a pull request from a stranger is safe to report on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Review;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use Symfony\Component\Process\Process;

final readonly class GitRepository
{
    public function __construct(private string $directory)
    {
    }

    /**
     * The commit a branch, tag or SHA names.
     *
     * @throws GitException when it names none
     */
    public function commit(string $revision): string
    {
        return trim($this->git(['rev-parse', '--verify', '--end-of-options', $revision . '^{commit}']));
    }

    /**
     * Fetch a GitHub pull request's head commit, without creating a branch.
     *
     * @throws GitException
     */
    public function fetchPullRequest(string $remote, int $number): string
    {
        $this->git(['fetch', '--quiet', '--no-tags', '--end-of-options', $remote, 'pull/' . $number . '/head']);
        return $this->commit('FETCH_HEAD');
    }

    /**
     * Where a branch left its base, or the base itself in a shallow clone that does not hold it.
     */
    public function mergeBase(string $base, string $head): string
    {
        try {
            return trim($this->git(['merge-base', $base, $head]));
        } catch (GitException) {
            return $base;
        }
    }

    /**
     * Files that differ between two commits. A rename is a removal and an addition.
     *
     * @return array<string, ChangeKind> by path
     * @throws GitException
     */
    public function changedFiles(string $from, string $to): array
    {
        $parts = explode("\0", $this->git(['diff', '--no-renames', '--no-ext-diff', '--name-status', '-z', $from, $to, '--']));
        $out = [];
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $out[$parts[$i + 1]] = match ($parts[$i]) {
                'A' => ChangeKind::Added,
                'D' => ChangeKind::Removed,
                default => ChangeKind::Modified,
            };
        }
        return $out;
    }

    /**
     * A file's content at a commit.
     *
     * @throws GitException
     */
    public function read(string $commit, string $path): string
    {
        return $this->git(['cat-file', 'blob', $commit . ':' . $path]);
    }

    /**
     * @param list<string> $arguments
     * @throws GitException
     */
    private function git(array $arguments): string
    {
        $process = new Process(['git', '-C', $this->directory, ...$arguments], timeout: null);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new GitException('git ' . $arguments[0] . ' failed: ' . trim($process->getErrorOutput()));
        }
        return $process->getOutput();
    }
}
