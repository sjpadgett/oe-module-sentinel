<?php

/**
 * Reports on a GitHub pull request from inside OpenEMR, against the rule packs
 * this site has approved.
 *
 * The command-line report (bin/pr-impact.php) reads a git checkout and the
 * packs in the module; this one reads GitHub and the packs the site uses, so
 * the report matches what the site's own scans watch.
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
use OpenEMR\Modules\Sentinel\Rules\RulePack;

final readonly class PullRequestReviewer
{
    public function __construct(
        private GitHubClient $github,
        private ReviewImpact $impact,
    ) {
    }

    /**
     * @param list<RulePack> $packs      the packs approved on this site, for its enabled modes
     * @param list<RulePack> $unapproved packs of the enabled modes whose current version is not approved, so not checked
     * @throws GitHubException
     */
    public function review(string $repository, int $number, array $packs, \DateTimeImmutable $now, array $unapproved = []): PullRequestReview
    {
        $pr = $this->github->pullRequest($repository, $number);
        $files = $pr->files;
        $read = fn (string $path): array => [
            'before' => ($files[$path] ?? null) === ChangeKind::Added ? '' : $this->github->read($pr->repository, $pr->mergeBase, $path),
            'after' => ($files[$path] ?? null) === ChangeKind::Removed ? '' : $this->github->read($pr->headRepository, $pr->headSha, $path),
        ];
        $report = $this->impact->analyse($files, $read, $packs, $now);
        return new PullRequestReview($pr, $report, MarkdownReport::render($report, self::intro($pr, $unapproved)));
    }

    /**
     * Lines naming the pull request and the packs, for the top of the report.
     *
     * @param list<RulePack> $unapproved
     * @return list<string>
     */
    private static function intro(GitHubPullRequest $pr, array $unapproved): array
    {
        $lines = [
            sprintf(
                '**Pull request:** [%s#%d](%s) %s by %s, at commit %s (%s).',
                $pr->repository,
                $pr->number,
                $pr->url(),
                MarkdownReport::code($pr->title),
                MarkdownReport::code($pr->author),
                MarkdownReport::code(substr($pr->headSha, 0, 12)),
                $pr->state,
            ),
            '',
            '**Rule packs:** the versions approved on this OpenEMR site, for its enabled modes.',
            '',
        ];
        if ($unapproved !== []) {
            $lines[] = '**Not checked:** ' . implode(', ', array_map(static fn (RulePack $p): string => $p->name . ' v' . $p->version, $unapproved)) . ', waiting for approval on this site.';
            $lines[] = '';
        }
        if ($pr->truncated) {
            $lines[] = '**Incomplete.** GitHub lists only the first 3,000 files of a pull request; the rest were not checked.';
            $lines[] = '';
        }
        return $lines;
    }
}
