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

    public static function matches(Rule $rule, Change $change): bool
    {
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
        if ($rule->toValue !== null && ($change->after['value'] ?? null) !== $rule->toValue) {
            return false;
        }
        return true;
    }

    private static function prefix(string $key): string
    {
        $slash = strpos($key, '/');
        return $slash === false ? $key : substr($key, 0, $slash);
    }

    private static function targetMatches(Rule $rule, Change $change): bool
    {
        if ($rule->targets === []) {
            return true;
        }
        $target = match ($change->source) {
            SourceType::ListOption, SourceType::Layout, SourceType::DsiAttribute => self::prefix($change->key),
            SourceType::GlobalSetting, SourceType::ClinicalRule, SourceType::Terminology, SourceType::SmartClient, SourceType::File => $change->key,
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
