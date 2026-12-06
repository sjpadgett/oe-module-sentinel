<?php

/**
 * How a readiness check is evaluated.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\Readiness;

enum CheckMethod: string
{
    /** Sentinel verifies it from OpenEMR's data. */
    case Auto = 'auto';
    /** A named person confirms it, with evidence and an expiry date. */
    case Attest = 'attest';
    /** Needs another piece of work before it can be checked. */
    case Depends = 'depends';

    public function label(): string
    {
        return match ($this) {
            self::Auto => 'Auto',
            self::Attest => 'Attest',
            self::Depends => 'Depends',
        };
    }
}
