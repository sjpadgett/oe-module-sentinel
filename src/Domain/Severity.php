<?php

/**
 * Severity of harm, as used in the DCB0129/DCB0160 risk matrix.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Domain;

enum Severity: string
{
    case Minor = 'minor';
    case Significant = 'significant';
    case Considerable = 'considerable';
    case Major = 'major';
    case Catastrophic = 'catastrophic';

    /**
     * Column index in the risk matrix, 0 (minor) to 4 (catastrophic).
     */
    public function index(): int
    {
        return match ($this) {
            self::Minor => 0,
            self::Significant => 1,
            self::Considerable => 2,
            self::Major => 3,
            self::Catastrophic => 4,
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
