<?php

/**
 * One pull request in a GitHub search result.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Review;

final readonly class GitHubSearchHit
{
    /**
     * @param list<string> $labels
     */
    public function __construct(
        public string $repository,
        public int $number,
        public string $title,
        public string $author,
        public string $updatedAt,
        public bool $draft,
        public array $labels,
    ) {
    }
}
