<?php

/**
 * Data for the safety change report, and the record of signed reports.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Reports;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;

final class ReportRepository
{
    /**
     * Scans run in the period.
     *
     * @return list<array<string, ?string>>
     */
    public function scans(string $from, string $to): array
    {
        return array_map(
            static fn (array $row): array => RowValue::pick($row, ['id', 'trigger_kind', 'openemr_version', 'started_at', 'items_scanned', 'changes_found', 'findings_raised', 'status']),
            RowValue::rows(QueryUtils::fetchRecords(
                'SELECT * FROM `mod_sentinel_scan` WHERE `started_at` >= ? AND `started_at` <= ? ORDER BY `id`',
                [$from, $to],
            )),
        );
    }

    /**
     * Number of changes in the period by source and attribution.
     *
     * @return list<array{source: string, attribution: string, n: int}>
     */
    public function changeCounts(string $from, string $to): array
    {
        $out = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `source`, `attribution`, COUNT(*) AS `n` FROM `mod_sentinel_change` WHERE `detected_at` >= ? AND `detected_at` <= ? GROUP BY `source`, `attribution` ORDER BY `source`, `attribution`',
            [$from, $to],
        )) as $row) {
            $out[] = [
                'source' => RowValue::get($row, 'source') ?? '',
                'attribution' => RowValue::get($row, 'attribution') ?? '',
                'n' => (int) (RowValue::get($row, 'n') ?? '0'),
            ];
        }
        return $out;
    }

    public function sign(ReportKind $kind, string $from, string $to, string $version, string $contentSha256, int $userId, string $registration, \DateTimeImmutable $now, SafetySnapshot $snapshot): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO `mod_sentinel_report` (`kind`, `period_from`, `period_to`, `openemr_version`, `content_sha256`, `signed_by`, `signed_at`, `registration`, `snapshot_json`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$kind->value, $from, $to, $version, $contentSha256, $userId, $now->format('Y-m-d H:i:s'), $registration, $snapshot->toJson()],
        );
    }

    /**
     * Signed reports of one kind for an OpenEMR version, with what each covers.
     *
     * @return list<array{signed_at: string, snapshot: ?SafetySnapshot}>
     */
    public function signedReports(ReportKind $kind, string $version): array
    {
        return array_map(
            static fn (array $row): array => ['signed_at' => RowValue::get($row, 'signed_at') ?? '', 'snapshot' => SafetySnapshot::fromJson(RowValue::get($row, 'snapshot_json'))],
            RowValue::rows(QueryUtils::fetchRecords(
                'SELECT `signed_at`, `snapshot_json` FROM `mod_sentinel_report` WHERE `kind` = ? AND `openemr_version` = ? ORDER BY `id`',
                [$kind->value, $version],
            )),
        );
    }

    /**
     * @return list<array<string, ?string>>
     */
    public function signed(): array
    {
        return array_map(
            static fn (array $row): array => RowValue::pick($row, ['id', 'kind', 'period_from', 'period_to', 'openemr_version', 'content_sha256', 'signed_by', 'signed_at', 'registration', 'signer']),
            RowValue::rows(QueryUtils::fetchRecords(
                "SELECT r.*, CONCAT(u.`fname`, ' ', u.`lname`) AS `signer` FROM `mod_sentinel_report` r LEFT JOIN `users` u ON u.`id` = r.`signed_by` ORDER BY r.`id` DESC",
            )),
        );
    }
}
