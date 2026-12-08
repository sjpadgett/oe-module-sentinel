<?php

/**
 * Stores the last known state of watched items, scan runs and detected changes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\State;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Domain\ScanTrigger;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;
use OpenEMR\Modules\Sentinel\Scan\SnapshotItem;

final class StateRepository
{
    /**
     * Scopes that have been scanned at least once.
     *
     * @return array<string, true>
     */
    public function knownScopes(): array
    {
        $out = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT DISTINCT `scope` FROM `mod_sentinel_state`')) as $row) {
            $out[RowValue::get($row, 'scope') ?? ''] = true;
        }
        $marker = RowValue::rows(QueryUtils::fetchRecords(
            "SELECT `value` FROM `mod_sentinel_setting` WHERE `name` = 'initialised_scopes'",
        ));
        $stored = $marker === [] ? null : RowValue::get($marker[0], 'value');
        if ($stored !== null && $stored !== '') {
            $decoded = json_decode($stored, true);
            if (is_array($decoded)) {
                foreach ($decoded as $scope) {
                    if (is_string($scope)) {
                        $out[$scope] = true;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Remember scopes that were scanned, including empty ones.
     *
     * @param list<string> $scopes
     */
    public function markScopesInitialised(array $scopes): void
    {
        $all = array_keys($this->knownScopes());
        $merged = array_values(array_unique([...$all, ...$scopes]));
        sort($merged);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `mod_sentinel_setting` (`name`, `value`) VALUES ('initialised_scopes', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            [json_encode($merged, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * @return array<string, StateEntry> keyed by item key
     */
    public function load(string $scope): array
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `source`, `scope`, `item_key`, `content_hash`, `content_json` FROM `mod_sentinel_state` WHERE `scope` = ?',
            [$scope],
            true,
        ));
        $out = [];
        foreach ($rows as $row) {
            $source = SourceType::tryFrom(RowValue::get($row, 'source') ?? '');
            if ($source === null) {
                continue;
            }
            $key = RowValue::get($row, 'item_key') ?? '';
            $out[$key] = new StateEntry(
                $source,
                $scope,
                $key,
                RowValue::get($row, 'content_hash') ?? '',
                self::decodeContent(RowValue::get($row, 'content_json')),
            );
        }
        return $out;
    }

    /**
     * Fingerprints of one scope, without content.
     *
     * @return array<string, string> item key => hash
     */
    public function hashes(string $scope): array
    {
        $out = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT `item_key`, `content_hash` FROM `mod_sentinel_state` WHERE `scope` = ?', [$scope])) as $row) {
            $out[RowValue::get($row, 'item_key') ?? ''] = RowValue::get($row, 'content_hash') ?? '';
        }
        return $out;
    }

    public function save(SnapshotItem $item, \DateTimeImmutable $now): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `mod_sentinel_state` (`scope`, `source`, `item_key`, `content_hash`, `content_json`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE `source` = VALUES(`source`), `content_hash` = VALUES(`content_hash`), `content_json` = VALUES(`content_json`), `updated_at` = VALUES(`updated_at`)',
            [
                $item->scope,
                $item->source->value,
                $item->key,
                $item->hash,
                $item->content === null ? null : json_encode($item->content, JSON_THROW_ON_ERROR),
                $now->format('Y-m-d H:i:s'),
            ],
            true,
        );
    }

    /**
     * Store many items at once; used when a scope is scanned for the first time.
     *
     * @param list<SnapshotItem> $items
     */
    public function saveMany(array $items, \DateTimeImmutable $now): void
    {
        foreach (array_chunk($items, 400) as $chunk) {
            $values = [];
            $binds = [];
            foreach ($chunk as $item) {
                $values[] = '(?, ?, ?, ?, ?, ?)';
                array_push(
                    $binds,
                    $item->scope,
                    $item->source->value,
                    $item->key,
                    $item->hash,
                    $item->content === null ? null : json_encode($item->content, JSON_THROW_ON_ERROR),
                    $now->format('Y-m-d H:i:s'),
                );
            }
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `mod_sentinel_state` (`scope`, `source`, `item_key`, `content_hash`, `content_json`, `updated_at`) VALUES ' . implode(', ', $values)
                . ' ON DUPLICATE KEY UPDATE `content_hash` = VALUES(`content_hash`), `content_json` = VALUES(`content_json`), `updated_at` = VALUES(`updated_at`)',
                $binds,
                true,
            );
        }
    }

    public function delete(string $scope, string $key): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `mod_sentinel_state` WHERE `scope` = ? AND `item_key` = ?',
            [$scope, $key],
            true,
        );
    }

    public function startScan(ScanTrigger $trigger, string $version, \DateTimeImmutable $now): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO `mod_sentinel_scan` (`trigger_kind`, `openemr_version`, `started_at`) VALUES (?, ?, ?)',
            [$trigger->value, $version, $now->format('Y-m-d H:i:s')],
        );
    }

    public function finishScan(int $scanId, ScanSummary $summary, string $status, \DateTimeImmutable $now): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `mod_sentinel_scan` SET `finished_at` = ?, `items_scanned` = ?, `scopes_initialised` = ?, `changes_found` = ?, `findings_raised` = ?, `status` = ? WHERE `id` = ?',
            [
                $now->format('Y-m-d H:i:s'),
                $summary->itemsScanned,
                $summary->scopesInitialised,
                $summary->changesFound,
                $summary->findingsRaised,
                $status,
                $scanId,
            ],
        );
    }

    /**
     * Start time of the last completed scan, used to bound audit-log attribution.
     *
     * Only full scans count (ScanTrigger::isFull): a save scan reads only what
     * was saved, and an impact run reads nothing from the site, so changes made
     * elsewhere before them are still unattributed.
     */
    public function lastScanStartedAt(): ?string
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            "SELECT `started_at` FROM `mod_sentinel_scan` WHERE `status` = 'complete' AND `trigger_kind` NOT IN (?, ?) ORDER BY `id` DESC LIMIT 1",
            ScanTrigger::partialValues(),
        ));
        return $rows === [] ? null : RowValue::get($rows[0], 'started_at');
    }

    public function recordChange(int $scanId, Change $change, ?int $actorUserId, string $attribution, \DateTimeImmutable $now): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO `mod_sentinel_change` (`scan_id`, `scope`, `source`, `item_key`, `change_kind`, `changed_fields`, `before_json`, `after_json`, `actor_user_id`, `attribution`, `detected_at`)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $scanId,
                $change->scope,
                $change->source->value,
                $change->key,
                $change->kind->value,
                json_encode($change->changedFields, JSON_THROW_ON_ERROR),
                $change->before === null ? null : json_encode($change->before, JSON_THROW_ON_ERROR),
                $change->after === null ? null : json_encode($change->after, JSON_THROW_ON_ERROR),
                $actorUserId,
                $attribution,
                $now->format('Y-m-d H:i:s'),
            ],
        );
    }

    /**
     * @return ?array<string, ?string>
     */
    public static function decodeContent(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return null;
        }
        $out = [];
        foreach ($decoded as $field => $value) {
            $out[(string) $field] = is_scalar($value) ? (string) $value : null;
        }
        return $out;
    }
}
