<?php

/**
 * Reads watched form layouts from layout_options.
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

final class LayoutScanner implements ScannerInterface
{
    private const COLUMNS = ['title', 'group_id', 'data_type', 'list_id', 'uor', 'edit_options'];

    public static function scope(string $formId): string
    {
        return 'layout:' . $formId;
    }

    public function scopes(WatchList $watch): array
    {
        return array_map(self::scope(...), $watch->layoutForms);
    }

    public function scan(WatchList $watch): iterable
    {
        foreach ($watch->layoutForms as $formId) {
            $rows = RowValue::rows(QueryUtils::fetchRecords(
                'SELECT `field_id`, `' . implode('`, `', self::COLUMNS) . '` FROM `layout_options` WHERE `form_id` = ? ORDER BY `field_id`',
                [$formId],
            ));
            foreach ($rows as $row) {
                $fieldId = RowValue::get($row, 'field_id') ?? '';
                yield SnapshotItem::fromContent(
                    SourceType::Layout,
                    self::scope($formId),
                    $formId . '/' . $fieldId,
                    RowValue::pick($row, self::COLUMNS),
                );
            }
        }
    }
}
