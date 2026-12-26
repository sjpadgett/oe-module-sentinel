<?php

/**
 * A pull request as GitHub describes it: its commits and the files it changes.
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

final readonly class GitHubPullRequest
{
    /**
     * @param string                    $repository     owner/name the pull request was opened against
     * @param string                    $headRepository owner/name holding the head commit; the base repository when the fork is gone
     * @param string                    $mergeBase      where the branch left its base, or the base commit when GitHub could not say
     * @param array<string, ChangeKind> $files          by path; a rename is a removal and an addition
     * @param bool                      $truncated      GitHub lists at most 3,000 files, so the rest were not checked
     */
    public function __construct(
        public string $repository,
        public int $number,
        public string $title,
        public string $author,
        public string $state,
        public string $headRepository,
        public string $headSha,
        public string $mergeBase,
        public array $files,
        public bool $truncated,
    ) {
    }

    public function url(): string
    {
        return 'https://github.com/' . $this->repository . '/pull/' . $this->number;
    }
}
