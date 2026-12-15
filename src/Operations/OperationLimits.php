<?php

/**
 * The limits a rule sets for an operational check. They are part of the rule pack, so approving the pack approves them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Operations;

final readonly class OperationLimits
{
    /**
     * @param int $olderThanHours an item counts once it has waited this long
     * @param int $withinDays     items older than this are left out; 0 counts them all
     * @param int $max            how many may wait before the check is over its limit
     */
    public function __construct(
        public int $olderThanHours,
        public int $withinDays,
        public int $max,
    ) {
        if ($olderThanHours < 0 || $withinDays < 0 || $max < 0) {
            throw new \DomainException('Operational limits cannot be negative');
        }
        if ($withinDays > 0 && $withinDays * 24 <= $olderThanHours) {
            throw new \DomainException('The window must be longer than the waiting time, or nothing would ever count');
        }
    }

    /**
     * The limits in words, as shown next to a result.
     */
    public function describe(): string
    {
        $parts = [];
        if ($this->olderThanHours > 0) {
            $parts[] = 'waiting over ' . ($this->olderThanHours % 24 === 0 ? intdiv($this->olderThanHours, 24) . ' day(s)' : $this->olderThanHours . ' hour(s)');
        }
        if ($this->withinDays > 0) {
            $parts[] = 'from the last ' . $this->withinDays . ' days';
        }
        $parts[] = 'at most ' . $this->max;
        return implode(', ', $parts);
    }
}
