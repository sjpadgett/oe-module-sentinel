<?php

/**
 * Pull request reports run from OpenEMR, kept in mod_sentinel_pr_report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Review;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;

final readonly class PullRequestReportRepository
{
    private const LIST_COLUMNS = ['id', 'repository', 'pr_number', 'title', 'author', 'pr_state', 'head_sha', 'files_changed', 'rules_found', 'created_by', 'created_at', 'comment_url', 'commented_by', 'commented_at'];

    public function save(PullRequestReview $review, int $userId, \DateTimeImmutable $now): int
    {
        $pr = $review->pullRequest;
        return QueryUtils::sqlInsert(
            'INSERT INTO `mod_sentinel_pr_report` (`repository`, `pr_number`, `title`, `author`, `pr_state`, `head_sha`, `merge_base`, `files_changed`, `rules_found`, `packs`, `report_json`, `markdown`, `created_by`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $pr->repository,
                $pr->number,
                mb_substr($pr->title, 0, 255),
                mb_substr($pr->author, 0, 64),
                $pr->state,
                $pr->headSha,
                $pr->mergeBase,
                $review->report->files,
                count($review->report->rules),
                mb_substr(implode(', ', array_map(static fn (RulePack $p): string => $p->name . ' v' . $p->version, $review->report->packs)), 0, 1000),
                $review->report->toJson(),
                $review->markdown,
                $userId,
                $now->format('Y-m-d H:i:s'),
            ],
        );
    }

    /**
     * The latest reports, newest first, without their content.
     *
     * @return list<array<string, ?string>>
     */
    public function latest(int $limit = 100): array
    {
        return array_map(
            static fn (array $row): array => RowValue::pick($row, self::LIST_COLUMNS),
            RowValue::rows(QueryUtils::fetchRecords('SELECT `' . implode('`, `', self::LIST_COLUMNS) . '` FROM `mod_sentinel_pr_report` ORDER BY `id` DESC LIMIT ' . max(1, $limit))),
        );
    }

    /**
     * The latest report on each of these pull requests, by number.
     *
     * @param list<int> $numbers
     * @return array<int, array<string, ?string>>
     */
    public function latestFor(string $repository, array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }
        $out = [];
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `' . implode('`, `', self::LIST_COLUMNS) . '` FROM `mod_sentinel_pr_report` WHERE `repository` = ? AND `pr_number` IN (' . implode(', ', array_fill(0, count($numbers), '?')) . ') ORDER BY `id`',
            [$repository, ...$numbers],
        ));
        foreach ($rows as $row) {
            $out[(int) (RowValue::get($row, 'pr_number') ?? '0')] = RowValue::pick($row, self::LIST_COLUMNS);
        }
        return $out;
    }

    public function markCommented(int $id, string $url, int $userId, \DateTimeImmutable $now): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `mod_sentinel_pr_report` SET `comment_url` = ?, `commented_by` = ?, `commented_at` = ? WHERE `id` = ?',
            [mb_substr($url, 0, 255), $userId, $now->format('Y-m-d H:i:s'), $id],
        );
    }

    /**
     * One report with its content: `report` is the decoded JSON report.
     *
     * @return ?array{row: array<string, ?string>, report: array<mixed>}
     */
    public function get(int $id): ?array
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords('SELECT * FROM `mod_sentinel_pr_report` WHERE `id` = ?', [$id]));
        if ($rows === []) {
            return null;
        }
        $row = RowValue::pick($rows[0], [...self::LIST_COLUMNS, 'merge_base', 'packs', 'markdown', 'report_json']);
        try {
            $report = json_decode($row['report_json'] ?? '', true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $report = [];
        }
        unset($row['report_json']);
        return ['row' => $row, 'report' => is_array($report) ? $report : []];
    }
}
