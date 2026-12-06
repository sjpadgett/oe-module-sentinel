<?php

/**
 * The 5x5 severity by likelihood risk matrix commonly used with DCB0129 and DCB0160.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Workflow;

use OpenEMR\Modules\Sentinel\Domain\Likelihood;
use OpenEMR\Modules\Sentinel\Domain\Severity;

final class RiskMatrix
{
    /**
     * Rows by likelihood (very low first), columns by severity (minor first).
     */
    private const MATRIX = [
        [1, 1, 2, 2, 3],
        [1, 2, 2, 3, 4],
        [2, 2, 3, 3, 4],
        [2, 3, 3, 4, 5],
        [3, 4, 4, 5, 5],
    ];

    public static function rating(Severity $severity, Likelihood $likelihood): int
    {
        return self::MATRIX[$likelihood->index()][$severity->index()];
    }

    /**
     * Ratings 4 and 5 are unacceptable: controls are needed before use.
     */
    public static function isAcceptable(int $rating): bool
    {
        return $rating <= 3;
    }

    /**
     * Rating 3 is undesirable and may only be accepted with a written reason.
     */
    public static function needsJustification(int $rating): bool
    {
        return $rating === 3;
    }

    public static function describe(int $rating): string
    {
        return match (true) {
            $rating <= 1 => 'Acceptable',
            $rating === 2 => 'Acceptable; reduce further if easy',
            $rating === 3 => 'Undesirable; accept only with a written reason',
            default => 'Unacceptable; controls needed before use',
        };
    }

    /**
     * The full matrix for display, rows from very high likelihood down.
     *
     * @return list<array{likelihood: Likelihood, ratings: list<int>}>
     */
    public static function table(): array
    {
        $rows = [];
        foreach (array_reverse(Likelihood::cases()) as $likelihood) {
            $ratings = [];
            foreach (Severity::cases() as $severity) {
                $ratings[] = self::rating($severity, $likelihood);
            }
            $rows[] = ['likelihood' => $likelihood, 'ratings' => $ratings];
        }
        return $rows;
    }
}
