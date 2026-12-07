<?php

/**
 * Pre-upgrade impact for this site: builds the report for a target release
 * and raises pre-upgrade findings from it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Upgrade;

use OpenEMR\Modules\Sentinel\Domain\ScanTrigger;
use OpenEMR\Modules\Sentinel\Rules\RulePackRepository;
use OpenEMR\Modules\Sentinel\Scan\Scanner\CodeScanner;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\State\ScanSummary;
use OpenEMR\Modules\Sentinel\State\StateRepository;
use OpenEMR\Modules\Sentinel\Workflow\FindingService;

final readonly class UpgradeService
{
    public function __construct(
        private ManifestStore $store,
        private UpgradeImpact $impact,
        private RulePackRepository $rulePacks,
        private SettingsRepository $settings,
        private StateRepository $state,
        private FindingService $findings,
        private string $installedVersion,
    ) {
    }

    public function store(): ManifestStore
    {
        return $this->store;
    }

    public function installedVersion(): string
    {
        return $this->installedVersion;
    }

    /**
     * @throws \UnexpectedValueException when there is no usable manifest for the target, or no scan yet
     */
    public function report(string $targetVersion, \DateTimeImmutable $now): ImpactReport
    {
        $target = $this->store->load($targetVersion);
        if ($target === null) {
            throw new \UnexpectedValueException('No release manifest for the target version');
        }
        $installed = $this->state->hashes(CodeScanner::SCOPE);
        if ($installed === []) {
            throw new \UnexpectedValueException('Run a scan first, so Sentinel knows the installed files');
        }
        return $this->impact->analyse(
            $this->installedVersion,
            $installed,
            $this->store->load($this->installedVersion),
            $target,
            $this->rulePacks->active($this->settings->enabledModes()),
            $now,
        );
    }

    /**
     * Raise a pre-upgrade finding for every hit that names one item exactly.
     * Running it again for the same target raises nothing new.
     *
     * @return array{created: int, existing: int, broad: int}
     */
    public function raiseFindings(ImpactReport $report, \DateTimeImmutable $now): array
    {
        $counts = ['created' => 0, 'existing' => 0, 'broad' => 0];
        $scanId = $this->state->startScan(ScanTrigger::Impact, $this->installedVersion, $now);
        $summary = new ScanSummary();
        $changeIds = [];
        try {
            foreach ($report->hits as $hit) {
                if (!$hit->exact()) {
                    $counts['broad']++;
                    continue;
                }
                $summary->itemsScanned++;
                $key = $hit->change->scope . "\n" . $hit->change->key;
                if (!isset($changeIds[$key])) {
                    $changeIds[$key] = $this->state->recordChange($scanId, $hit->change, null, ScanTrigger::Impact->defaultAttribution(), $now);
                    $summary->changesFound++;
                }
                $id = $this->findings->raisePredicted($changeIds[$key], $hit->change, $hit->rule, $hit->pack, $report->targetVersion, $hit->expectedHash(), $now);
                if ($id === null) {
                    $counts['existing']++;
                } else {
                    $counts['created']++;
                    $summary->findingsRaised++;
                }
            }
            $this->state->finishScan($scanId, $summary, 'complete', $now);
        } catch (\Throwable $e) {
            $this->state->finishScan($scanId, $summary, 'failed', $now);
            throw $e;
        }
        return $counts;
    }
}
