<?php

/**
 * Runs a pull request through the rule packs.
 *
 * It looks at the files changed, and inside three kinds of file: database
 * upgrade scripts and install SQL (pick lists, layouts and decision rules), and
 * library/globals.inc.php (the default of each watched setting).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Review;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Scan\Scanner\CodeScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\GlobalsScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\ModuleScanner;
use OpenEMR\Modules\Sentinel\State\Change;
use OpenEMR\Modules\Sentinel\Upgrade\ImpactHit;
use OpenEMR\Modules\Sentinel\Upgrade\SqlTouch;
use OpenEMR\Modules\Sentinel\Upgrade\SqlTouchParser;
use OpenEMR\Modules\Sentinel\Upgrade\UpgradeImpact;
use OpenEMR\Modules\Sentinel\Upgrade\UpgradeScript;
use OpenEMR\Modules\Sentinel\Workflow\ModePolicies;

final readonly class ReviewImpact
{
    private const SETTINGS_FILE = 'library/globals.inc.php';
    private const INSTALL_SQL = 'sql/database.sql';

    public function __construct(
        private UpgradeImpact $impact,
        private ModePolicies $policies,
        private SqlTouchParser $parser = new SqlTouchParser(),
    ) {
    }

    /**
     * @param array<string, ChangeKind>                               $files changed files by path
     * @param \Closure(string): array{before: string, after: string} $read  a changed file's content on each side; empty where it does not exist
     * @param list<RulePack>                                          $packs
     */
    public function analyse(array $files, \Closure $read, array $packs, \DateTimeImmutable $now): ReviewReport
    {
        $hits = [];
        $uncovered = [];
        $unwatched = 0;
        $modules = [];
        $tables = [];
        $unplaced = [];
        foreach ($files as $path => $kind) {
            $module = ModuleScanner::moduleOf($path);
            if ($module !== null) {
                $modules[$module] = ($modules[$module] ?? 0) + 1;
                continue;
            }
            if (!CodeScanner::watches($path) && !self::isBrowserCode($path)) {
                $unwatched++;
                continue;
            }
            $found = $this->impact->hitsFor(new Change(SourceType::File, CodeScanner::SCOPE, $path, $kind, ['content'], null, null), '', $packs, $now);
            $hits = [...$hits, ...$found];
            foreach ($packs as $pack) {
                if (!array_any($found, static fn (ImpactHit $h): bool => $h->pack->mode === $pack->mode)) {
                    $uncovered[$pack->mode->value][$path] = true;
                }
            }
            $isUpgrade = str_starts_with($path, 'sql/') && UpgradeScript::versions(basename($path)) !== null;
            if ($isUpgrade || $path === self::INSTALL_SQL) {
                $sql = $this->sqlChanges($read($path), $isUpgrade);
                $tables = [...$tables, ...$sql['tables']];
                foreach ($sql['touches'] as $touch) {
                    $changes = UpgradeImpact::configChanges($touch);
                    if ($changes === []) {
                        $unplaced[] = basename($path) . ': ' . $touch->table . ' (' . $touch->kind->value . ')';
                    }
                    foreach ($changes as $change) {
                        $hits = [...$hits, ...$this->impact->hitsFor($change, basename($path), $packs, $now)];
                    }
                }
            }
            if ($path === self::SETTINGS_FILE) {
                foreach (self::settingChanges($read($path)) as $change) {
                    $hits = [...$hits, ...$this->impact->hitsFor($change, '', $packs, $now)];
                }
            }
        }
        foreach ($modules as $module => $count) {
            // Whether a site has it enabled is not known here, so it is treated as enabled.
            $content = ['enabled' => '1', 'files' => (string) $count];
            $change = new Change(SourceType::Module, ModuleScanner::SCOPE, $module, ChangeKind::Modified, ['code'], $content, $content);
            $hits = [...$hits, ...$this->impact->hitsFor($change, '', $packs, $now)];
        }
        $tables = array_values(array_unique($tables));
        sort($tables);
        return new ReviewReport(
            $packs,
            $this->byRule($hits, $now),
            count($files),
            $unwatched,
            array_map(static fn (array $paths): array => array_keys($paths), $uncovered),
            $tables,
            array_values(array_unique($unplaced)),
        );
    }

    /**
     * Browser code OpenEMR serves from public/js/. A scan of an installed system
     * leaves it out, so the baselines and signed release manifests do not cover
     * it, but a change to it can still be a hazard.
     */
    private static function isBrowserCode(string $path): bool
    {
        return str_starts_with($path, 'public/js/') && str_ends_with($path, '.js');
    }

    /**
     * Rows an edit to a SQL file adds, changes or removes, and the tables it defines differently.
     *
     * @param array{before: string, after: string} $content
     * @return array{touches: list<SqlTouch>, tables: list<string>}
     */
    private function sqlChanges(array $content, bool $isUpgrade): array
    {
        // Only statements that differ are parsed; the install script is over a megabyte.
        $before = SqlTouchParser::statements($content['before']);
        $after = SqlTouchParser::statements($content['after']);
        $old = $this->parser->parse(implode(";\n", array_diff($before, $after)) . ';', true);
        $new = $this->parser->parse(implode(";\n", array_diff($after, $before)) . ';', true);
        $oldRows = self::byItem($old['touches']);
        $newRows = self::byItem($new['touches']);
        $touches = [];
        foreach ($newRows as $id => $rows) {
            $previous = $oldRows[$id] ?? [];
            $seen = array_map(self::encode(...), $previous);
            foreach ($rows as $row) {
                if (in_array(self::encode($row), $seen, true)) {
                    continue;
                }
                $touches[] = $isUpgrade || $previous === []
                    ? $row
                    : new SqlTouch($row->table, ChangeKind::Modified, $row->keys, self::changedColumns($previous[0], $row), $row->values);
            }
        }
        // A statement taken out of an upgrade script no longer runs. A row taken out of the install script is no longer installed.
        foreach ($isUpgrade ? [] : array_diff_key($oldRows, $newRows) as $rows) {
            $touches[] = new SqlTouch($rows[0]->table, ChangeKind::Removed, $rows[0]->keys, [], []);
        }
        return ['touches' => $touches, 'tables' => [...$old['tables'], ...$new['tables']]];
    }

    private static function encode(SqlTouch $touch): string
    {
        return json_encode($touch->toArray(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Statements grouped by the row they write. One decision rule can have several filter or target rows.
     *
     * @param list<SqlTouch> $touches
     * @return array<string, non-empty-list<SqlTouch>>
     */
    private static function byItem(array $touches): array
    {
        $out = [];
        foreach ($touches as $touch) {
            $out[$touch->table . ' ' . json_encode($touch->keys, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)][] = $touch;
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private static function changedColumns(SqlTouch $before, SqlTouch $after): array
    {
        $columns = array_unique([...array_keys($before->values), ...array_keys($after->values)]);
        return array_values(array_filter($columns, static fn (string $c): bool => ($before->values[$c] ?? null) !== ($after->values[$c] ?? null)));
    }

    /**
     * Settings added, removed or given another default. A new default reaches new
     * installations, and upgraded sites that never saved the setting.
     *
     * @param array{before: string, after: string} $content
     * @return list<Change>
     */
    private static function settingChanges(array $content): array
    {
        $before = SettingDefaults::parse($content['before']);
        $after = SettingDefaults::parse($content['after']);
        $out = [];
        foreach (array_keys([...$before, ...$after]) as $name) {
            $old = $before[$name] ?? null;
            $new = $after[$name] ?? null;
            if ($old === $new) {
                continue;
            }
            $out[] = new Change(
                SourceType::GlobalSetting,
                GlobalsScanner::scope($name),
                $name,
                match (true) {
                    $old === null => ChangeKind::Added,
                    $new === null => ChangeKind::Removed,
                    default => ChangeKind::Modified,
                },
                ['value'],
                $old === null ? null : ['value' => $old],
                $new === null ? null : ['value' => $new],
            );
        }
        return $out;
    }

    /**
     * @param list<ImpactHit> $hits
     * @return list<RuleImpact> most severe first, fallback rules last
     */
    private function byRule(array $hits, \DateTimeImmutable $now): array
    {
        $groups = [];
        foreach ($hits as $hit) {
            $groups[$hit->pack->name . ' ' . $hit->rule->id][] = $hit;
        }
        $out = [];
        foreach ($groups as $group) {
            $pack = $group[0]->pack;
            $rule = $group[0]->rule;
            $criteria = [];
            $items = [];
            $obligation = '';
            $sed = false;
            $safer = [];
            foreach ($group as $hit) {
                $criteria = [...$criteria, ...$hit->criteria];
                $items[] = self::describe($hit);
                $data = $this->policies->for($pack->mode)->annotate($rule, $hit->change, $now);
                $obligation = $obligation === '' && is_string($data['obligation'] ?? null) ? $data['obligation'] : $obligation;
                $sed = $sed || ($data['sed_review'] ?? false) === true;
                $safer = [...$safer, ...array_filter(is_array($data['safer'] ?? null) ? $data['safer'] : [], is_string(...))];
            }
            $criteria = array_values(array_unique($criteria));
            usort($criteria, strnatcmp(...));
            $out[] = new RuleImpact($pack, $rule, array_values(array_unique($items)), $criteria, $obligation, $sed, array_values(array_unique($safer)));
        }
        usort($out, static fn (RuleImpact $a, RuleImpact $b): int => [$a->rule->fallback, $b->rule->suggestedSeverity->index(), $a->rule->id] <=> [$b->rule->fallback, $a->rule->suggestedSeverity->index(), $b->rule->id]);
        return $out;
    }

    private static function describe(ImpactHit $hit): string
    {
        $change = $hit->change;
        if ($change->source === SourceType::Module) {
            return $change->key . ' (' . ($change->after['files'] ?? '?') . ' file(s))';
        }
        if ($change->source === SourceType::GlobalSetting && $hit->script === '') {
            return $change->key . ' (default ' . self::setting($change->before) . ' to ' . self::setting($change->after) . ')';
        }
        return $change->key . ' (' . $change->kind->value . ($hit->script === '' ? '' : ' in ' . $hit->script) . ')';
    }

    /**
     * @param ?array<string, ?string> $content
     */
    private static function setting(?array $content): string
    {
        $value = $content['value'] ?? null;
        return match ($value) {
            null => 'none',
            '' => 'empty',
            default => $value,
        };
    }
}
