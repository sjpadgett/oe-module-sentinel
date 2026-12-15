<?php

/**
 * Reads an OpenEMR upgrade script and lists the watched rows it writes.
 *
 * This is a reader for the plain INSERT, UPDATE and DELETE statements that
 * upgrade scripts use, not a full SQL parser. A statement it cannot read is
 * skipped; the scan after the upgrade still records what actually changed.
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

final class SqlTouchParser
{
    /**
     * Watched tables and the columns that identify one of their rows.
     */
    public const KEY_COLUMNS = [
        'list_options' => ['list_id', 'option_id'],
        'layout_options' => ['form_id', 'field_id'],
        'globals' => ['gl_name'],
        'clinical_rules' => ['id'],
        'rule_action' => ['id'],
        'rule_target' => ['id'],
        'rule_filter' => ['id'],
        'rule_reminder' => ['id'],
    ];

    /**
     * @param bool $allValues keep every value a statement writes, not only those a rule can match on
     * @return array{touches: list<SqlTouch>, tables: list<string>}
     */
    public function parse(string $sql, bool $allValues = false): array
    {
        $touches = [];
        $tables = [];
        foreach (self::statements($sql) as $statement) {
            if (preg_match('/^(?:CREATE|ALTER|DROP)\s+TABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`?(\w+)`?/i', $statement, $m) === 1) {
                $tables[] = strtolower($m[1]);
                continue;
            }
            if (preg_match('/^RENAME\s+TABLE\s+`?(\w+)`?/i', $statement, $m) === 1) {
                $tables[] = strtolower($m[1]);
                continue;
            }
            foreach (self::touches($statement, $allValues) as $touch) {
                $touches[] = $touch;
            }
        }
        $tables = array_values(array_unique($tables));
        sort($tables);
        return ['touches' => $touches, 'tables' => $tables];
    }

    /**
     * Split a script into statements, dropping comments and #If directive lines.
     *
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $out = [];
        foreach (self::split(self::withoutComments($sql), ';', false) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $out[] = $statement;
            }
        }
        return $out;
    }

    /**
     * The script with its comments removed: "-- " and "#" to the end of the
     * line (so #If directives too) and slash-star blocks, wherever they start
     * outside a quoted string. A comment after a statement on the same line
     * must not become the start of the next statement, and a quote inside a
     * comment must not open a string.
     */
    private static function withoutComments(string $sql): string
    {
        $out = '';
        $quote = null;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            if ($quote !== null) {
                // Copy up to the next quote or escape in one step.
                $run = strcspn($sql, $quote . '\\', $i);
                $out .= substr($sql, $i, $run);
                $i += $run;
                if ($i >= $length) {
                    break;
                }
                $ch = $sql[$i];
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $length) {
                    $out .= $sql[++$i];
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            // Copy up to the next character that can start a comment or a string.
            $run = strcspn($sql, "#-/'\"`", $i);
            $out .= substr($sql, $i, $run);
            $i += $run;
            if ($i >= $length) {
                break;
            }
            $ch = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($ch === '#' || ($ch === '-' && $next === '-' && in_array($sql[$i + 2] ?? "\n", [' ', "\t", "\r", "\n"], true))) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end - 1;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
                $out .= ' ';
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
            }
            $out .= $ch;
        }
        return $out;
    }

    /**
     * @return list<SqlTouch>
     */
    private static function touches(string $statement, bool $allValues): array
    {
        if (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+`?(\w+)`?\s*\(([^)]*)\)\s*VALUES\s*(.+)$/is', $statement, $m) === 1) {
            $table = strtolower($m[1]);
            if (!isset(self::KEY_COLUMNS[$table])) {
                return [];
            }
            $columns = array_map(static fn (string $c): string => strtolower(trim($c, " \t\r\n`")), explode(',', $m[2]));
            $out = [];
            foreach (self::tuples($m[3]) as $tuple) {
                if (count($tuple) === count($columns)) {
                    $out[] = self::fromRow($table, array_combine($columns, $tuple), $allValues);
                }
            }
            return $out;
        }
        if (preg_match('/^UPDATE\s+`?(\w+)`?\s+SET\s+(.+?)(?:\s+WHERE\s+(.+))?$/is', $statement, $m) === 1) {
            $table = strtolower($m[1]);
            if (!isset(self::KEY_COLUMNS[$table])) {
                return [];
            }
            $set = self::assignments($m[2]);
            return [new SqlTouch($table, ChangeKind::Modified, self::conditions($m[3] ?? '', self::KEY_COLUMNS[$table]), array_keys($set), $allValues ? $set : self::kept($set))];
        }
        if (preg_match('/^DELETE\s+FROM\s+`?(\w+)`?(?:\s+WHERE\s+(.+))?$/is', $statement, $m) === 1) {
            $table = strtolower($m[1]);
            if (!isset(self::KEY_COLUMNS[$table])) {
                return [];
            }
            return [new SqlTouch($table, ChangeKind::Removed, self::conditions($m[2] ?? '', self::KEY_COLUMNS[$table]), [], [])];
        }
        return [];
    }

    /**
     * @param 'list_options'|'layout_options'|'globals'|'clinical_rules'|'rule_action'|'rule_target'|'rule_filter'|'rule_reminder' $table
     * @param array<string, ?string> $row
     */
    private static function fromRow(string $table, array $row, bool $allValues): SqlTouch
    {
        $keyColumns = self::KEY_COLUMNS[$table];
        $keys = [];
        foreach ($keyColumns as $column) {
            $value = $row[$column] ?? null;
            if ($value !== null) {
                $keys[$column] = [$value];
            }
        }
        $values = array_diff_key($row, array_flip($keyColumns));
        return new SqlTouch($table, ChangeKind::Added, $keys, array_map('strval', array_keys($values)), $allValues ? $values : self::kept($values));
    }

    /**
     * Values worth keeping in a manifest: only those a rule can match on (a
     * global's new value). Keeping every written value would make a manifest
     * several megabytes larger for no use.
     *
     * @param array<string, ?string> $values
     * @return array<string, ?string>
     */
    private static function kept(array $values): array
    {
        return array_intersect_key($values, ['gl_value' => true]);
    }

    /**
     * `col` = value pairs of a SET clause.
     *
     * @return array<string, ?string>
     */
    private static function assignments(string $set): array
    {
        $out = [];
        foreach (self::split($set, ',', true) as $part) {
            if (preg_match('/^\s*(?:`?\w+`?\.)?`?(\w+)`?\s*=\s*(.+)$/s', $part, $m) === 1) {
                $out[strtolower($m[1])] = self::literal($m[2]);
            }
        }
        return $out;
    }

    /**
     * Values a WHERE clause names for each identifying column (= 'x' or IN ('x', 'y')).
     *
     * @param list<string> $columns
     * @return array<string, list<string>>
     */
    private static function conditions(string $where, array $columns): array
    {
        $out = [];
        foreach ($columns as $column) {
            $values = [];
            $quoted = "'(?:[^'\\\\]|\\\\.|'')*'";
            if (preg_match_all('/`?\b' . $column . '`?\s*=\s*(' . $quoted . ')/i', $where, $m) > 0) {
                foreach ($m[1] as $raw) {
                    $values[] = self::literal($raw);
                }
            }
            if (preg_match_all('/`?\b' . $column . '`?\s+IN\s*\(([^)]*)\)/i', $where, $m) > 0) {
                foreach ($m[1] as $list) {
                    foreach (self::split($list, ',', false) as $raw) {
                        $values[] = self::literal($raw);
                    }
                }
            }
            $values = array_values(array_unique(array_filter($values, is_string(...))));
            if ($values !== []) {
                $out[$column] = $values;
            }
        }
        return $out;
    }

    /**
     * The rows of a VALUES list: (a, b), (c, d).
     *
     * @return list<list<?string>>
     */
    private static function tuples(string $text): array
    {
        $tuples = [];
        $depth = 0;
        $start = 0;
        $quote = null;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $ch = $text[$i];
            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    if ($i + 1 < $length && $text[$i + 1] === $quote) {
                        $i++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
            } elseif ($ch === '(') {
                if ($depth === 0) {
                    $start = $i + 1;
                }
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    $tuples[] = array_map(self::literal(...), self::split(substr($text, $start, $i - $start), ',', true));
                }
            }
        }
        return $tuples;
    }

    /**
     * Split on a separator that is outside quotes and, if asked, outside brackets.
     *
     * @return list<string>
     */
    private static function split(string $text, string $separator, bool $topLevelOnly): array
    {
        $parts = [];
        $current = '';
        $quote = null;
        $depth = 0;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $ch = $text[$i];
            if ($quote !== null) {
                $current .= $ch;
                if ($ch === '\\' && $i + 1 < $length) {
                    $current .= $text[++$i];
                } elseif ($ch === $quote) {
                    if ($i + 1 < $length && $text[$i + 1] === $quote) {
                        $current .= $text[++$i];
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            } elseif ($ch === $separator && ($depth === 0 || !$topLevelOnly)) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $parts[] = $current;
        return $parts;
    }

    /**
     * The value of a SQL literal: quoted strings unescaped, NULL as null, anything else as written.
     */
    private static function literal(string $raw): ?string
    {
        $raw = trim($raw);
        if (strcasecmp($raw, 'NULL') === 0) {
            return null;
        }
        $first = $raw[0] ?? '';
        if (($first === "'" || $first === '"') && strlen($raw) >= 2 && str_ends_with($raw, $first)) {
            return strtr(substr($raw, 1, -1), [
                '\\\\' => '\\',
                "\\'" => "'",
                '\\"' => '"',
                '\\n' => "\n",
                '\\r' => "\r",
                '\\t' => "\t",
                $first . $first => $first,
            ]);
        }
        return $raw;
    }
}
