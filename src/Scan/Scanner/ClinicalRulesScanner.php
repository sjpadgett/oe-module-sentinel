<?php

/**
 * Reads clinical decision rules, their targets and actions.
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

final class ClinicalRulesScanner implements ScannerInterface
{
    public const SCOPE = 'clinical_rule';

    private const COLUMNS = [
        'active_alert_flag', 'passive_alert_flag', 'patient_reminder_flag', 'cqm_flag', 'amc_flag',
        'developer', 'funding_source', 'bibliographic_citation', 'release_version', 'web_reference',
    ];

    public function scopes(WatchList $watch): array
    {
        return [self::SCOPE];
    }

    public function scan(WatchList $watch): iterable
    {
        $rules = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `id`, `' . implode('`, `', self::COLUMNS) . '` FROM `clinical_rules` WHERE `pid` = 0 ORDER BY `id`',
        ));
        $targets = $this->hashedByRule('SELECT * FROM `rule_target` ORDER BY `id`, `group_id`, `method`, `value`');
        $actions = $this->hashedByRule('SELECT * FROM `rule_action` ORDER BY `id`, `group_id`, `category`, `item`');
        foreach ($rules as $row) {
            $id = RowValue::get($row, 'id') ?? '';
            $content = RowValue::pick($row, self::COLUMNS);
            $content['targets'] = $targets[$id] ?? null;
            $content['actions'] = $actions[$id] ?? null;
            yield SnapshotItem::fromContent(SourceType::ClinicalRule, self::SCOPE, $id, $content);
        }
    }

    /**
     * One hash per rule ID over all rows the query returns for it.
     *
     * @return array<string, string>
     */
    private function hashedByRule(string $sql): array
    {
        $grouped = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords($sql)) as $row) {
            $id = RowValue::get($row, 'id') ?? '';
            $grouped[$id][] = $row;
        }
        $out = [];
        foreach ($grouped as $id => $rows) {
            $out[$id] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        return $out;
    }
}
