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
            if ($changeKind === null) {
                throw new RulePackException('Unknown change kind "' . $kind . '" in ' . basename($file));
            }
            $when[] = $changeKind;
        }
        if ($when === []) {
            $when = ChangeKind::cases();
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
        );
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
