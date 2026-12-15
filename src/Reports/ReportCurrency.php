<?php

/**
 * Whether the signed safety change report still describes the installed system.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Reports;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckResult;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckStatus;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Rules\RulePackRepository;
use OpenEMR\Modules\Sentinel\Scan\ScanHealth;
use OpenEMR\Modules\Sentinel\State\Change;
use OpenEMR\Modules\Sentinel\State\StateRepository;
use OpenEMR\Modules\Sentinel\Workflow\FindingRepository;

final readonly class ReportCurrency
{
    public function __construct(
        private ReportRepository $reports,
        private StateRepository $state,
        private RulePackRepository $rulePacks,
        private FindingRepository $findings,
        private RuleMatcher $matcher,
        private ScanHealth $health,
        private string $openemrVersion,
    ) {
    }

    /**
     * What a report for a period ending at $to covers.
     *
     * @return ?SafetySnapshot null when no scan has completed, so there is nothing to bind a report to
     */
    public function snapshot(ModeId $mode, string $to): ?SafetySnapshot
    {
        if ($this->state->lastScanStartedAt() === null) {
            return null;
        }
        return new SafetySnapshot($this->state->lastChangeId($to), $this->state->fingerprints(), self::hashes($this->rulePacks->active([$mode])));
    }

    /**
     * Whether a mode's signed report still covers the installed system.
     */
    public function check(ModeId $mode): CheckResult
    {
        $kind = ReportKind::forMode($mode);
        $signed = $this->reports->signedReports($kind, $this->openemrVersion);
        if ($signed === []) {
            return new CheckResult(CheckStatus::Gap, 'No signed ' . $kind->label() . ' for OpenEMR ' . $this->openemrVersion . '.');
        }
        // The report reaching furthest into the change history, not the last one signed: signing an older period again covers less.
        $signedAt = '';
        $snapshot = null;
        foreach ($signed as $report) {
            if ($report['snapshot'] !== null && ($snapshot === null || $report['snapshot']->lastChangeId >= $snapshot->lastChangeId)) {
                $signedAt = $report['signed_at'];
                $snapshot = $report['snapshot'];
            }
        }
        if ($snapshot === null) {
            return new CheckResult(CheckStatus::Partial, 'The report was signed before Sentinel recorded what a report covers. Sign a new one.');
        }
        $packs = $this->rulePacks->active([$mode]);
        $changedSources = [];
        $reviewed = 0;
        $unreviewed = 0;
        $reviews = $this->findings->reviews($mode);
        foreach ($this->state->changesAfter($snapshot->lastChangeId) as ['id' => $id, 'detected_at' => $detectedAt, 'change' => $change]) {
            if ($change->kind !== ChangeKind::Existing) {
                $changedSources[$change->source->value] = true;
            }
            $isReviewed = $this->reviewed($id, $detectedAt, $change, $packs, $reviews);
            if ($isReviewed === true) {
                $reviewed++;
            } elseif ($isReviewed === false) {
                $unreviewed++;
            }
        }
        return self::evaluate(
            $kind,
            $signedAt,
            $unreviewed,
            $reviewed,
            self::hashes($packs) !== $snapshot->packs,
            self::unexplained($snapshot->fingerprints, $this->state->fingerprints(), array_keys($changedSources)),
            $this->health->problems($mode),
        );
    }

    /**
     * @param list<string> $unexplained watched sources whose fingerprint differs although no change was recorded
     * @param list<string> $problems    reasons scanning may have missed something
     */
    public static function evaluate(ReportKind $kind, string $signedAt, int $unreviewed, int $reviewed, bool $packsChanged, array $unexplained, array $problems): CheckResult
    {
        $detail = 'Signed ' . $signedAt . '. ';
        if ($unreviewed > 0) {
            return new CheckResult(CheckStatus::Gap, $detail . sprintf('%d %s change(s) since are not signed off; %d are.', $unreviewed, $kind->relevance(), $reviewed));
        }
        if ($problems !== []) {
            return new CheckResult(CheckStatus::NotChecked, $detail . 'Whether it is still current cannot be confirmed. ' . implode(' ', $problems));
        }
        $reasons = [];
        if ($reviewed > 0) {
            $reasons[] = sprintf('%d %s change(s) since have been signed off but are not in a signed report.', $reviewed, $kind->relevance());
        }
        if ($packsChanged) {
            $reasons[] = 'The approved rule packs have changed since.';
        }
        if ($unexplained !== []) {
            $labels = array_map(static fn (string $s): string => SourceType::tryFrom($s)?->label() ?? $s, $unexplained);
            $reasons[] = 'What Sentinel watches has changed since (' . implode(', ', $labels) . ').';
        }
        return $reasons === []
            ? new CheckResult(CheckStatus::Met, $detail . 'No ' . $kind->relevance() . ' change since.')
            : new CheckResult(CheckStatus::Partial, $detail . implode(' ', $reasons) . ' Sign a new report.');
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $now
     * @param list<string>          $changedSources sources with recorded changes, which explain a difference
     * @return list<string>
     */
    public static function unexplained(array $before, array $now, array $changedSources): array
    {
        $out = [];
        foreach (array_unique([...array_keys($before), ...array_keys($now)]) as $source) {
            if (($before[$source] ?? null) !== ($now[$source] ?? null) && !in_array($source, $changedSources, true)) {
                $out[] = $source;
            }
        }
        return $out;
    }

    /**
     * Whether every rule a change matches has a finding signed off after it.
     *
     * Rules are matched again here, so a change recorded while a pack was not
     * approved, which raised no finding, still counts as unreviewed.
     *
     * @param list<RulePack> $packs
     * @param array{items: array<string, string>, changes: array<int, array<string, bool>>} $reviews see FindingRepository::reviews()
     * @return ?bool null when no rule of the mode covers the change
     */
    private function reviewed(int $id, string $detectedAt, Change $change, array $packs, array $reviews): ?bool
    {
        if ($change->source === SourceType::Operation) {
            // A condition of the running system, judged by its own readiness check; nothing installed changed.
            return null;
        }
        $raised = $reviews['changes'][$id] ?? [];
        if ($change->kind === ChangeKind::Existing) {
            return $raised === [] ? null : !in_array(false, $raised, true);
        }
        $hits = $this->matcher->matchPacks($change, $packs);
        foreach ($hits as ['rule' => $rule]) {
            $signedOff = $reviews['items'][FindingRepository::itemId($rule->id, $change->source, $rule->findingKey($change))] ?? '';
            if ($signedOff < $detectedAt && !($raised[$rule->id] ?? false)) {
                return false;
            }
        }
        return $hits === [] ? null : true;
    }

    /**
     * @param list<RulePack> $packs
     * @return array<string, string>
     */
    private static function hashes(array $packs): array
    {
        $out = [];
        foreach ($packs as $pack) {
            $out[$pack->name] = $pack->sha256;
        }
        ksort($out);
        return $out;
    }
}
