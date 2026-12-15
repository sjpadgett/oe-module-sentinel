<?php

/**
 * Raises findings from changes and moves them through the review workflow.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Workflow;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\ControlType;
use OpenEMR\Modules\Sentinel\Domain\FindingState;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\State\Change;

final readonly class FindingService
{
    public function __construct(
        private FindingRepository $findings,
        private TransitionGuard $guard,
        private SettingsRepository $settings,
        private ModePolicies $policies = new ModePolicies(),
        private FindingNotifier $notifier = new NoFindingNotifier(),
    ) {
    }

    /**
     * Create a finding for a change matched by a rule. If an earlier finding for the same
     * rule and item is still under review, the change is added to its history instead.
     *
     * A pre-upgrade finding is only checked by a scan of the release it was
     * predicted from: the files of that release (and so its version) are in
     * place. A change seen while the site still runs an older version, such as
     * a local edit before the upgrade, is not taken as the upgrade's change.
     *
     * @param string $openemrVersion version the scanned code reports; empty skips pre-upgrade findings
     * @return ?int the new finding's ID, or null when no new finding was created
     */
    public function raise(int $changeId, Change $change, Rule $rule, RulePack $pack, \DateTimeImmutable $now, string $openemrVersion = ''): ?int
    {
        $prediction = $openemrVersion === ''
            ? null
            : $this->findings->pendingPrediction($rule->id, $change->source, $change->key, $openemrVersion);
        if ($prediction !== null) {
            return $this->checkPrediction($prediction, $changeId, $change, $rule, $pack, $now);
        }
        $key = $rule->findingKey($change);
        $latest = $this->findings->latestFor($rule->id, $change->source, $key);
        if ($latest !== null && !$latest->state->isClosed()) {
            $this->findings->appendEvent($latest->id, $latest->state, $latest->state, null, $now, [
                'event' => 'changed_again',
                'change_id' => $changeId,
                'item' => $change->key,
                'change_kind' => $change->kind->value,
                'changed_fields' => $change->changedFields,
            ]);
            return null;
        }
        if ($latest !== null && !$rule->reopen) {
            return null;
        }
        return $this->insertFinding($changeId, $change, $rule, $pack, $now, $latest?->id, [], ['event' => 'raised']);
    }

    /**
     * Note on the open finding for an operational check that it is back within its limit.
     * The finding stays open: someone still has to say why it happened.
     */
    public function noteRecovery(Rule $rule, string $key, int $count, \DateTimeImmutable $now): void
    {
        $latest = $this->findings->latestFor($rule->id, $rule->source, $key);
        if ($latest !== null && !$latest->state->isClosed()) {
            $this->findings->appendEvent($latest->id, $latest->state, $latest->state, null, $now, ['event' => 'back_within_limit', 'count' => $count]);
        }
    }

    /**
     * Whether a rule already has a finding for this item, in any state.
     */
    public function known(Rule $rule, Change $change): bool
    {
        return $this->findings->latestFor($rule->id, $change->source, $rule->findingKey($change)) !== null;
    }

    /**
     * Items the findings of a grouping rule already cover for one group.
     *
     * @return list<string>
     */
    public function filedItems(Rule $rule, string $key): array
    {
        return $this->findings->filedItems($rule->id, $rule->source, $key);
    }

    /**
     * Raise a finding for a condition that was already in the installed system.
     */
    public function raiseExisting(int $changeId, Change $change, Rule $rule, RulePack $pack, \DateTimeImmutable $now): int
    {
        return $this->insertFinding($changeId, $change, $rule, $pack, $now, null, [], ['event' => 'existing_condition']);
    }

    /**
     * Confirm a pre-upgrade finding with the change the upgrade made, or record that it differs:
     * on the finding while it is under review, or as a new finding once it is closed.
     *
     * @return ?int the new finding's ID, or null when no new finding was created
     */
    private function checkPrediction(Finding $prediction, int $changeId, Change $change, Rule $rule, RulePack $pack, \DateTimeImmutable $now): ?int
    {
        if (self::confirms($prediction, $change)) {
            $this->findings->update($prediction->id, ['confirmed_change_id' => $changeId, 'updated_at' => $now->format('Y-m-d H:i:s')]);
            $this->findings->appendEvent($prediction->id, $prediction->state, $prediction->state, null, $now, [
                'event' => 'upgrade_confirmed',
                'change_id' => $changeId,
                'change_kind' => $change->kind->value,
            ]);
            return null;
        }
        if (!$prediction->state->isClosed()) {
            $this->findings->appendEvent($prediction->id, $prediction->state, $prediction->state, null, $now, [
                'event' => 'differs_from_prediction',
                'change_id' => $changeId,
                'change_kind' => $change->kind->value,
                'changed_fields' => $change->changedFields,
            ]);
            return null;
        }
        return $this->insertFinding($changeId, $change, $rule, $pack, $now, $prediction->id, [], ['event' => 'raised']);
    }

    /**
     * Whether a pre-upgrade finding for this rule, item and target release is already waiting for the upgrade.
     */
    public function predictionPending(Rule $rule, Change $change, string $target): bool
    {
        return $this->findings->pendingPrediction($rule->id, $change->source, $change->key, $target) !== null;
    }

    /**
     * Raise a finding for a change an upgrade is expected to make, so it can be
     * assessed before the upgrade. The scan after the upgrade confirms it.
     *
     * @param ?string $expectedHash fingerprint the upgrade should produce, "removed", or null for any change
     * @return ?int the new finding's ID, or null when the same prediction is already open
     */
    public function raisePredicted(int $changeId, Change $change, Rule $rule, RulePack $pack, string $target, ?string $expectedHash, \DateTimeImmutable $now): ?int
    {
        if ($this->findings->pendingPrediction($rule->id, $change->source, $change->key, $target) !== null) {
            return null;
        }
        return $this->insertFinding(
            $changeId,
            $change,
            $rule,
            $pack,
            $now,
            null,
            ['upgrade_target' => $target, 'expected_hash' => $expectedHash],
            ['event' => 'predicted', 'upgrade_target' => $target, 'expected_hash' => $expectedHash],
        );
    }

    /**
     * Whether a change seen after an upgrade is the one a pre-upgrade finding predicted.
     */
    public static function confirms(Finding $prediction, Change $change): bool
    {
        if ($prediction->expectedHash === null) {
            return true;
        }
        $actual = $change->kind === ChangeKind::Removed ? 'removed' : $change->afterHash;
        return $actual === $prediction->expectedHash;
    }

    /**
     * @param array<string, string|int|null> $extraColumns
     * @param array<string, mixed>           $event
     */
    private function insertFinding(int $changeId, Change $change, Rule $rule, RulePack $pack, \DateTimeImmutable $now, ?int $reopens, array $extraColumns, array $event): int
    {
        $modeData = $this->policies->for($pack->mode)->annotate($rule, $change, $now);
        $key = $rule->findingKey($change);
        $id = $this->findings->insert([
            'change_id' => $changeId,
            'reopens_finding_id' => $reopens,
            'mode' => $pack->mode->value,
            'rulepack' => $pack->name,
            'rule_id' => $rule->id,
            'rule_version' => $rule->version,
            'hazard_area' => $rule->hazardArea,
            'source' => $change->source->value,
            'item_key' => $key,
            'title' => mb_substr(self::title($rule, $change), 0, 255),
            'state' => FindingState::Open->value,
            'suggested_severity' => $rule->suggestedSeverity->value,
            'hazard' => $rule->suggestedHazard,
            'due_at' => $this->dueAt($now, self::bandForSeverity($rule->suggestedSeverity)),
            'created_at' => $now->format('Y-m-d H:i:s'),
            'updated_at' => $now->format('Y-m-d H:i:s'),
            'mode_data_json' => $modeData === [] ? null : json_encode($modeData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ...$extraColumns,
        ]);
        $this->findings->appendEvent($id, null, FindingState::Open, null, $now, [
            ...$event,
            'rulepack' => $pack->name . ' v' . $pack->version,
            'rule' => $rule->id . ' v' . $rule->version,
            'change_id' => $changeId,
            'item' => $change->key,
            'change_kind' => $change->kind->value,
            'changed_fields' => $change->changedFields,
            'suggested_severity' => $rule->suggestedSeverity->value,
            'reopens_finding_id' => $reopens,
            'mode_data' => $modeData,
        ]);
        $this->notifyRaised($id, $rule, $change, $now);
        return $id;
    }

    /**
     * An operational rule has one item, its check, so its title says it all.
     */
    private static function title(Rule $rule, Change $change): string
    {
        return $change->source === SourceType::Operation ? $rule->title : $rule->title . ': ' . $rule->findingKey($change);
    }

    /**
     * Tell the notifier (the task list) about a new finding, and note the task in its history.
     */
    private function notifyRaised(int $id, Rule $rule, Change $change, \DateTimeImmutable $now): void
    {
        $finding = $this->findings->get($id);
        if ($finding === null) {
            return;
        }
        $taskUuid = $this->notifier->raised($id, self::title($rule, $change), $rule->suggestedSeverity, $finding->dueAt);
        if ($taskUuid !== null) {
            $this->findings->appendEvent($id, $finding->state, $finding->state, null, $now, ['event' => 'task_opened', 'task_uuid' => $taskUuid]);
        }
    }

    /**
     * Apply a reviewer's transition after checking it against the workflow rules.
     *
     * @return list<string> problems that stopped the transition; empty on success
     */
    public function transition(Finding $finding, TransitionRequest $request, \DateTimeImmutable $now): array
    {
        $change = $this->findings->change($finding->changeId);
        $errors = $this->guard->check(
            $finding,
            $request,
            count($this->findings->controls($finding->id)),
            $change['actor_user_id'] ?? null,
        );
        $policy = $this->policies->for($finding->mode);
        if (in_array($request->target, $finding->state->next(), true)) {
            $errors = [...$errors, ...$policy->check($finding, $request, $change['actor_user_id'] ?? null)];
        }
        if ($errors !== []) {
            return $errors;
        }

        $values = ['state' => $request->target->value, 'updated_at' => $now->format('Y-m-d H:i:s')];
        $logged = ['comment' => $request->text('comment')];
        switch ($request->target) {
            case FindingState::Assessed:
                if ($request->severity === null || $request->likelihood === null) {
                    return ['Choose a severity and a likelihood.'];
                }
                $rating = RiskMatrix::rating($request->severity, $request->likelihood);
                foreach (['hazard', 'cause', 'effect', 'harm', 'existing_controls', 'safety_case_ref'] as $field) {
                    $values[$field] = $request->text($field);
                }
                $values['severity'] = $request->severity->value;
                $values['likelihood'] = $request->likelihood->value;
                $values['risk_initial'] = $rating;
                $values['due_at'] = $this->dueAt($now, self::bandForRating($rating));
                $logged += $values;
                break;
            case FindingState::NotHazard:
                $values['not_hazard_reason'] = $request->text('not_hazard_reason');
                $logged += $values;
                break;
            case FindingState::Mitigated:
                if ($request->residualSeverity === null || $request->residualLikelihood === null) {
                    return ['Choose the residual severity and likelihood.'];
                }
                $residual = RiskMatrix::rating($request->residualSeverity, $request->residualLikelihood);
                $values['residual_severity'] = $request->residualSeverity->value;
                $values['residual_likelihood'] = $request->residualLikelihood->value;
                $values['risk_residual'] = $residual;
                $values['due_at'] = $this->dueAt($now, self::bandForRating($residual));
                $logged += $values;
                break;
            case FindingState::Accepted:
                if ($request->text('justification') !== '') {
                    $values['justification'] = $request->text('justification');
                }
                $logged += $values;
                break;
            case FindingState::SignedOff:
                if ($request->text('justification') !== '') {
                    $values['justification'] = $request->text('justification');
                }
                $values['signed_off_by'] = $request->actorUserId;
                $values['signed_off_at'] = $now->format('Y-m-d H:i:s');
                $values['signoff_registration'] = $request->text('registration');
                $values['due_at'] = null;
                $logged += $values;
                break;
            case FindingState::Open:
                return ['A finding cannot be moved back to open.'];
        }

        $modeData = $policy->apply($finding, $request);
        if ($modeData !== $finding->modeData) {
            $values['mode_data_json'] = json_encode($modeData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $logged['mode_data'] = $modeData;
        }

        $this->findings->update($finding->id, $values);
        $this->findings->appendEvent($finding->id, $finding->state, $request->target, $request->actorUserId, $now, $logged);
        if ($request->target->isClosed() && $this->notifier->closed($finding->id)) {
            $this->findings->appendEvent($finding->id, $request->target, $request->target, null, $now, ['event' => 'task_closed']);
        }
        return [];
    }

    /**
     * Record a risk control. Controls can be added until the finding is signed off.
     *
     * @return list<string>
     */
    public function addControl(Finding $finding, ControlType $type, string $description, string $owner, string $evidence, int $userId, \DateTimeImmutable $now): array
    {
        if ($finding->state->isClosed()) {
            return ['Controls cannot be added to a signed-off finding.'];
        }
        if ($description === '') {
            return ['Describe the control.'];
        }
        $this->findings->addControl($finding->id, $type, $description, $owner, $evidence, $userId, $now);
        $this->findings->appendEvent($finding->id, $finding->state, $finding->state, $userId, $now, [
            'event' => 'control_added',
            'type' => $type->value,
            'description' => $description,
            'owner' => $owner,
            'evidence' => $evidence,
        ]);
        return [];
    }

    /**
     * @return 'high'|'medium'|'low'
     */
    public static function bandForRating(int $rating): string
    {
        return match (true) {
            $rating >= 4 => 'high',
            $rating === 3 => 'medium',
            default => 'low',
        };
    }

    /**
     * Band used before a finding is assessed, from the rule's suggested severity.
     *
     * @return 'high'|'medium'|'low'
     */
    public static function bandForSeverity(Severity $severity): string
    {
        return match ($severity) {
            Severity::Major, Severity::Catastrophic => 'high',
            Severity::Considerable => 'medium',
            Severity::Minor, Severity::Significant => 'low',
        };
    }

    /**
     * @param 'high'|'medium'|'low' $band
     */
    private function dueAt(\DateTimeImmutable $now, string $band): string
    {
        return $now->modify('+' . $this->settings->dueDays($band) . ' days')->format('Y-m-d H:i:s');
    }
}
