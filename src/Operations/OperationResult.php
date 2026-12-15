<?php

/**
 * The latest result of one rule's operational check, and how it follows from the one before.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Operations;

final readonly class OperationResult
{
    /** A backlog that doubles, by at least this many items, is raised again. */
    private const WORSE_BY = 5;

    /**
     * @param ?string $breachSince when the check went over its limit; kept while it cannot be measured
     * @param int     $raisedCount the count when a finding was last raised for this breach
     */
    public function __construct(
        public OperationStatus $status,
        public int $count,
        public ?string $oldest,
        public string $detail,
        public string $checkedAt,
        public ?string $breachSince = null,
        public int $raisedCount = 0,
    ) {
    }

    /**
     * The result that follows a measurement.
     *
     * @param ?Measurement $found null when the check could not be carried out
     */
    public static function next(?self $previous, ?Measurement $found, OperationLimits $limits, string $now): self
    {
        $since = $previous?->breachSince;
        $raised = $previous === null ? 0 : $previous->raisedCount;
        if ($found === null) {
            return new self(OperationStatus::Unavailable, 0, null, 'Sentinel could not carry out this check. The OpenEMR error log has the reason.', $now, $since, $raised);
        }
        if (!$found->used || $found->count <= $limits->max) {
            return new self($found->used ? OperationStatus::Ok : OperationStatus::NotUsed, $found->count, $found->oldest, $found->detail, $now);
        }
        $raise = $since === null || $found->count >= max(2 * $raised, $raised + self::WORSE_BY);
        return new self(OperationStatus::Breach, $found->count, $found->oldest, $found->detail, $now, $since ?? $now, $raise ? $found->count : $raised);
    }

    /**
     * Whether a finding is due: the check went over its limit, or its backlog has doubled since the last one.
     */
    public function needsFinding(?self $previous): bool
    {
        return $this->status === OperationStatus::Breach
            && ($previous === null || $previous->breachSince === null || $this->raisedCount !== $previous->raisedCount);
    }

    /**
     * Whether a check that was over its limit is back within it.
     */
    public function recovered(?self $previous): bool
    {
        return $previous !== null && $previous->breachSince !== null && $this->breachSince === null;
    }
}
