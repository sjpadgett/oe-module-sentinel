<?php

/**
 * Likelihood of harm, as used in the DCB0129/DCB0160 risk matrix.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Domain;

enum Likelihood: string
{
    case VeryLow = 'very_low';
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case VeryHigh = 'very_high';

    /**
     * Row index in the risk matrix, 0 (very low) to 4 (very high).
     */
    public function index(): int
    {
        return match ($this) {
            self::VeryLow => 0,
            self::Low => 1,
            self::Medium => 2,
            self::High => 3,
            self::VeryHigh => 4,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::VeryLow => 'Very low',
            self::Low => 'Low',
            self::Medium => 'Medium',
            self::High => 'High',
            self::VeryHigh => 'Very high',
        };
    }
}
