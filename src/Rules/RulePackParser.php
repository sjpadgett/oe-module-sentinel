<?php

/**
 * Parses rule pack YAML into typed rules.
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
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Operations\OperationCheck;
use OpenEMR\Modules\Sentinel\Operations\OperationLimits;
use Symfony\Component\Yaml\Yaml;

final class RulePackParser
{
    /**
     * Parse one pack from YAML text.
     *
     * @throws RulePackException when the YAML is not a valid pack
     */
    public function parse(string $yaml, string $file): RulePack
    {
        try {
            $data = Yaml::parse($yaml);
        } catch (\Throwable $e) {
            throw new RulePackException('Rule pack is not valid YAML: ' . basename($file), 0, $e);
        }
        if (!is_array($data)) {
            throw new RulePackException('Rule pack must be a mapping: ' . basename($file));
        }
        $pack = self::map($data, 'pack', $file);
        $mode = ModeId::tryFrom(self::string($pack, 'mode', $file));
        if ($mode === null) {
            throw new RulePackException('Unknown mode in rule pack: ' . basename($file));
        }
        $rules = [];
        $ids = [];
        $rawRules = $data['rules'] ?? null;
        if (!is_array($rawRules)) {
            throw new RulePackException('Rule pack has no rules list: ' . basename($file));
        }
        foreach ($rawRules as $raw) {
            if (!is_array($raw)) {
                throw new RulePackException('Each rule must be a mapping: ' . basename($file));
            }
            $rule = $this->parseRule($raw, $file);
            if (isset($ids[$rule->id])) {
                throw new RulePackException('Duplicate rule id ' . $rule->id . ' in ' . basename($file));
            }
            $ids[$rule->id] = true;
            $rules[] = $rule;
        }
        return new RulePack(
            self::string($pack, 'name', $file),
            self::int($pack, 'version', $file),
            $mode,
            is_string($pack['title'] ?? null) ? $pack['title'] : self::string($pack, 'name', $file),
            hash('sha256', $yaml),
            $file,
            $rules,
        );
    }

    /**
     * @param array<mixed> $raw
     */
    private function parseRule(array $raw, string $file): Rule
    {
        $watch = self::map($raw, 'watch', $file);
        $source = SourceType::tryFrom(self::string($watch, 'source', $file));
        if ($source === null) {
            throw new RulePackException('Unknown watch source in ' . basename($file));
        }
        $suggest = self::map($raw, 'suggest', $file);
        $severity = Severity::tryFrom(self::string($suggest, 'severity', $file));
        if ($severity === null) {
            throw new RulePackException('Unknown suggested severity in ' . basename($file));
        }
        $when = [];
        foreach (self::stringList($raw, 'when') as $kind) {
            $changeKind = ChangeKind::tryFrom($kind);
            if ($changeKind === null || $changeKind === ChangeKind::Existing) {
                throw new RulePackException('Unknown change kind "' . $kind . '" in ' . basename($file));
            }
            $when[] = $changeKind;
        }
        if ($when === []) {
            $when = ChangeKind::differences();
        }
        $modes = [];
        $rawModes = $raw['modes'] ?? [];
        if (is_array($rawModes)) {
            foreach ($rawModes as $modeId => $block) {
                if (is_string($modeId) && is_array($block) && ModeId::tryFrom($modeId) !== null) {
                    $typed = [];
                    foreach ($block as $k => $v) {
                        $typed[(string) $k] = $v;
                    }
                    $modes[$modeId] = $typed;
                }
            }
        }
        $toValue = $watch['to_value'] ?? null;
        $existing = self::existingCheck($watch, $source, is_scalar($toValue), $file);
        return new Rule(
            self::string($raw, 'id', $file),
            self::int($raw, 'version', $file),
            self::string($raw, 'hazard_area', $file),
            self::string($raw, 'title', $file),
            $source,
            self::stringList($watch, 'targets'),
            $when,
            self::stringList($raw, 'fields'),
            is_scalar($toValue) ? (string) $toValue : null,
            $severity,
            self::string($suggest, 'hazard', $file),
            ($raw['reopen'] ?? true) !== false,
            $modes,
            self::stringList($watch, 'exclude'),
            self::stringMap($watch, 'where', $file),
            ($watch['fallback'] ?? false) === true,
            $existing,
            self::limits($watch, $source, $file),
        );
    }

    /**
     * The limits of an operational rule. Every one must be written out, so whoever approves the pack sees it.
     *
     * @param array<mixed> $watch
     */
    private static function limits(array $watch, SourceType $source, string $file): ?OperationLimits
    {
        if ($source !== SourceType::Operation) {
            return null;
        }
        $targets = self::stringList($watch, 'targets');
        if (count($targets) !== 1 || OperationCheck::tryFrom($targets[0]) === null) {
            throw new RulePackException('An operational rule must name one known check in ' . basename($file));
        }
        $limits = self::map($watch, 'limits', $file);
        try {
            return new OperationLimits(self::int($limits, 'older_than_hours', $file), self::int($limits, 'within_days', $file), self::int($limits, 'max', $file));
        } catch (\DomainException $e) {
            throw new RulePackException('The limits of ' . $targets[0] . ' are not valid in ' . basename($file), 0, $e);
        }
    }

    /**
     * A rule that names a setting's unsafe value also judges the installed value,
     * unless it says otherwise; other rules do so only when they ask to.
     *
     * @param array<mixed> $watch
     */
    private static function existingCheck(array $watch, SourceType $source, bool $hasToValue, string $file): ?ExistingCheck
    {
        $raw = $watch['existing'] ?? null;
        if ($raw === null) {
            return $hasToValue && $source === SourceType::GlobalSetting ? ExistingCheck::Value : null;
        }
        $check = is_string($raw) ? ExistingCheck::tryFrom($raw) : null;
        $valid = match ($check) {
            ExistingCheck::Value => $hasToValue && $source === SourceType::GlobalSetting,
            ExistingCheck::SharedCode => $source === SourceType::ListOption,
            ExistingCheck::Present => $source !== SourceType::File && $source !== SourceType::Operation,
            null => false,
        };
        if (!$valid) {
            throw new RulePackException('The "existing" check does not fit its watch source in ' . basename($file));
        }
        return $check;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function map(array $data, string $key, string $file): array
    {
        $value = $data[$key] ?? null;
        if (!is_array($value)) {
            throw new RulePackException('Missing "' . $key . '" section in ' . basename($file));
        }
        return $value;
    }

    /**
     * @param array<mixed> $data
     */
    private static function string(array $data, string $key, string $file): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new RulePackException('Missing "' . $key . '" in ' . basename($file));
        }
        return $value;
    }

    /**
     * @param array<mixed> $data
     */
    private static function int(array $data, string $key, string $file): int
    {
        $value = $data[$key] ?? null;
        if (!is_int($value)) {
            throw new RulePackException('"' . $key . '" must be a whole number in ' . basename($file));
        }
        return $value;
    }

    /**
     * @param array<mixed> $data
     * @return array<string, string>
     */
    private static function stringMap(array $data, string $key, string $file): array
    {
        $value = $data[$key] ?? [];
        if (!is_array($value)) {
            throw new RulePackException('"' . $key . '" must be a mapping in ' . basename($file));
        }
        $out = [];
        foreach ($value as $field => $wanted) {
            if (!is_string($field) || !is_scalar($wanted)) {
                throw new RulePackException('"' . $key . '" must map field names to values in ' . basename($file));
            }
            $out[$field] = (string) $wanted;
        }
        return $out;
    }

    /**
     * @param array<mixed> $data
     * @return list<string>
     */
    private static function stringList(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if (is_string($value)) {
            return [$value];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_scalar($item)) {
                $out[] = (string) $item;
            }
        }
        return $out;
    }
}
