<?php

/**
 * Whether scanning is working, so a check that relies on it is never reported as met on stale or missing evidence.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\ScanTrigger;
use OpenEMR\Modules\Sentinel\Rules\RulePackRepository;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;
use Psr\Clock\ClockInterface;

final readonly class ScanHealth
{
    /** Scans run hourly; a full day without one means the schedule has stopped. */
    public const MAX_AGE_HOURS = 24;

    public function __construct(
        private RulePackRepository $rulePacks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Reasons the findings for a mode may be incomplete; empty when scanning is current.
     *
     * @return list<string>
     */
    public function problems(ModeId $mode): array
    {
        $total = 0;
        $unapproved = [];
        foreach ($this->rulePacks->all() as $pack) {
            if ($pack->mode === $mode) {
                $total++;
                if ($this->rulePacks->approval($pack) === null) {
                    $unapproved[] = $pack->name . ' v' . $pack->version;
                }
            }
        }
        $problems = self::scanProblems($this->recentScans(), $this->clock->now());
        if ($total === 0) {
            $problems[] = 'No rule pack for this mode could be read.';
        }
        if ($unapproved !== []) {
            $problems[] = 'Rule packs waiting for approval, so their rules raise nothing: ' . implode(', ', $unapproved) . '.';
        }
        return $problems;
    }

    /**
     * @param list<array{started_at: string, status: string}> $scans full scans, newest first
     * @return list<string>
     */
    public static function scanProblems(array $scans, \DateTimeImmutable $now): array
    {
        $limit = $now->modify('-' . self::MAX_AGE_HOURS . ' hours')->format('Y-m-d H:i:s');
        $stuck = $now->modify('-1 hour')->format('Y-m-d H:i:s');
        foreach ($scans as $scan) {
            if ($scan['status'] === 'running' && $scan['started_at'] >= $stuck) {
                continue;
            }
            if ($scan['status'] !== 'complete') {
                return ['The last scan, started ' . $scan['started_at'] . ', did not finish.'];
            }
            return $scan['started_at'] < $limit
                ? [sprintf('The last scan was %s, more than %d hours ago.', $scan['started_at'], self::MAX_AGE_HOURS)]
                : [];
        }
        return ['No scan has completed yet.'];
    }

    /**
     * @return list<array{started_at: string, status: string}>
     */
    private function recentScans(): array
    {
        return array_map(
            static fn (array $row): array => ['started_at' => RowValue::get($row, 'started_at') ?? '', 'status' => RowValue::get($row, 'status') ?? ''],
            RowValue::rows(QueryUtils::fetchRecords(
                'SELECT `started_at`, `status` FROM `mod_sentinel_scan` WHERE `trigger_kind` NOT IN (?, ?) ORDER BY `id` DESC LIMIT 5',
                ScanTrigger::partialValues(),
            )),
        );
    }
}
