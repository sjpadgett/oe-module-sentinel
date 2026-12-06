<?php

/**
 * Reads watched global settings.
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

final class GlobalsScanner implements ScannerInterface
{
    public const SCOPE = 'global';

    public function scopes(WatchList $watch): array
    {
        return $watch->globals === [] ? [] : [self::SCOPE];
    }

    public function scan(WatchList $watch): iterable
    {
        if ($watch->globals === []) {
            return;
        }
        $placeholders = implode(', ', array_fill(0, count($watch->globals), '?'));
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            "SELECT `gl_name`, `gl_index`, `gl_value` FROM `globals` WHERE `gl_name` IN ($placeholders) ORDER BY `gl_name`, `gl_index`",
            $watch->globals,
        ));
        $values = [];
        foreach ($rows as $row) {
            $name = RowValue::get($row, 'gl_name') ?? '';
            $values[$name][] = RowValue::get($row, 'gl_value') ?? '';
        }
        foreach ($values as $name => $list) {
            yield SnapshotItem::fromContent(
                SourceType::GlobalSetting,
                self::SCOPE,
                $name,
                ['value' => implode('|', $list)],
            );
        }
    }
}
