<?php

/**
 * Tamper-evident chaining of finding history events.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Workflow;

final class HashChain
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * @param array<string, mixed> $payload
     */
    public static function hash(string $prevHash, array $payload): string
    {
        return hash('sha256', $prevHash . json_encode(self::canonical($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * True when every event links to the one before it and its hash matches its payload.
     *
     * @param list<array{payload: array<string, mixed>, prev_hash: string, hash: string}> $events oldest first
     */
    public static function verify(array $events): bool
    {
        $expectedPrev = self::GENESIS;
        foreach ($events as $event) {
            if (!hash_equals($expectedPrev, $event['prev_hash'])) {
                return false;
            }
            if (!hash_equals(self::hash($event['prev_hash'], $event['payload']), $event['hash'])) {
                return false;
            }
            $expectedPrev = $event['hash'];
        }
        return true;
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        return array_map(self::canonical(...), $value);
    }
}
