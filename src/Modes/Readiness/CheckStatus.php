<?php

/**
 * Outcome of a readiness check.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\Readiness;

enum CheckStatus: string
{
    case Met = 'met';
    case Partial = 'partial';
    case Gap = 'gap';
    case NotChecked = 'not_checked';

    public function label(): string
    {
        return match ($this) {
            self::Met => 'Met',
            self::Partial => 'Partial',
            self::Gap => 'Gap',
            self::NotChecked => 'Not checked',
        };
    }
}
