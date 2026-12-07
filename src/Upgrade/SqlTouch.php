<?php

/**
 * One statement in an upgrade script that writes rows Sentinel watches.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Upgrade;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;

final readonly class SqlTouch
{
    /**
     * @param array<string, list<string>> $keys   identifying column => values the statement names (e.g. list_id => [drug_route])
     * @param list<string>                $fields columns the statement writes
     * @param array<string, ?string>      $values column => literal value written, where the statement gives one
     */
    public function __construct(
        public string $table,
        public ChangeKind $kind,
        public array $keys,
        public array $fields,
        public array $values,
    ) {
    }

    /**
     * @return list<string>
     */
    public function key(string $column): array
    {
        return $this->keys[$column] ?? [];
    }

    /**
     * @return array{table: string, kind: string, keys: array<string, list<string>>, fields: list<string>, values: array<string, ?string>}
     */
    public function toArray(): array
    {
        return ['table' => $this->table, 'kind' => $this->kind->value, 'keys' => $this->keys, 'fields' => $this->fields, 'values' => $this->values];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $table = $data['table'] ?? null;
        $kind = ChangeKind::tryFrom(is_string($data['kind'] ?? null) ? $data['kind'] : '');
        if (!is_string($table) || $kind === null) {
            return null;
        }
        $keys = [];
        foreach (is_array($data['keys'] ?? null) ? $data['keys'] : [] as $column => $values) {
            if (is_array($values)) {
                $keys[(string) $column] = array_values(array_filter($values, is_string(...)));
            }
        }
        $fields = is_array($data['fields'] ?? null) ? array_values(array_filter($data['fields'], is_string(...))) : [];
        $written = [];
        foreach (is_array($data['values'] ?? null) ? $data['values'] : [] as $column => $value) {
            if (is_string($value) || $value === null) {
                $written[(string) $column] = $value;
            }
        }
        return new self($table, $kind, $keys, $fields, $written);
    }
}
