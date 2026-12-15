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

    public const COLUMNS = [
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
        // Who a rule applies to, and when it falls due. Kept as text so a reviewer sees what changed.
        $filters = $this->describedByRule(
            'SELECT `id`, `include_flag`, `required_flag`, `method`, `method_detail`, `value` FROM `rule_filter` ORDER BY `id`, `method`, `method_detail`, `value`, `include_flag`, `required_flag`',
            self::describeFilter(...),
        );
        $reminders = $this->describedByRule(
            'SELECT `id`, `method`, `method_detail`, `value` FROM `rule_reminder` ORDER BY `id`, `method`, `method_detail`, `value`',
            static fn (array $row): string => self::joined($row, ['method', 'method_detail', 'value']),
        );
        foreach ($rules as $row) {
            $id = RowValue::get($row, 'id') ?? '';
            $content = RowValue::pick($row, self::COLUMNS);
            $content['targets'] = $targets[$id] ?? null;
            $content['actions'] = $actions[$id] ?? null;
            $content['filters'] = $filters[$id] ?? null;
            $content['reminders'] = $reminders[$id] ?? null;
            yield SnapshotItem::fromContent(SourceType::ClinicalRule, self::SCOPE, $id, $content);
        }
    }

    /**
     * @param array<mixed> $row
     */
    public static function describeFilter(array $row): string
    {
        return (RowValue::get($row, 'include_flag') === '1' ? 'include' : 'exclude')
            . (RowValue::get($row, 'required_flag') === '1' ? ', required: ' : ', optional: ')
            . self::joined($row, ['method', 'method_detail', 'value']);
    }

    /**
     * @param array<mixed> $row
     * @param list<string> $columns
     */
    private static function joined(array $row, array $columns): string
    {
        return implode(' ', array_filter(RowValue::pick($row, $columns), static fn (?string $v): bool => $v !== null && $v !== ''));
    }

    /**
     * The rows of each rule, one line per row.
     *
     * @param \Closure(array<mixed>): string $describe
     * @return array<string, string>
     */
    private function describedByRule(string $sql, \Closure $describe): array
    {
        $out = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords($sql)) as $row) {
            $id = RowValue::get($row, 'id') ?? '';
            $out[$id] = (isset($out[$id]) ? $out[$id] . "\n" : '') . $describe($row);
        }
        return $out;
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
