<?php

/**
 * Stores the latest result of each operational check.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Operations;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;

final class OperationRepository
{
    /**
     * @return array<string, OperationResult> keyed by rule ID
     */
    public function latest(ModeId $mode): array
    {
        $out = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT * FROM `mod_sentinel_operation` WHERE `mode` = ?', [$mode->value], true)) as $row) {
            $status = OperationStatus::tryFrom(RowValue::get($row, 'status') ?? '');
            if ($status === null) {
                continue;
            }
            $out[RowValue::get($row, 'rule_id') ?? ''] = new OperationResult(
                $status,
                (int) (RowValue::get($row, 'item_count') ?? '0'),
                RowValue::get($row, 'oldest'),
                RowValue::get($row, 'detail') ?? '',
                RowValue::get($row, 'checked_at') ?? '',
                RowValue::get($row, 'breach_since'),
                (int) (RowValue::get($row, 'raised_count') ?? '0'),
            );
        }
        return $out;
    }

    public function save(ModeId $mode, string $ruleId, OperationResult $result): void
    {
        QueryUtils::sqlStatementThrowException(
            'REPLACE INTO `mod_sentinel_operation` (`mode`, `rule_id`, `status`, `item_count`, `oldest`, `detail`, `checked_at`, `breach_since`, `raised_count`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$mode->value, $ruleId, $result->status->value, $result->count, $result->oldest, $result->detail, $result->checkedAt, $result->breachSince, $result->raisedCount],
            true,
        );
    }
}
