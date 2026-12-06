<?php

/**
 * Reads the installed revision of each standard terminology.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan\Scanner;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Scan\ScannerInterface;
use OpenEMR\Modules\Sentinel\Scan\SnapshotItem;
use OpenEMR\Modules\Sentinel\Scan\WatchList;

final class TerminologyScanner implements ScannerInterface
{
    public const SCOPE = 'terminology';

    public function scopes(WatchList $watch): array
    {
        return [self::SCOPE];
    }

    public function scan(WatchList $watch): iterable
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `name`, `revision_version`, `revision_date`, `imported_date` FROM `standardized_tables_track` ORDER BY `name`, `imported_date`, `id`',
        ));
        $latest = [];
        foreach ($rows as $row) {
            $latest[RowValue::get($row, 'name') ?? ''] = $row;
        }
        foreach ($latest as $name => $row) {
            yield SnapshotItem::fromContent(
                SourceType::Terminology,
                self::SCOPE,
                $name,
                RowValue::pick($row, ['revision_version', 'revision_date']),
            );
        }
    }
}
