<?php

/**
 * Finds unsafe conditions that are already installed, which comparing two scans cannot show.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Rules\ExistingCheck;
use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Scan\Scanner\CodeScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\ListOptionsScanner;
use OpenEMR\Modules\Sentinel\State\Change;

final readonly class ExistingConditions
{
    /** Prefix of the item key for files grouped under a fallback rule, apart from later changes to the same directory. */
    public const GROUP_PREFIX = 'existing:';

    public function __construct(private RuleMatcher $matcher)
    {
    }

    /**
     * Conditions in the scanned state that a rule calls unsafe or in need of assessment.
     *
     * @param list<RulePack>                             $packs
     * @param array<string, array<string, SnapshotItem>> $current scanned items by scope and key
     * @return list<array{pack: RulePack, rule: Rule, change: Change}>
     */
    public function assess(array $packs, array $current): array
    {
        $out = [];
        foreach ($packs as $pack) {
            foreach ($pack->rules as $rule) {
                $changes = match ($rule->existing) {
                    null => [],
                    ExistingCheck::SharedCode => self::sharedCodes($rule, $current),
                    ExistingCheck::Value, ExistingCheck::Present => self::items($rule, $current),
                };
                foreach ($changes as $change) {
                    $out[] = ['pack' => $pack, 'rule' => $rule, 'change' => $change];
                }
            }
        }
        return $out;
    }

    /**
     * Installed core files that differ from their release and match a rule.
     *
     * @param list<RulePack> $packs
     * @param array{modified: list<string>, missing: list<string>, added: list<string>} $drift
     * @param \Closure(Rule, string): list<string> $filed paths a fallback rule's change findings for a group already cover
     * @return list<array{pack: RulePack, rule: Rule, change: Change}>
     */
    public function assessFiles(array $packs, array $drift, string $release, \Closure $filed): array
    {
        $out = [];
        $groups = [];
        $kinds = ['modified' => ChangeKind::Modified, 'missing' => ChangeKind::Removed, 'added' => ChangeKind::Added];
        foreach ($kinds as $difference => $kind) {
            foreach ($drift[$difference] as $path) {
                $probe = new Change(SourceType::File, CodeScanner::SCOPE, $path, $kind, ['content'], null, null);
                foreach ($this->matcher->matchPacks($probe, $packs) as $hit) {
                    if ($hit['rule']->fallback) {
                        $id = $hit['pack']->name . "\n" . $hit['rule']->id . "\n" . $hit['rule']->findingKey($probe);
                        $groups[$id] ??= [...$hit, 'key' => $hit['rule']->findingKey($probe), 'files' => []];
                        $groups[$id]['files'][$path] = $path . ' (' . $difference . ')';
                        continue;
                    }
                    $out[] = [...$hit, 'change' => self::existing(SourceType::File, CodeScanner::SCOPE, $path, [
                        'difference' => $difference,
                        'compared_with' => $release,
                    ])];
                }
            }
        }
        foreach ($groups as $group) {
            $files = array_diff_key($group['files'], array_flip($filed($group['rule'], $group['key'])));
            if ($files === []) {
                continue;
            }
            $out[] = ['pack' => $group['pack'], 'rule' => $group['rule'], 'change' => self::existing(
                SourceType::File,
                CodeScanner::SCOPE,
                self::GROUP_PREFIX . $group['key'],
                ['files' => implode("\n", $files), 'compared_with' => $release],
            )];
        }
        return $out;
    }

    /**
     * @param array<string, array<string, SnapshotItem>> $current
     * @return list<Change>
     */
    private static function items(Rule $rule, array $current): array
    {
        $out = [];
        foreach ($current as $items) {
            foreach ($items as $item) {
                if ($item->source !== $rule->source || $item->content === null) {
                    continue;
                }
                $change = self::existing($item->source, $item->scope, $item->key, $item->content);
                if (!RuleMatcher::targetMatches($rule, $change)) {
                    continue;
                }
                if ($rule->toValue !== null && !RuleMatcher::sameValue($item->content['value'] ?? '', $rule->toValue)) {
                    continue;
                }
                if ($rule->where !== [] && !RuleMatcher::holds($rule->where, $item->content)) {
                    continue;
                }
                $out[] = $change;
            }
        }
        return $out;
    }

    /**
     * Codes that more than one active option of a list carries.
     *
     * @param array<string, array<string, SnapshotItem>> $current
     * @return list<Change>
     */
    private static function sharedCodes(Rule $rule, array $current): array
    {
        $out = [];
        foreach ($rule->targets as $listId) {
            $scope = ListOptionsScanner::scope($listId);
            $byCode = [];
            foreach ($current[$scope] ?? [] as $item) {
                if (($item->content['activity'] ?? '1') === '0') {
                    continue;
                }
                $option = trim($item->content['title'] ?? '') . ' [' . substr($item->key, strlen($listId) + 1) . ']';
                foreach (array_unique(array_map(trim(...), explode(';', $item->content['codes'] ?? ''))) as $code) {
                    if ($code !== '') {
                        $byCode[$code] ??= ['code' => $code, 'options' => []];
                        $byCode[$code]['options'][] = $option;
                    }
                }
            }
            foreach ($byCode as ['code' => $code, 'options' => $options]) {
                if (count($options) > 1) {
                    $out[] = self::existing(SourceType::ListOption, $scope, mb_substr($listId . '/code:' . $code, 0, 255), [
                        'code' => $code,
                        'options' => implode("\n", $options),
                    ]);
                }
            }
        }
        return $out;
    }

    /**
     * @param array<string, ?string> $content
     */
    private static function existing(SourceType $source, string $scope, string $key, array $content): Change
    {
        return new Change($source, $scope, $key, ChangeKind::Existing, array_keys($content), null, $content);
    }
}
