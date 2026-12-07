<?php

/**
 * Criterion re-test results attached to US ONC findings.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UsOnc;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;

final class TestResultRepository
{
    public function add(int $findingId, string $criterion, TestTool $tool, string $toolVersion, TestOutcome $outcome, string $evidence, string $runAt, int $userId, \DateTimeImmutable $now): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `mod_sentinel_test_result` (`finding_id`, `criterion`, `tool`, `tool_version`, `outcome`, `evidence`, `run_at`, `recorded_by`, `recorded_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$findingId, $criterion, $tool->value, $toolVersion, $outcome->value, $evidence, $runAt, $userId, $now->format('Y-m-d H:i:s')],
        );
    }

    /**
     * Results for one finding, oldest first.
     *
     * @return list<TestResult>
     */
    public function forFinding(int $findingId): array
    {
        return array_map(self::hydrate(...), RowValue::rows(QueryUtils::fetchRecords(
            'SELECT * FROM `mod_sentinel_test_result` WHERE `finding_id` = ? ORDER BY `id`',
            [$findingId],
        )));
    }

    /**
     * Results recorded in a period, for the Real World Testing and change reports.
     *
     * @return list<TestResult>
     */
    public function recordedBetween(string $from, string $to): array
    {
        return array_map(self::hydrate(...), RowValue::rows(QueryUtils::fetchRecords(
            'SELECT * FROM `mod_sentinel_test_result` WHERE `recorded_at` >= ? AND `recorded_at` <= ? ORDER BY `id`',
            [$from, $to],
        )));
    }

    /**
     * @param array<mixed> $row
     */
    private static function hydrate(array $row): TestResult
    {
        return new TestResult(
            (int) (RowValue::get($row, 'id') ?? '0'),
            (int) (RowValue::get($row, 'finding_id') ?? '0'),
            RowValue::get($row, 'criterion') ?? '',
            TestTool::tryFrom(RowValue::get($row, 'tool') ?? '') ?? TestTool::Manual,
            RowValue::get($row, 'tool_version') ?? '',
            TestOutcome::tryFrom(RowValue::get($row, 'outcome') ?? '') ?? TestOutcome::Fail,
            RowValue::get($row, 'evidence') ?? '',
            RowValue::get($row, 'run_at') ?? '',
            (int) (RowValue::get($row, 'recorded_by') ?? '0'),
            RowValue::get($row, 'recorded_at') ?? '',
        );
    }
}
