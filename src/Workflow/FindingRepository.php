<?php

/**
 * Reads and writes findings, their controls and their hash-chained history.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Workflow;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Domain\ControlType;
use OpenEMR\Modules\Sentinel\Domain\FindingState;
use OpenEMR\Modules\Sentinel\Domain\Likelihood;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;

final class FindingRepository
{
    public function get(int $id): ?Finding
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords('SELECT * FROM `mod_sentinel_finding` WHERE `id` = ?', [$id]));
        return $rows === [] ? null : self::hydrate($rows[0]);
    }

    /**
     * @param list<FindingState> $states empty for all
     * @return list<Finding>
     */
    public function list(array $states = [], ?string $hazardArea = null, int $limit = 500, ?ModeId $mode = null): array
    {
        $where = [];
        $binds = [];
        if ($mode !== null) {
            $where[] = '`mode` = ?';
            $binds[] = $mode->value;
        }
        if ($states !== []) {
            $where[] = '`state` IN (' . implode(', ', array_fill(0, count($states), '?')) . ')';
            foreach ($states as $state) {
                $binds[] = $state->value;
            }
        }
        if ($hazardArea !== null && $hazardArea !== '') {
            $where[] = '`hazard_area` = ?';
            $binds[] = $hazardArea;
        }
        $sql = 'SELECT * FROM `mod_sentinel_finding`'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY (`due_at` IS NULL), `due_at`, `id` DESC LIMIT ' . max(1, $limit);
        return array_map(self::hydrate(...), RowValue::rows(QueryUtils::fetchRecords($sql, $binds)));
    }

    /**
     * Signed-off and not-yet-signed findings created in a period, for reports.
     *
     * @return list<Finding>
     */
    public function createdBetween(string $from, string $to): array
    {
        return array_map(self::hydrate(...), RowValue::rows(QueryUtils::fetchRecords(
            'SELECT * FROM `mod_sentinel_finding` WHERE `created_at` >= ? AND `created_at` <= ? ORDER BY `id`',
            [$from, $to],
        )));
    }

    /**
     * The most recent finding for the same rule and item, if any.
     */
    public function latestFor(string $ruleId, SourceType $source, string $itemKey): ?Finding
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT * FROM `mod_sentinel_finding` WHERE `rule_id` = ? AND `source` = ? AND `item_key` = ? ORDER BY `id` DESC LIMIT 1',
            [$ruleId, $source->value, $itemKey],
        ));
        return $rows === [] ? null : self::hydrate($rows[0]);
    }

    /**
     * Items named in the history of the findings for a rule and key. A rule that
     * groups items files several under one key.
     *
     * @return list<string>
     */
    public function filedItems(string $ruleId, SourceType $source, string $itemKey): array
    {
        $out = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords(
            'SELECT e.`payload_json` FROM `mod_sentinel_finding_event` AS e INNER JOIN `mod_sentinel_finding` AS f ON f.`id` = e.`finding_id` WHERE f.`rule_id` = ? AND f.`source` = ? AND f.`item_key` = ?',
            [$ruleId, $source->value, $itemKey],
        )) as $row) {
            $payload = json_decode(RowValue::get($row, 'payload_json') ?? '', true);
            $fields = is_array($payload) ? ($payload['fields'] ?? null) : null;
            $item = is_array($fields) ? ($fields['item'] ?? null) : null;
            if (is_string($item)) {
                $out[$item] = true;
            }
        }
        return array_map(strval(...), array_keys($out));
    }

    public static function itemId(string $ruleId, SourceType $source, string $itemKey): string
    {
        return $ruleId . "\n" . $source->value . "\n" . $itemKey;
    }

    /**
     * What has been signed off in a mode.
     *
     * @return array{items: array<string, string>, changes: array<int, array<string, bool>>} items: itemId() => last sign-off time;
     *         changes: change a finding was raised for, or that confirmed a pre-upgrade finding => rule ID => whether it is signed off
     */
    public function reviews(ModeId $mode): array
    {
        $items = [];
        $changes = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `change_id`, `confirmed_change_id`, `rule_id`, `source`, `item_key`, `state`, `signed_off_at` FROM `mod_sentinel_finding` WHERE `mode` = ?',
            [$mode->value],
        )) as $row) {
            $closed = RowValue::get($row, 'state') === FindingState::SignedOff->value;
            $ruleId = RowValue::get($row, 'rule_id') ?? '';
            foreach (['change_id', 'confirmed_change_id'] as $column) {
                $changeId = (int) (RowValue::get($row, $column) ?? '0');
                if ($changeId > 0) {
                    $changes[$changeId][$ruleId] = $closed;
                }
            }
            $source = SourceType::tryFrom(RowValue::get($row, 'source') ?? '');
            if ($closed && $source !== null) {
                $id = self::itemId($ruleId, $source, RowValue::get($row, 'item_key') ?? '');
                $items[$id] = max($items[$id] ?? '', RowValue::get($row, 'signed_off_at') ?? '');
            }
        }
        return ['items' => $items, 'changes' => $changes];
    }

    /**
     * A pre-upgrade finding for the same rule, item and target release that the upgrade has not confirmed yet.
     */
    public function pendingPrediction(string $ruleId, SourceType $source, string $itemKey, string $target): ?Finding
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT * FROM `mod_sentinel_finding` WHERE `rule_id` = ? AND `source` = ? AND `item_key` = ? AND `upgrade_target` = ? AND `confirmed_change_id` IS NULL ORDER BY `id` DESC LIMIT 1',
            [$ruleId, $source->value, $itemKey, $target],
        ));
        return $rows === [] ? null : self::hydrate($rows[0]);
    }

    /**
     * Pre-upgrade findings per target release.
     *
     * @return array<string, array{total: int, confirmed: int, closed: int}>
     */
    public function predictionCounts(): array
    {
        $out = [];
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            "SELECT `upgrade_target`, COUNT(*) AS `total`, SUM(`confirmed_change_id` IS NOT NULL) AS `confirmed`, SUM(`state` IN ('signed_off')) AS `closed` FROM `mod_sentinel_finding` WHERE `upgrade_target` IS NOT NULL GROUP BY `upgrade_target`",
        ));
        foreach ($rows as $row) {
            $out[RowValue::get($row, 'upgrade_target') ?? ''] = [
                'total' => (int) (RowValue::get($row, 'total') ?? '0'),
                'confirmed' => (int) (RowValue::get($row, 'confirmed') ?? '0'),
                'closed' => (int) (RowValue::get($row, 'closed') ?? '0'),
            ];
        }
        return $out;
    }

    /**
     * @param array<string, string|int|null> $values column => value
     */
    public function insert(array $values): int
    {
        $columns = array_keys($values);
        return QueryUtils::sqlInsert(
            'INSERT INTO `mod_sentinel_finding` (`' . implode('`, `', $columns) . '`) VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')',
            array_values($values),
        );
    }

    /**
     * @param array<string, string|int|null> $values column => value
     */
    public function update(int $id, array $values): void
    {
        $sets = array_map(static fn (string $column): string => '`' . $column . '` = ?', array_keys($values));
        QueryUtils::sqlStatementThrowException(
            'UPDATE `mod_sentinel_finding` SET ' . implode(', ', $sets) . ' WHERE `id` = ?',
            [...array_values($values), $id],
        );
    }

    /**
     * Append an event to the finding's history, chained to the previous one.
     *
     * @param array<string, mixed> $fields
     */
    public function appendEvent(int $findingId, ?FindingState $from, FindingState $to, ?int $userId, \DateTimeImmutable $at, array $fields): void
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `hash` FROM `mod_sentinel_finding_event` WHERE `finding_id` = ? ORDER BY `id` DESC LIMIT 1',
            [$findingId],
        ));
        $prevHash = $rows === [] ? HashChain::GENESIS : (RowValue::get($rows[0], 'hash') ?? HashChain::GENESIS);
        $payload = [
            'finding_id' => $findingId,
            'from' => $from?->value,
            'to' => $to->value,
            'user_id' => $userId,
            'at' => $at->format('Y-m-d H:i:s'),
            'fields' => $fields,
        ];
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `mod_sentinel_finding_event` (`finding_id`, `from_state`, `to_state`, `user_id`, `at`, `payload_json`, `prev_hash`, `hash`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $findingId,
                $from?->value,
                $to->value,
                $userId,
                $at->format('Y-m-d H:i:s'),
                json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $prevHash,
                HashChain::hash($prevHash, $payload),
            ],
        );
    }

    /**
     * @return list<array{id: int, from: ?string, to: string, user_id: ?int, at: string, payload: array<string, mixed>, prev_hash: string, hash: string}>
     */
    public function events(int $findingId): array
    {
        $out = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT * FROM `mod_sentinel_finding_event` WHERE `finding_id` = ? ORDER BY `id`', [$findingId])) as $row) {
            $decoded = json_decode(RowValue::get($row, 'payload_json') ?? '', true);
            $payload = [];
            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    $payload[(string) $k] = $v;
                }
            }
            $user = RowValue::get($row, 'user_id');
            $out[] = [
                'id' => (int) (RowValue::get($row, 'id') ?? '0'),
                'from' => RowValue::get($row, 'from_state'),
                'to' => RowValue::get($row, 'to_state') ?? '',
                'user_id' => $user === null ? null : (int) $user,
                'at' => RowValue::get($row, 'at') ?? '',
                'payload' => $payload,
                'prev_hash' => RowValue::get($row, 'prev_hash') ?? '',
                'hash' => RowValue::get($row, 'hash') ?? '',
            ];
        }
        return $out;
    }

    public function addControl(int $findingId, ControlType $type, string $description, string $owner, string $evidence, int $userId, \DateTimeImmutable $now): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `mod_sentinel_control` (`finding_id`, `control_type`, `description`, `owner`, `evidence`, `created_by`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$findingId, $type->value, $description, $owner, $evidence, $userId, $now->format('Y-m-d H:i:s')],
        );
    }

    /**
     * @return list<array{type: string, description: string, owner: string, evidence: string, created_by: int, created_at: string}>
     */
    public function controls(int $findingId): array
    {
        $out = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT * FROM `mod_sentinel_control` WHERE `finding_id` = ? ORDER BY `id`', [$findingId])) as $row) {
            $out[] = [
                'type' => RowValue::get($row, 'control_type') ?? '',
                'description' => RowValue::get($row, 'description') ?? '',
                'owner' => RowValue::get($row, 'owner') ?? '',
                'evidence' => RowValue::get($row, 'evidence') ?? '',
                'created_by' => (int) (RowValue::get($row, 'created_by') ?? '0'),
                'created_at' => RowValue::get($row, 'created_at') ?? '',
            ];
        }
        return $out;
    }

    /**
     * The change a finding came from.
     *
     * @return ?array{kind: string, scope: string, changed_fields: list<string>, before: ?array<string, ?string>, after: ?array<string, ?string>, actor_user_id: ?int, attribution: string, detected_at: string}
     */
    public function change(int $changeId): ?array
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords('SELECT * FROM `mod_sentinel_change` WHERE `id` = ?', [$changeId]));
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        $fields = json_decode(RowValue::get($row, 'changed_fields') ?? '[]', true);
        $actor = RowValue::get($row, 'actor_user_id');
        return [
            'kind' => RowValue::get($row, 'change_kind') ?? '',
            'scope' => RowValue::get($row, 'scope') ?? '',
            'changed_fields' => is_array($fields) ? array_values(array_filter($fields, is_string(...))) : [],
            'before' => \OpenEMR\Modules\Sentinel\State\StateRepository::decodeContent(RowValue::get($row, 'before_json')),
            'after' => \OpenEMR\Modules\Sentinel\State\StateRepository::decodeContent(RowValue::get($row, 'after_json')),
            'actor_user_id' => $actor === null ? null : (int) $actor,
            'attribution' => RowValue::get($row, 'attribution') ?? 'unknown',
            'detected_at' => RowValue::get($row, 'detected_at') ?? '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function modeData(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            $out[(string) $k] = $v;
        }
        return $out;
    }

    /**
     * @param array<mixed> $row
     */
    public static function hydrate(array $row): Finding
    {
        $int = static fn (string $c): ?int => ($v = RowValue::get($row, $c)) === null ? null : (int) $v;
        $str = static fn (string $c): string => RowValue::get($row, $c) ?? '';
        $severity = static fn (string $c): ?Severity => Severity::tryFrom($str($c));
        $likelihood = static fn (string $c): ?Likelihood => Likelihood::tryFrom($str($c));
        return new Finding(
            $int('id') ?? 0,
            $int('change_id') ?? 0,
            $int('reopens_finding_id'),
            ModeId::tryFrom($str('mode')) ?? ModeId::Base,
            $str('rulepack'),
            $str('rule_id'),
            $int('rule_version') ?? 0,
            $str('hazard_area'),
            SourceType::tryFrom($str('source')) ?? SourceType::File,
            $str('item_key'),
            $str('title'),
            FindingState::tryFrom($str('state')) ?? FindingState::Open,
            $severity('suggested_severity') ?? Severity::Minor,
            $str('hazard'),
            $str('cause'),
            $str('effect'),
            $str('harm'),
            $str('existing_controls'),
            $severity('severity'),
            $likelihood('likelihood'),
            $int('risk_initial'),
            $severity('residual_severity'),
            $likelihood('residual_likelihood'),
            $int('risk_residual'),
            $str('justification'),
            $str('not_hazard_reason'),
            $str('safety_case_ref'),
            RowValue::get($row, 'due_at'),
            $int('signed_off_by'),
            RowValue::get($row, 'signed_off_at'),
            $str('signoff_registration'),
            $str('created_at'),
            $str('updated_at'),
            self::modeData(RowValue::get($row, 'mode_data_json')),
            RowValue::get($row, 'upgrade_target'),
            RowValue::get($row, 'expected_hash'),
            $int('confirmed_change_id'),
        );
    }
}
