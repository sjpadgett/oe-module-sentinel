<?php

/**
 * Compares the last known state of a scope with a fresh scan of it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\State;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Scan\SnapshotItem;

final class Differ
{
    /**
     * @param array<string, StateEntry>   $before last known items of one scope, keyed by item key
     * @param array<string, SnapshotItem> $after  freshly scanned items of the same scope, keyed by item key
     * @return list<Change>
     */
    public function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $key => $item) {
            $old = $before[$key] ?? null;
            if ($old === null) {
                $changes[] = new Change(
                    $item->source,
                    $item->scope,
                    $item->key,
                    ChangeKind::Added,
                    $item->content === null ? ['content'] : array_keys($item->content),
                    null,
                    $item->content,
                    $item->hash,
                );
                continue;
            }
            if ($old->hash === $item->hash || self::bothOff($old, $item)) {
                continue;
            }
            $fields = self::changedFields($old->content, $item->content);
            if ($fields === []) {
                // Only fields Sentinel did not record before; see widened().
                continue;
            }
            $changes[] = new Change(
                $item->source,
                $item->scope,
                $item->key,
                ChangeKind::Modified,
                $fields,
                $old->content,
                $item->content,
                $item->hash,
            );
        }
        foreach ($before as $key => $old) {
            if (array_key_exists($key, $after)) {
                continue;
            }
            $changes[] = new Change(
                $old->source,
                $old->scope,
                $old->key,
                ChangeKind::Removed,
                $old->content === null ? ['content'] : array_keys($old->content),
                $old->content,
                null,
            );
        }
        return $changes;
    }

    /**
     * Items that differ only because this version of Sentinel records more
     * fields than the one that stored them. They need storing again, but
     * nothing on the site changed. An item that differs only by an empty value
     * stored as NULL or '' is not stored again, so the fingerprint a signed
     * report records does not move.
     *
     * @param array<string, StateEntry>   $before
     * @param array<string, SnapshotItem> $after
     * @return list<SnapshotItem>
     */
    public function widened(array $before, array $after): array
    {
        $out = [];
        foreach ($after as $key => $item) {
            $old = $before[$key] ?? null;
            if (
                $old !== null && $old->hash !== $item->hash && !self::bothOff($old, $item)
                && self::changedFields($old->content, $item->content) === []
                && array_diff_key($item->content ?? [], $old->content ?? []) !== []
            ) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * Whether a global setting was off and still is.
     *
     * OpenEMR installs an off setting as "0", and the Globals screen saves every
     * unticked setting on it as an empty string. The stored value is kept, so
     * the state fingerprint a signed report records does not move either.
     */
    private static function bothOff(StateEntry $old, SnapshotItem $item): bool
    {
        $off = ['', '0'];
        return $item->source === SourceType::GlobalSetting
            && in_array($old->content['value'] ?? null, $off, true)
            && in_array($item->content['value'] ?? null, $off, true);
    }

    /**
     * Fields that differ. A field the stored item does not have at all was not
     * recorded then, so it is not a change. NULL and '' are the same empty
     * value: OpenEMR's list editor saves every empty field of a list as '',
     * where the install left NULL, so one edit would otherwise flag every row.
     *
     * @param ?array<string, ?string> $before
     * @param ?array<string, ?string> $after
     * @return list<string>
     */
    public static function changedFields(?array $before, ?array $after): array
    {
        if ($before === null || $after === null) {
            return ['content'];
        }
        $fields = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            if (array_key_exists($field, $before) && ($before[$field] ?? '') !== ($after[$field] ?? '')) {
                $fields[] = $field;
            }
        }
        return $fields;
    }
}
