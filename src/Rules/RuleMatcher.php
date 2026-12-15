<?php

/**
 * Decides which rules a change triggers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Rules;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\State\Change;

final class RuleMatcher
{
    /**
     * @param list<Rule> $rules
     * @return list<Rule>
     */
    public function match(Change $change, array $rules): array
    {
        return array_values(array_filter($rules, static fn (Rule $rule): bool => self::matches($rule, $change)));
    }

    /**
     * Rules of several packs a change matches. Within each mode, a fallback rule
     * applies only when no other rule of that mode, in any pack, matched.
     *
     * @param list<RulePack> $packs
     * @return list<array{pack: RulePack, rule: Rule}>
     */
    public function matchPacks(Change $change, array $packs): array
    {
        $specific = [];
        $fallback = [];
        foreach ($packs as $pack) {
            foreach ($this->match($change, $pack->rules) as $rule) {
                if ($rule->fallback) {
                    $fallback[$pack->mode->value][] = ['pack' => $pack, 'rule' => $rule];
                } else {
                    $specific[$pack->mode->value][] = ['pack' => $pack, 'rule' => $rule];
                }
            }
        }
        $out = array_merge(...array_values($specific));
        foreach (array_diff_key($fallback, $specific) as $hits) {
            $out = [...$out, ...$hits];
        }
        return $out;
    }

    public static function matches(Rule $rule, Change $change): bool
    {
        if ($rule->existing === ExistingCheck::SharedCode) {
            // Judges the state of a whole list, not a change to one option.
            return false;
        }
        if ($rule->source !== $change->source) {
            return false;
        }
        if (!in_array($change->kind, $rule->when, true)) {
            return false;
        }
        if (!self::targetMatches($rule, $change)) {
            return false;
        }
        if ($rule->fields !== [] && array_intersect($rule->fields, $change->changedFields) === []) {
            return false;
        }
        if ($rule->where !== [] && !self::holds($rule->where, $change->before) && !self::holds($rule->where, $change->after)) {
            return false;
        }
        if ($rule->toValue !== null) {
            if ($change->after === null && $change->kind !== ChangeKind::Removed) {
                // An upgrade script sets a value Sentinel could not read.
                return false;
            }
            if (!self::sameValue($change->after['value'] ?? '', $rule->toValue)) {
                return false;
            }
            // '0' saved again as '' is the same setting, not a switch-off.
            return $change->before === null || !self::sameValue($change->before['value'] ?? '', $rule->toValue);
        }
        return true;
    }

    /**
     * Whether a setting's stored value is the one a rule names.
     *
     * OpenEMR stores an unticked checkbox as an empty string, and an installed
     * default or a direct edit as "0", so both mean off.
     */
    public static function sameValue(?string $stored, string $wanted): bool
    {
        return $wanted === '0' ? in_array($stored, [null, '', '0'], true) : $stored === $wanted;
    }

    /**
     * @param array<string, string>   $where
     * @param ?array<string, ?string> $content
     */
    public static function holds(array $where, ?array $content): bool
    {
        if ($content === null) {
            return false;
        }
        foreach ($where as $field => $value) {
            if (($content[$field] ?? null) !== $value) {
                return false;
            }
        }
        return true;
    }

    private static function prefix(string $key): string
    {
        $slash = strpos($key, '/');
        return $slash === false ? $key : substr($key, 0, $slash);
    }

    public static function targetMatches(Rule $rule, Change $change): bool
    {
        foreach ($rule->exclude as $excluded) {
            if ($change->source === SourceType::File ? str_starts_with($change->key, $excluded) : $change->key === $excluded) {
                return false;
            }
        }
        if ($rule->targets === []) {
            return true;
        }
        $target = match ($change->source) {
            SourceType::ListOption, SourceType::Layout, SourceType::DsiAttribute => self::prefix($change->key),
            SourceType::GlobalSetting, SourceType::ClinicalRule, SourceType::Terminology, SourceType::SmartClient, SourceType::Module, SourceType::Operation, SourceType::File => $change->key,
        };
        foreach ($rule->targets as $wanted) {
            if ($change->source === SourceType::File) {
                if (str_starts_with($target, $wanted)) {
                    return true;
                }
                continue;
            }
            if ($target === $wanted) {
                return true;
            }
        }
        return false;
    }
}
