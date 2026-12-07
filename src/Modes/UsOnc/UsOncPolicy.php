<?php

/**
 * US ONC additions to the review workflow.
 *
 * Assessing a finding also records its certification impact and, for
 * SED-covered criteria, whether the safety-enhanced design evidence still
 * describes the workflow. A finding that needs a re-test cannot be signed off
 * until every affected criterion has a passing result, a certification lead
 * other than the signer has approved it (when dual sign-off is on), and, for
 * changes the ONC-ACB must hear about, the notification is referenced.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UsOnc;

use OpenEMR\Modules\Sentinel\Domain\FindingState;
use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\State\Change;
use OpenEMR\Modules\Sentinel\Workflow\Finding;
use OpenEMR\Modules\Sentinel\Workflow\ModePolicy;
use OpenEMR\Modules\Sentinel\Workflow\TransitionRequest;

final readonly class UsOncPolicy implements ModePolicy
{
    public const FIELDS = ['certification_impact', 'sed_impact', 'sed_note', 'acb_reference'];

    public function __construct(
        private CriteriaMap $map,
        private TestResultRepository $results,
        private SettingsRepository $settings,
    ) {
    }

    public function annotate(Rule $rule, Change $change, \DateTimeImmutable $now): array
    {
        return OncFindingData::fromRule($rule, $change, (int) $now->format('Y'), $this->map)->toArray();
    }

    public function fieldNames(): array
    {
        return self::FIELDS;
    }

    public function check(Finding $finding, TransitionRequest $request, ?int $changeActorUserId): array
    {
        $data = OncFindingData::fromArray($finding->modeData);
        return match ($request->target) {
            FindingState::Assessed, FindingState::NotHazard => self::assessmentProblems(
                $data,
                $request->modeField('certification_impact'),
                $request->modeField('sed_impact'),
                $request->modeField('sed_note'),
            ),
            FindingState::SignedOff => self::signOffProblems(
                $request->modeField('acb_reference') === '' ? $data : $data->withAcbReference($request->modeField('acb_reference')),
                $this->results->forFinding($finding->id),
                $request->actorUserId,
                $this->settings->oncDualSignOff(),
            ),
            FindingState::Open, FindingState::Mitigated, FindingState::Accepted => [],
        };
    }

    public function apply(Finding $finding, TransitionRequest $request): array
    {
        $data = OncFindingData::fromArray($finding->modeData);
        $impact = CertificationImpact::tryFrom($request->modeField('certification_impact'));
        if (in_array($request->target, [FindingState::Assessed, FindingState::NotHazard], true) && $impact !== null) {
            $data = $data->withAssessment($impact, self::yesNo($request->modeField('sed_impact')), $request->modeField('sed_note'));
        }
        if ($request->target === FindingState::SignedOff && $request->modeField('acb_reference') !== '') {
            $data = $data->withAcbReference($request->modeField('acb_reference'));
        }
        return $data->toArray();
    }

    /**
     * @return list<string>
     */
    public static function assessmentProblems(OncFindingData $data, string $impact, string $sedImpact, string $sedNote): array
    {
        $errors = [];
        if (CertificationImpact::tryFrom($impact) === null) {
            $errors[] = 'Choose the certification impact.';
        }
        if ($data->sedReview) {
            $sed = self::yesNo($sedImpact);
            if ($sed === null) {
                $errors[] = 'Say whether the safety-enhanced design (g)(3) evidence needs updating.';
            } elseif ($sed && $sedNote === '') {
                $errors[] = 'Describe what in the SED evidence needs updating.';
            }
        }
        return $errors;
    }

    /**
     * @param list<TestResult> $results
     * @return list<string>
     */
    public static function signOffProblems(OncFindingData $data, array $results, int $signerUserId, bool $dualSignOff): array
    {
        if ($data->impact === null) {
            return ['Record the certification impact before signing off.'];
        }
        if (!$data->impact->needsRetest()) {
            return [];
        }
        $errors = [];
        $gap = self::retestGap($data, $results);
        if ($gap !== null) {
            $errors[] = $gap;
        }
        if ($data->impact === CertificationImpact::RetestNotify && $data->acbReference === '') {
            $errors[] = 'Enter the reference or date of the ONC-ACB notification.';
        }
        if ($dualSignOff) {
            if ($data->certApprovedBy === null) {
                $errors[] = 'A certification lead must approve the re-test results first.';
            } elseif ($data->certApprovedBy === $signerUserId) {
                $errors[] = 'You approved the certification side, so a different person must sign off.';
            }
        }
        return $errors;
    }

    /**
     * Why the re-tests are not yet enough, or null when every criterion has passed.
     *
     * @param list<TestResult> $results oldest first
     */
    public static function retestGap(OncFindingData $data, array $results): ?string
    {
        if ($data->criteria === []) {
            foreach ($results as $result) {
                if ($result->outcome === TestOutcome::Pass) {
                    return null;
                }
            }
            return 'Record a passing re-test first.';
        }
        $latest = TestResult::latestByCriterion($results);
        $missing = array_values(array_filter(
            $data->criteria,
            static fn (string $criterion): bool => ($latest[$criterion] ?? null)?->outcome !== TestOutcome::Pass,
        ));
        return $missing === [] ? null : 'These criteria have no passing re-test yet: ' . implode(', ', $missing) . '.';
    }

    private static function yesNo(string $value): ?bool
    {
        return match ($value) {
            'yes' => true,
            'no' => false,
            default => null,
        };
    }
}
