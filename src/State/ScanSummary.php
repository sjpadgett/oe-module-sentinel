<?php

/**
 * Counts from one scan run.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\State;

final class ScanSummary
{
    public int $itemsScanned = 0;
    public int $scopesInitialised = 0;
    public int $changesFound = 0;
    public int $findingsRaised = 0;
}
