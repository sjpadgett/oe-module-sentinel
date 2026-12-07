<?php

/**
 * What caused a scan to run.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Domain;

enum ScanTrigger: string
{
    case Scheduled = 'scheduled';
    case Manual = 'manual';
    case PreUpgrade = 'pre_upgrade';
    case PostUpgrade = 'post_upgrade';
    case CodeImport = 'code_import';
    case Impact = 'impact';

    /**
     * Attribution given to changes found by a scan of this kind when nothing better is known.
     */
    public function defaultAttribution(): string
    {
        return match ($this) {
            self::PreUpgrade, self::PostUpgrade => 'upgrade',
            self::CodeImport => 'import',
            self::Impact => 'predicted',
            self::Scheduled, self::Manual => 'unknown',
        };
    }
}
