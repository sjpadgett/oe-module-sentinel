<?php

/**
 * Rules every state change must satisfy before it is recorded.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Workflow;

use OpenEMR\Modules\Sentinel\Domain\FindingState;

final class TransitionGuard
{
    /**
     * Problems that block the transition; empty when it may go ahead.
     *
     * @param ?int $changeActorUserId the user who made the change, when known
     * @return list<string>
     */
    public function check(Finding $finding, TransitionRequest $request, int $controlCount, ?int $changeActorUserId): array
    {
        if (!in_array($request->target, $finding->state->next(), true)) {
            return [sprintf('A finding that is %s cannot move to %s.', $finding->state->label(), $request->target->label())];
        }
        return match ($request->target) {
            FindingState::Assessed => $this->assessed($request),
            FindingState::NotHazard => $request->text('not_hazard_reason') === ''
                ? ['Give the reason this change is not a clinical hazard.']
                : [],
            FindingState::Mitigated => $this->mitigated($request, $controlCount),
            FindingState::Accepted => $this->acceptable($finding, $request),
            FindingState::SignedOff => $this->signedOff($finding, $request, $changeActorUserId),
            FindingState::Open => ['A finding cannot be moved back to open.'],
        };
    }

    /**
     * @return list<string>
     */
    private function assessed(TransitionRequest $request): array
    {
        $errors = [];
        foreach (['hazard' => 'hazard', 'cause' => 'cause', 'effect' => 'effect', 'harm' => 'possible harm', 'existing_controls' => 'existing controls'] as $field => $label) {
            if ($request->text($field) === '') {
                $errors[] = sprintf('Record the %s.', $label);
            }
        }
        if ($request->severity === null || $request->likelihood === null) {
            $errors[] = 'Choose a severity and a likelihood.';
        }
        return $errors;
    }

    /**
     * @return list<string>
     */
    private function mitigated(TransitionRequest $request, int $controlCount): array
    {
        $errors = [];
        if ($controlCount < 1) {
            $errors[] = 'Add at least one control before marking the finding mitigated.';
        }
        if ($request->residualSeverity === null || $request->residualLikelihood === null) {
            $errors[] = 'Choose the residual severity and likelihood with the controls in place.';
        }
        return $errors;
    }

    /**
     * @return list<string>
     */
    private function acceptable(Finding $finding, TransitionRequest $request): array
    {
        $rating = $finding->effectiveRisk();
        if ($rating === null) {
            return ['The finding has no risk rating to accept.'];
        }
        if (!RiskMatrix::isAcceptable($rating)) {
            return [sprintf('A risk rating of %d is unacceptable. Add controls and record the residual risk first.', $rating)];
        }
        if (RiskMatrix::needsJustification($rating) && $request->text('justification') === '' && $finding->justification === '') {
            return ['A risk rating of 3 can only be accepted with a written reason why further reduction is not practical.'];
        }
        return [];
    }

    /**
     * @return list<string>
     */
    private function signedOff(Finding $finding, TransitionRequest $request, ?int $changeActorUserId): array
    {
        $errors = [];
        if (!$request->actorCanSignOff) {
            $errors[] = 'Only a user with Sentinel sign-off permission can sign off a finding.';
        }
        if ($request->text('registration') === '') {
            $errors[] = 'Enter your professional registration number.';
        }
        if ($changeActorUserId !== null && $changeActorUserId === $request->actorUserId) {
            $errors[] = 'You made this change, so someone else must sign it off.';
        }
        if ($finding->state === FindingState::Mitigated) {
            $errors = [...$errors, ...$this->acceptable($finding, $request)];
        }
        return $errors;
    }
}
