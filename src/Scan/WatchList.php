<?php

/**
 * What the scanners should look at, derived from the approved rule packs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan;

final readonly class WatchList
{
    /**
     * @param list<string> $listIds    list_options list IDs
     * @param list<string> $globals    global setting names
     * @param list<string> $layoutForms layout form IDs (e.g. DEM)
     */
    public function __construct(
        public array $listIds = [],
        public array $globals = [],
        public array $layoutForms = [],
    ) {
    }
}
