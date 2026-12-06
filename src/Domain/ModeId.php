<?php

/**
 * Assurance modes. Base is always on; the others are enabled per site.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Domain;

enum ModeId: string
{
    case Base = 'base';
    case UkEu = 'uk_eu';
    case UsOnc = 'us_onc';

    public function label(): string
    {
        return match ($this) {
            self::Base => 'Base',
            self::UkEu => 'UK & EU',
            self::UsOnc => 'US ONC',
        };
    }
}
