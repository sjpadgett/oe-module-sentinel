<?php

/**
 * Finds rule packs on disk and records their clinical approval.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Rules;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;
use OpenEMR\Modules\Sentinel\Scan\WatchList;
use Psr\Log\LoggerInterface;

final readonly class RulePackRepository
{
    /**
     * @param list<string> $directories directories holding *.yaml packs
     */
    public function __construct(
        private array $directories,
        private RulePackParser $parser,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Every pack in use. A pack in a later directory replaces one of the same
     * name and mode in an earlier one, so a site can set its own limits without
     * the shipped pack staying unapproved.
     *
     * @return list<RulePack>
     */
    public function all(): array
    {
        $packs = [];
        foreach ($this->onDisk() as $pack) {
            $packs[self::id($pack)] = $pack;
        }
        return array_values($packs);
    }

    /**
     * Versions of the packs that another pack of the same name replaces, keyed by name.
     *
     * @return array<string, int>
     */
    public function replaced(): array
    {
        $seen = [];
        $out = [];
        foreach ($this->onDisk() as $pack) {
            $earlier = $seen[self::id($pack)] ?? null;
            if ($earlier !== null) {
                $out[$pack->name] = $earlier;
            }
            $seen[self::id($pack)] = $pack->version;
        }
        return $out;
    }

    private static function id(RulePack $pack): string
    {
        return $pack->mode->value . '/' . $pack->name;
    }

    /**
     * Every pack on disk that parses. Packs that fail to parse are logged and skipped.
     *
     * @return list<RulePack>
     */
    private function onDisk(): array
    {
        $packs = [];
        foreach ($this->directories as $dir) {
            $files = glob(rtrim($dir, '/\\') . '/*.yaml');
            if ($files === false) {
                continue;
            }
            sort($files);
            foreach ($files as $file) {
                $yaml = file_get_contents($file);
                if ($yaml === false) {
                    continue;
                }
                try {
                    $packs[] = $this->parser->parse($yaml, $file);
                } catch (RulePackException $e) {
                    $this->logger->error('Sentinel rule pack skipped', ['file' => basename($file), 'exception' => $e]);
                }
            }
        }
        return $packs;
    }

    /**
     * Packs that are approved in their current form and belong to an enabled mode.
     *
     * @param list<ModeId> $enabledModes
     * @return list<RulePack>
     */
    public function active(array $enabledModes): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (RulePack $pack): bool => in_array($pack->mode, $enabledModes, true) && $this->approval($pack) !== null,
        ));
    }

    /**
     * Packs of an enabled mode whose current version is not approved, so scans and reports leave them out.
     *
     * @param list<ModeId> $enabledModes
     * @return list<RulePack>
     */
    public function awaitingApproval(array $enabledModes): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (RulePack $pack): bool => in_array($pack->mode, $enabledModes, true) && $this->approval($pack) === null,
        ));
    }

    /**
     * @return ?array{approved_by: int, approved_at: string, registration: string}
     */
    public function approval(RulePack $pack): ?array
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `approved_by`, `approved_at`, `registration` FROM `mod_sentinel_rulepack` WHERE `name` = ? AND `version` = ? AND `sha256` = ?',
            [$pack->name, $pack->version, $pack->sha256],
        ));
        if ($rows === []) {
            return null;
        }
        return [
            'approved_by' => (int) (RowValue::get($rows[0], 'approved_by') ?? '0'),
            'approved_at' => RowValue::get($rows[0], 'approved_at') ?? '',
            'registration' => RowValue::get($rows[0], 'registration') ?? '',
        ];
    }

    public function approve(RulePack $pack, int $userId, string $registration, \DateTimeImmutable $now): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT IGNORE INTO `mod_sentinel_rulepack` (`name`, `version`, `sha256`, `approved_by`, `approved_at`, `registration`) VALUES (?, ?, ?, ?, ?, ?)',
            [$pack->name, $pack->version, $pack->sha256, $userId, $now->format('Y-m-d H:i:s'), $registration],
        );
    }

    public function find(string $name): ?RulePack
    {
        foreach ($this->all() as $pack) {
            if ($pack->name === $name) {
                return $pack;
            }
        }
        return null;
    }

    /**
     * The lists, settings and layouts the scanners must read for these packs.
     *
     * @param list<RulePack> $packs
     */
    public static function watchList(array $packs): WatchList
    {
        $lists = [];
        $globals = [];
        $layouts = [];
        foreach ($packs as $pack) {
            foreach ($pack->rules as $rule) {
                foreach ($rule->targets as $target) {
                    match ($rule->source) {
                        SourceType::ListOption => $lists[$target] = true,
                        SourceType::GlobalSetting => $globals[$target] = true,
                        SourceType::Layout => $layouts[$target] = true,
                        SourceType::File, SourceType::ClinicalRule, SourceType::Terminology, SourceType::SmartClient, SourceType::DsiAttribute, SourceType::Module, SourceType::Operation => null,
                    };
                }
            }
        }
        $sorted = static function (array $set): array {
            $keys = array_map('strval', array_keys($set));
            sort($keys);
            return $keys;
        };
        return new WatchList($sorted($lists), $sorted($globals), $sorted($layouts));
    }
}
