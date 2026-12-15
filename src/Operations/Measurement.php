<?php

/**
 * What a probe found for one operational check: totals and dates only, never patient data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Operations;

final readonly class Measurement
{
    /**
     * @param int     $count  items past the waiting time
     * @param ?string $oldest date of the oldest of them
     * @param string  $detail what was counted or, when not used, why there is nothing to check
     */
    private function __construct(
        public bool $used,
        public int $count,
        public ?string $oldest,
        public string $detail,
    ) {
    }

    public static function counted(int $count, ?string $oldest, string $detail = ''): self
    {
        return new self(true, $count, $count === 0 ? null : $oldest, $detail);
    }

    public static function notUsed(string $reason): self
    {
        return new self(false, 0, null, $reason);
    }
}
