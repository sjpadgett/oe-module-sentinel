<?php

/**
 * What one OpenEMR database upgrade script (sql/X-to-Y_upgrade.sql) changes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Upgrade;

final readonly class UpgradeScript
{
    /**
     * @param list<SqlTouch> $touches writes to watched tables
     * @param list<string>   $tables  tables whose structure the script creates, alters or drops
     */
    public function __construct(
        public string $name,
        public string $from,
        public string $to,
        public array $touches,
        public array $tables,
    ) {
    }

    /**
     * The versions in an upgrade script's file name, e.g. 8_1_0-to-8_2_0_upgrade.sql.
     *
     * @return ?array{string, string} from and to, dotted
     */
    public static function versions(string $fileName): ?array
    {
        if (preg_match('/^(\d+_\d+_\d+)-to-(\d+_\d+_\d+)_upgrade\.sql$/', $fileName, $m) !== 1) {
            return null;
        }
        return [str_replace('_', '.', $m[1]), str_replace('_', '.', $m[2])];
    }

    /**
     * Whether a site upgrading from one version to another runs this script.
     */
    public function appliesBetween(string $installed, string $target): bool
    {
        $installed = self::numeric($installed);
        $target = self::numeric($target);
        return version_compare($this->from, $installed, '>=') && version_compare($this->to, $target, '<=');
    }

    /**
     * The major.minor.patch part of a version such as 8.7.0-dev.
     */
    public static function numeric(string $version): string
    {
        return preg_match('/^\d+\.\d+\.\d+/', $version, $m) === 1 ? $m[0] : '0.0.0';
    }

    /**
     * @return array{from: string, to: string, tables: list<string>, touches: list<array{table: string, kind: string, keys: array<string, list<string>>, fields: list<string>, values: array<string, ?string>}>}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'tables' => $this->tables,
            'touches' => array_map(static fn (SqlTouch $t): array => $t->toArray(), $this->touches),
        ];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(string $name, array $data): ?self
    {
        $from = $data['from'] ?? null;
        $to = $data['to'] ?? null;
        if (!is_string($from) || !is_string($to)) {
            return null;
        }
        $touches = [];
        foreach (is_array($data['touches'] ?? null) ? $data['touches'] : [] as $touch) {
            $parsed = is_array($touch) ? SqlTouch::fromArray($touch) : null;
            if ($parsed !== null) {
                $touches[] = $parsed;
            }
        }
        $tables = is_array($data['tables'] ?? null) ? array_values(array_filter($data['tables'], is_string(...))) : [];
        return new self($name, $from, $to, $touches, $tables);
    }
}
