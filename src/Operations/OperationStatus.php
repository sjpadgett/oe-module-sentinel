<?php

/**
 * How an operational check stands against its limits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Operations;

enum OperationStatus: string
{
    case Ok = 'ok';
    case Breach = 'breach';
    /** OpenEMR has no data for the check, for example no Direct message was ever sent. */
    case NotUsed = 'not_used';
    /** The check could not be carried out, which is never reported as within limits. */
    case Unavailable = 'unavailable';

    public function label(): string
    {
        return match ($this) {
            self::Ok => 'Within limits',
            self::Breach => 'Over the limit',
            self::NotUsed => 'Nothing to check',
            self::Unavailable => 'Could not check',
        };
    }
}
