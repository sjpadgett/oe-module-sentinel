<?php

/**
 * A scanner reads one kind of source and reports its current items.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan;

interface ScannerInterface
{
    /**
     * Scopes this scanner covers for the given watch list. A scope with no items
     * still counts as scanned, so an empty list that later gains options is a change.
     *
     * @return list<string>
     */
    public function scopes(WatchList $watch): array;

    /**
     * @return iterable<SnapshotItem>
     */
    public function scan(WatchList $watch): iterable;
}
