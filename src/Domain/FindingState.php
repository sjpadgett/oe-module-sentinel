<?php

/**
 * Review states of a finding.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Domain;

enum FindingState: string
{
    case Open = 'open';
    case Assessed = 'assessed';
    case Mitigated = 'mitigated';
    case Accepted = 'accepted';
    case NotHazard = 'not_hazard';
    case SignedOff = 'signed_off';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Assessed => 'Assessed',
            self::Mitigated => 'Mitigated',
            self::Accepted => 'Accepted',
            self::NotHazard => 'Not a hazard',
            self::SignedOff => 'Signed off',
        };
    }

    /**
     * States a finding may move to from this one.
     *
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Open => [self::Assessed, self::NotHazard],
            self::Assessed => [self::Mitigated, self::Accepted],
            self::Mitigated => [self::Accepted, self::SignedOff],
            self::Accepted => [self::SignedOff],
            self::NotHazard => [self::SignedOff],
            self::SignedOff => [],
        };
    }

    /**
     * True once a CSO has signed the finding off; it is then a locked hazard log entry.
     */
    public function isClosed(): bool
    {
        return $this === self::SignedOff;
    }
}
