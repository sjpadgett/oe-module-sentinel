<?php

/**
 * Predicts what an upgrade will change by comparing release manifests, and
 * runs the approved rules against the predicted changes.
 *
 * Three file sets are compared: what is installed (the last scan), the
 * release the site says it runs, and the target release. Changes between the
 * two releases are what the upgrade brings. Differences between the installed
 * files and their release are local changes, and a local change to a file the
 * upgrade replaces will be lost.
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
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Scan\Scanner\ClinicalRulesScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\CodeScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\GlobalsScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\LayoutScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\ListOptionsScanner;
use OpenEMR\Modules\Sentinel\State\Change;
use OpenEMR\Modules\Sentinel\Workflow\ModePolicies;

final readonly class UpgradeImpact
{
    public function __construct(
        private RuleMatcher $matcher,
        private ModePolicies $policies,
    ) {
    }

    /**
     * @param array<string, string> $installed installed core files, relative path => sha256
     * @param ?ReleaseManifest      $base      manifest of the installed version, if one is available
     * @param list<RulePack>        $packs     approved packs of the enabled modes
     */
    public function analyse(string $installedVersion, array $installed, ?ReleaseManifest $base, ReleaseManifest $target, array $packs, \DateTimeImmutable $now): ImpactReport
    {
        $reference = $base === null ? $installed : $base->files;
        $changes = self::fileChanges($reference, $target->files);
        $counts = ['modified' => 0, 'added' => 0, 'removed' => 0];
        $changed = [];
        foreach ($changes as $change) {
            $count = match ($change->kind) {
                ChangeKind::Added => 'added',
                ChangeKind::Removed => 'removed',
                ChangeKind::Modified, ChangeKind::Existing => 'modified',
            };
            $counts[$count]++;
            $changed[$change->key] = true;
        }

        $local = [];
        if ($base !== null) {
            $drift = $base->compare($installed);
            $local = [...$drift['modified'], ...$drift['missing'], ...$drift['added']];
            sort($local);
        }
        // The upgrade installs the whole target release, so every local edit to a
        // file the target ships is lost, not only edits to files the release
        // changed. Those reverts are changes too, and are run through the rules.
        $conflicts = [];
        $reverts = [];
        foreach ($local as $path) {
            $ships = $target->files[$path] ?? null;
            if (isset($changed[$path])) {
                $conflicts[] = $path;
            } elseif ($ships !== null && ($installed[$path] ?? null) !== $ships) {
                $conflicts[] = $path;
                $kind = isset($installed[$path]) ? ChangeKind::Modified : ChangeKind::Added;
                $reverts[] = new Change(SourceType::File, CodeScanner::SCOPE, $path, $kind, ['content'], null, null, $ships);
            }
        }

        $hits = [];
        $matched = [];
        foreach ([...$changes, ...$reverts] as $change) {
            foreach ($this->hitsFor($change, '', $packs, $now) as $hit) {
                $hits[] = $hit;
                $matched[$change->key] = true;
            }
        }

        $scripts = $target->scriptsFrom($installedVersion);
        $tables = [];
        $unplaced = [];
        foreach ($scripts as $script) {
            $tables = [...$tables, ...$script->tables];
            foreach ($script->touches as $touch) {
                $configChanges = self::configChanges($touch);
                if ($configChanges === []) {
                    // e.g. a DELETE from list_options naming no list: no item to match rules against
                    $unplaced[] = ['script' => $script->name, 'table' => $touch->table, 'kind' => $touch->kind->value];
                }
                foreach ($configChanges as $change) {
                    foreach ($this->hitsFor($change, $script->name, $packs, $now) as $hit) {
                        $hits[] = $hit;
                    }
                }
            }
        }
        $tables = array_values(array_unique($tables));
        sort($tables);

        return new ImpactReport(
            $installedVersion,
            $target->openemrVersion,
            $target->verified,
            $base !== null,
            $counts,
            $local,
            $conflicts,
            array_map(static fn (UpgradeScript $s): string => $s->name, $scripts),
            $tables,
            $hits,
            count($changes) + count($reverts) - count($matched),
            $unplaced,
            $target->signedBy,
        );
    }

    /**
     * File changes from one set of fingerprints to another.
     *
     * @param array<string, string> $from
     * @param array<string, string> $to
     * @return list<Change>
     */
    public static function fileChanges(array $from, array $to): array
    {
        $changes = [];
        foreach ($to as $path => $hash) {
            $old = $from[$path] ?? null;
            if ($old === $hash) {
                continue;
            }
            $kind = $old === null ? ChangeKind::Added : ChangeKind::Modified;
            $changes[] = new Change(SourceType::File, CodeScanner::SCOPE, $path, $kind, ['content'], null, null, $hash);
        }
        foreach (array_diff_key($from, $to) as $path => $hash) {
            $changes[] = new Change(SourceType::File, CodeScanner::SCOPE, $path, ChangeKind::Removed, ['content'], null, null);
        }
        usort($changes, static fn (Change $a, Change $b): int => strcmp($a->key, $b->key));
        return $changes;
    }

    /**
     * The watched-item changes an upgrade statement makes, keyed the way the scanners key them.
     *
     * @return list<Change>
     */
    public static function configChanges(SqlTouch $touch): array
    {
        $out = [];
        switch ($touch->table) {
            case 'list_options':
                foreach ($touch->key('list_id') as $list) {
                    foreach (self::orAny($touch->key('option_id')) as $option) {
                        $out[] = self::change($touch, SourceType::ListOption, ListOptionsScanner::scope($list), $list . '/' . $option, ListOptionsScanner::COLUMNS);
                    }
                }
                break;
            case 'layout_options':
                foreach ($touch->key('form_id') as $form) {
                    foreach (self::orAny($touch->key('field_id')) as $field) {
                        $out[] = self::change($touch, SourceType::Layout, LayoutScanner::scope($form), $form . '/' . $field, LayoutScanner::COLUMNS);
                    }
                }
                break;
            case 'globals':
                foreach ($touch->key('gl_name') as $name) {
                    $value = $touch->values['gl_value'] ?? null;
                    $out[] = new Change(SourceType::GlobalSetting, GlobalsScanner::scope($name), $name, $touch->kind, ['value'], null, $value === null ? null : ['value' => $value]);
                }
                break;
            case 'clinical_rules':
            case 'rule_action':
            case 'rule_target':
            case 'rule_filter':
            case 'rule_reminder':
                $all = [...ClinicalRulesScanner::COLUMNS, 'targets', 'actions', 'filters', 'reminders'];
                $fields = match ($touch->table) {
                    'rule_action' => ['actions'],
                    'rule_target' => ['targets'],
                    'rule_filter' => ['filters'],
                    'rule_reminder' => ['reminders'],
                    default => $touch->kind === ChangeKind::Modified ? $touch->fields : $all,
                };
                foreach ($touch->key('id') as $id) {
                    $out[] = new Change(SourceType::ClinicalRule, ClinicalRulesScanner::SCOPE, $id, $touch->kind, $fields, null, null);
                }
                break;
        }
        return $out;
    }

    /**
     * @param list<string> $columns every content column the scanner keeps
     */
    private static function change(SqlTouch $touch, SourceType $source, string $scope, string $key, array $columns): Change
    {
        $renamesItem = array_intersect($touch->fields, SqlTouchParser::KEY_COLUMNS[$touch->table] ?? []) !== [];
        $fields = $touch->kind === ChangeKind::Modified && !$renamesItem ? array_values(array_intersect($touch->fields, $columns)) : $columns;
        return new Change($source, $scope, $key, $touch->kind, $fields, null, null);
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function orAny(array $values): array
    {
        return $values === [] ? [ImpactHit::ANY_ITEM] : $values;
    }

    /**
     * The rules a change triggers, with the US ONC criteria each maps it to.
     *
     * @param list<RulePack> $packs
     * @return list<ImpactHit>
     */
    public function hitsFor(Change $change, string $script, array $packs, \DateTimeImmutable $now): array
    {
        $hits = [];
        foreach ($this->matcher->matchPacks($change, $packs) as ['pack' => $pack, 'rule' => $rule]) {
            $criteria = $this->policies->for($pack->mode)->annotate($rule, $change, $now)['criteria'] ?? [];
            $hits[] = new ImpactHit($pack, $rule, $change, $script, is_array($criteria) ? array_values(array_filter($criteria, is_string(...))) : []);
        }
        return $hits;
    }
}
