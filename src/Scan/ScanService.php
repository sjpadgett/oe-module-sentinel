<?php

/**
 * Runs one scan: reads every watched source, compares it with the last known
 * state, records the changes and raises findings for changes that match an
 * approved rule.
 *
 * A scope seen for the first time only records its state. That way installing
 * Sentinel, or approving a pack that watches a new list, does not flood the
 * review queue with "added" findings for things that were already there.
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
use OpenEMR\Modules\Sentinel\Attribution\AuditLogAttributor;
use OpenEMR\Modules\Sentinel\Domain\ScanTrigger;
use OpenEMR\Modules\Sentinel\Realtime\SaveTarget;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePackRepository;
use OpenEMR\Modules\Sentinel\Scan\Scanner\CodeScanner;
use OpenEMR\Modules\Sentinel\Operations\Surveillance;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\State\Differ;
use OpenEMR\Modules\Sentinel\State\ScanSummary;
use OpenEMR\Modules\Sentinel\State\StateRepository;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestException;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestStore;
use OpenEMR\Modules\Sentinel\Workflow\FindingService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final readonly class ScanService
{
    private const LOCK_NAME = 'oe_module_sentinel_scan';

    /**
     * @param list<ScannerInterface> $scanners
     */
    public function __construct(
        private array $scanners,
        private StateRepository $state,
        private Differ $differ,
        private RulePackRepository $rulePacks,
        private RuleMatcher $matcher,
        private FindingService $findings,
        private AuditLogAttributor $attributor,
        private SettingsRepository $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private string $openemrVersion,
        private ExistingConditions $existing,
        private ManifestStore $manifests,
        private Surveillance $surveillance,
    ) {
    }

    /**
     * @return ?ScanSummary null when another scan is already running
     */
    public function run(ScanTrigger $trigger): ?ScanSummary
    {
        $locked = QueryUtils::fetchSingleValue('SELECT GET_LOCK(?, 0) AS `got`', 'got', [self::LOCK_NAME]);
        if ($locked !== 1 && $locked !== '1') {
            $this->logger->info('Sentinel scan skipped: another scan is running', ['trigger' => $trigger->value]);
            return null;
        }
        try {
            return $this->scan($trigger);
        } finally {
            QueryUtils::fetchSingleValue('SELECT RELEASE_LOCK(?) AS `released`', 'released', [self::LOCK_NAME]);
        }
    }

    /**
     * Scan only the scopes a user just saved, straight after the save, and
     * attribute the changes the save made to that user.
     *
     * A scope that has never been scanned is left for the next full scan to
     * baseline, so a first save does not report the whole scope as changed.
     *
     * @param list<SaveTarget> $targets
     * @return ?ScanSummary null when another scan is running (the next scheduled scan picks the change up)
     */
    public function runSaved(array $targets): ?ScanSummary
    {
        $byScope = [];
        foreach ($targets as $target) {
            $byScope[$target->scope] = isset($byScope[$target->scope]) ? $byScope[$target->scope]->merge($target) : $target;
        }
        if ($byScope === []) {
            return new ScanSummary();
        }
        $locked = QueryUtils::fetchSingleValue('SELECT GET_LOCK(?, 0) AS `got`', 'got', [self::LOCK_NAME]);
        if ($locked !== 1 && $locked !== '1') {
            $this->logger->info('Sentinel save scan skipped: another scan is running', ['scopes' => array_keys($byScope)]);
            return null;
        }
        try {
            return $this->scanSaved($byScope);
        } finally {
            QueryUtils::fetchSingleValue('SELECT RELEASE_LOCK(?) AS `released`', 'released', [self::LOCK_NAME]);
        }
    }

    /**
     * @param array<string, SaveTarget> $byScope
     */
    private function scanSaved(array $byScope): ScanSummary
    {
        $packs = $this->rulePacks->active($this->settings->enabledModes());
        $watch = RulePackRepository::watchList($packs);
        $known = $this->state->knownScopes();
        $since = $this->state->lastScanStartedAt();
        $summary = new ScanSummary();
        $scanId = null;
        try {
            foreach ($this->scanners as $scanner) {
                $scopes = array_values(array_filter(
                    $scanner->scopes($watch),
                    static fn (string $scope): bool => isset($byScope[$scope], $known[$scope]),
                ));
                if ($scopes === []) {
                    continue;
                }
                $scanId ??= $this->state->startScan(ScanTrigger::Save, $this->openemrVersion, $this->clock->now());
                $after = [];
                foreach ($scanner->scan($watch) as $item) {
                    if (isset($byScope[$item->scope])) {
                        $after[$item->scope][$item->key] = $item;
                        $summary->itemsScanned++;
                    }
                }
                foreach ($scopes as $scope) {
                    $this->processScope($scope, $after[$scope] ?? [], $packs, $scanId, ScanTrigger::Save, $since, $summary, $byScope[$scope]);
                }
            }
            if ($scanId !== null) {
                $this->state->finishScan($scanId, $summary, 'complete', $this->clock->now());
            }
        } catch (\Throwable $e) {
            if ($scanId !== null) {
                $this->state->finishScan($scanId, $summary, 'failed', $this->clock->now());
            }
            throw $e;
        }
        return $summary;
    }

    private function scan(ScanTrigger $trigger): ScanSummary
    {
        $packs = $this->rulePacks->active($this->settings->enabledModes());
        $watch = RulePackRepository::watchList($packs);
        $known = $this->state->knownScopes();
        $since = $this->state->lastScanStartedAt();
        $scanId = $this->state->startScan($trigger, $this->openemrVersion, $this->clock->now());
        $summary = new ScanSummary();
        $covered = [];
        $current = [];

        try {
            foreach ($this->scanners as $scanner) {
                $byScope = [];
                foreach ($scanner->scan($watch) as $item) {
                    $byScope[$item->scope][$item->key] = $item;
                    $summary->itemsScanned++;
                }
                $current += $byScope;
                foreach ($scanner->scopes($watch) as $scope) {
                    $covered[] = $scope;
                    $after = $byScope[$scope] ?? [];
                    if (!isset($known[$scope])) {
                        $this->state->saveMany(array_values($after), $this->clock->now());
                        $summary->scopesInitialised++;
                        continue;
                    }
                    $this->processScope($scope, $after, $packs, $scanId, $trigger, $since, $summary);
                }
            }
            $this->state->markScopesInitialised($covered);
            $this->raiseExisting($packs, $current, $scanId, $summary);
            $summary->findingsRaised += $this->surveillance->run($scanId, $packs);
            $this->state->finishScan($scanId, $summary, 'complete', $this->clock->now());
        } catch (\Throwable $e) {
            $this->state->finishScan($scanId, $summary, 'failed', $this->clock->now());
            throw $e;
        }

        $this->logger->info('Sentinel scan complete', [
            'trigger' => $trigger->value,
            'items' => $summary->itemsScanned,
            'changes' => $summary->changesFound,
            'findings' => $summary->findingsRaised,
        ]);
        return $summary;
    }

    /**
     * Raise a finding for each unsafe condition already in the installed system.
     *
     * Runs on every full scan, not only the first, so a pack approved later is
     * applied to what is already there. A condition gets one finding: once it
     * has been reviewed, only a change raises it again.
     *
     * @param list<\OpenEMR\Modules\Sentinel\Rules\RulePack> $packs
     * @param array<string, array<string, SnapshotItem>>    $current
     */
    private function raiseExisting(array $packs, array $current, int $scanId, ScanSummary $summary): void
    {
        $hits = $this->existing->assess($packs, $current);
        $drift = $packs === [] ? null : $this->releaseDrift($current[CodeScanner::SCOPE] ?? []);
        if ($drift !== null) {
            $hits = [...$hits, ...$this->existing->assessFiles($packs, $drift, 'OpenEMR ' . $this->openemrVersion . ' release', $this->findings->filedItems(...))];
        }
        $changeIds = [];
        foreach ($hits as ['pack' => $pack, 'rule' => $rule, 'change' => $change]) {
            if ($this->findings->known($rule, $change)) {
                continue;
            }
            $now = $this->clock->now();
            $id = $change->scope . "\n" . $change->key;
            $changeIds[$id] ??= $this->state->recordChange($scanId, $change, null, 'existing', $now);
            $this->findings->raiseExisting($changeIds[$id], $change, $rule, $pack, $now);
            $summary->findingsRaised++;
        }
    }

    /**
     * Core files that differ from the installed release, when a manifest signed
     * by a trusted key describes it.
     *
     * @param array<string, SnapshotItem> $files
     * @return ?array{modified: list<string>, missing: list<string>, added: list<string>}
     */
    private function releaseDrift(array $files): ?array
    {
        try {
            $manifest = $this->manifests->load($this->openemrVersion);
        } catch (ManifestException $e) {
            $this->logger->warning('Sentinel could not compare the installed code with its release', ['exception' => $e]);
            return null;
        }
        if ($manifest === null || $manifest->signedBy === null || $files === []) {
            return null;
        }
        return $manifest->compare(array_map(static fn (SnapshotItem $item): string => $item->hash, $files));
    }

    /**
     * @param array<string, SnapshotItem>                      $after
     * @param list<\OpenEMR\Modules\Sentinel\Rules\RulePack> $packs
     */
    private function processScope(string $scope, array $after, array $packs, int $scanId, ScanTrigger $trigger, ?string $since, ScanSummary $summary, ?SaveTarget $saved = null): void
    {
        $before = $this->state->load($scope);
        $changes = $this->differ->diff($before, $after);
        $this->state->saveMany($this->differ->widened($before, $after), $this->clock->now());
        foreach ($changes as $change) {
            $now = $this->clock->now();
            if ($saved !== null && $saved->actorUserId !== null && $saved->covers($change->key)) {
                $actor = $saved->actorUserId;
                $attribution = 'saved_by';
            } else {
                $actor = $this->attributor->actorFor($change, $since);
                $attribution = $actor !== null ? 'audit_log' : $trigger->defaultAttribution();
            }
            $changeId = $this->state->recordChange($scanId, $change, $actor, $attribution, $now);
            $item = $after[$change->key] ?? null;
            if ($item === null) {
                $this->state->delete($change->scope, $change->key);
            } else {
                $this->state->save($item, $now);
            }
            $summary->changesFound++;
            foreach ($this->matcher->matchPacks($change, $packs) as ['pack' => $pack, 'rule' => $rule]) {
                if ($this->findings->raise($changeId, $change, $rule, $pack, $now, $this->openemrVersion) !== null) {
                    $summary->findingsRaised++;
                }
            }
        }
    }
}
