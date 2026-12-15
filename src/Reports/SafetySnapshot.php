<?php

/**
 * The system a signed safety change report covers: watched state, rule packs and the last change it includes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Reports;

final readonly class SafetySnapshot
{
    /**
     * @param int                   $lastChangeId last recorded change inside the report's period
     * @param array<string, string> $fingerprints watched source => fingerprint of all its items
     * @param array<string, string> $packs        approved rule pack => SHA-256
     */
    public function __construct(
        public int $lastChangeId,
        public array $fingerprints,
        public array $packs,
    ) {
    }

    public function toJson(): string
    {
        return json_encode([
            'last_change_id' => $this->lastChangeId,
            'fingerprints' => $this->fingerprints,
            'packs' => $this->packs,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return ?self null for a report signed before snapshots were recorded, or one that cannot be read
     */
    public static function fromJson(?string $json): ?self
    {
        $data = $json === null || $json === '' ? null : json_decode($json, true);
        if (!is_array($data) || !is_int($data['last_change_id'] ?? null)) {
            return null;
        }
        return new self($data['last_change_id'], self::strings($data['fingerprints'] ?? null), self::strings($data['packs'] ?? null));
    }

    /**
     * @return array<string, string>
     */
    private static function strings(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            if (is_string($item)) {
                $out[(string) $key] = $item;
            }
        }
        return $out;
    }
}
