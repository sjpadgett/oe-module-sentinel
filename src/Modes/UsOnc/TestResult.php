<?php

/**
 * One recorded re-test of a certified criterion.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UsOnc;

final readonly class TestResult
{
    public function __construct(
        public int $id,
        public int $findingId,
        public string $criterion,
        public TestTool $tool,
        public string $toolVersion,
        public TestOutcome $outcome,
        public string $evidence,
        public string $runAt,
        public int $recordedBy,
        public string $recordedAt,
    ) {
    }

    /**
     * The latest result for each criterion.
     *
     * @param list<self> $results oldest first
     * @return array<string, self>
     */
    public static function latestByCriterion(array $results): array
    {
        $out = [];
        foreach ($results as $result) {
            $out[$result->criterion] = $result;
        }
        return $out;
    }
}
