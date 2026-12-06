<?php

/**
 * Narrows database values to the string-or-null shape snapshot content uses.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan\Scanner;

final class RowValue
{
    /**
     * @param array<mixed> $row
     */
    public static function get(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }
        return null;
    }

    /**
     * @param array<mixed> $row
     * @param list<string> $columns
     * @return array<string, ?string>
     */
    public static function pick(array $row, array $columns): array
    {
        $out = [];
        foreach ($columns as $column) {
            $out[$column] = self::get($row, $column);
        }
        return $out;
    }

    /**
     * @param mixed $records result of QueryUtils::fetchRecords()
     * @return list<array<mixed>>
     */
    public static function rows(mixed $records): array
    {
        if (!is_array($records)) {
            return [];
        }
        $rows = [];
        foreach ($records as $record) {
            if (is_array($record)) {
                $rows[] = $record;
            }
        }
        return $rows;
    }
}
