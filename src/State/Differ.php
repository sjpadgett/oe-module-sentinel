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
            if ($old->hash === $item->hash) {
                continue;
            }
            $changes[] = new Change(
                $item->source,
                $item->scope,
                $item->key,
                ChangeKind::Modified,
                self::changedFields($old->content, $item->content),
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
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $fields[] = $field;
            }
        }
        return $fields;
    }
}
