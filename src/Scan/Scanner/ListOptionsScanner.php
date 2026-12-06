<?php

/**
 * Reads watched pick lists from list_options.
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

final class ListOptionsScanner implements ScannerInterface
{
    private const COLUMNS = ['title', 'codes', 'notes', 'mapping', 'option_value', 'is_default', 'activity'];

    public static function scope(string $listId): string
    {
        return 'list:' . $listId;
    }

    public function scopes(WatchList $watch): array
    {
        return array_map(self::scope(...), $watch->listIds);
    }

    public function scan(WatchList $watch): iterable
    {
        foreach ($watch->listIds as $listId) {
            $rows = RowValue::rows(QueryUtils::fetchRecords(
                'SELECT `option_id`, `' . implode('`, `', self::COLUMNS) . '` FROM `list_options` WHERE `list_id` = ? ORDER BY `option_id`',
                [$listId],
            ));
            foreach ($rows as $row) {
                $optionId = RowValue::get($row, 'option_id') ?? '';
                yield SnapshotItem::fromContent(
                    SourceType::ListOption,
                    self::scope($listId),
                    $listId . '/' . $optionId,
                    RowValue::pick($row, self::COLUMNS),
                );
            }
        }
    }
}
