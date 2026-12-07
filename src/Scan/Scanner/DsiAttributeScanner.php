<?php

/**
 * Reads the source attributes recorded for external and predictive decision
 * support services (HTI-1, 45 CFR 170.315(b)(11)). Keyed client/list/option.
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

final class DsiAttributeScanner implements ScannerInterface
{
    public const SCOPE = 'dsi_attribute';

    public function scopes(WatchList $watch): array
    {
        return [self::SCOPE];
    }

    public function scan(WatchList $watch): iterable
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `client_id`, `list_id`, `option_id`, `clinical_rule_id`, `source_value` FROM `dsi_source_attributes` ORDER BY `client_id`, `list_id`, `option_id`, `id`',
        ));
        foreach ($rows as $row) {
            $key = (RowValue::get($row, 'client_id') ?? '') . '/' . (RowValue::get($row, 'list_id') ?? '') . '/' . (RowValue::get($row, 'option_id') ?? '');
            yield SnapshotItem::fromContent(SourceType::DsiAttribute, self::SCOPE, $key, RowValue::pick($row, ['clinical_rule_id', 'source_value']));
        }
    }
}
