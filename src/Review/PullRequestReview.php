<?php

/**
 * A pull request and what Sentinel found in it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Review;

final readonly class PullRequestReview
{
    public function __construct(
        public GitHubPullRequest $pullRequest,
        public ReviewReport $report,
        public string $markdown,
    ) {
    }
}
