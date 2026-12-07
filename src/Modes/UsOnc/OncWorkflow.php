<?php

/**
 * US ONC actions on a finding outside the state transitions: recording a
 * criterion re-test and the certification lead's approval.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UsOnc;

use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Workflow\Finding;
use OpenEMR\Modules\Sentinel\Workflow\FindingRepository;

final readonly class OncWorkflow
{
    public function __construct(
        private FindingRepository $findings,
        private TestResultRepository $results,
    ) {
    }

    /**
     * Record a re-test result.
     *
     * @return list<string> problems that stopped it; empty on success
     */
    public function recordTestResult(Finding $finding, string $criterion, TestTool $tool, string $toolVersion, TestOutcome $outcome, string $evidence, string $runAt, int $userId, \DateTimeImmutable $now): array
    {
        $data = OncFindingData::fromArray($finding->modeData);
        $change = $this->findings->change($finding->changeId);
        $errors = self::testResultProblems($finding, $data, $criterion, $outcome, $evidence, $runAt, $userId, $change['actor_user_id'] ?? null);
        if ($errors !== []) {
            return $errors;
        }
        $this->results->add($finding->id, $criterion, $tool, $toolVersion, $outcome, $evidence, $runAt, $userId, $now);
        $this->findings->appendEvent($finding->id, $finding->state, $finding->state, $userId, $now, [
            'event' => 'test_recorded',
            'criterion' => $criterion,
            'tool' => $tool->value,
            'tool_version' => $toolVersion,
            'outcome' => $outcome->value,
            'evidence' => $evidence,
            'run_at' => $runAt,
        ]);
        return [];
    }

    /**
     * Record the certification lead's approval of the re-test results.
     *
     * @return list<string>
     */
    public function approveCertification(Finding $finding, int $userId, string $comment, \DateTimeImmutable $now): array
    {
        $data = OncFindingData::fromArray($finding->modeData);
        $change = $this->findings->change($finding->changeId);
        $errors = self::approvalProblems($finding, $data, $this->results->forFinding($finding->id), $userId, $change['actor_user_id'] ?? null);
        if ($errors !== []) {
            return $errors;
        }
        $at = $now->format('Y-m-d H:i:s');
        $updated = $data->withCertificationApproval($userId, $at);
        $this->findings->update($finding->id, [
            'mode_data_json' => json_encode($updated->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'updated_at' => $at,
        ]);
        $this->findings->appendEvent($finding->id, $finding->state, $finding->state, $userId, $now, [
            'event' => 'certification_approved',
            'comment' => $comment,
        ]);
        return [];
    }

    /**
     * @return list<string>
     */
    public static function testResultProblems(Finding $finding, OncFindingData $data, string $criterion, TestOutcome $outcome, string $evidence, string $runAt, int $userId, ?int $changeActorUserId): array
    {
        $errors = [];
        if ($finding->mode !== ModeId::UsOnc) {
            return ['Re-tests are recorded on US ONC findings only.'];
        }
        if ($finding->state->isClosed()) {
            return ['This finding is signed off; its re-tests are locked.'];
        }
        if ($criterion === '' || ($data->criteria !== [] && !in_array($criterion, $data->criteria, true))) {
            $errors[] = 'Choose one of the finding\'s criteria.';
        }
        if ($evidence === '') {
            $errors[] = 'Say where the test evidence is kept (report file, document ID or link).';
        }
        if (\DateTimeImmutable::createFromFormat('!Y-m-d', $runAt) === false) {
            $errors[] = 'Enter the date the test was run.';
        }
        if ($outcome === TestOutcome::Pass && $changeActorUserId !== null && $changeActorUserId === $userId) {
            $errors[] = 'You made this change, so someone else must record a passing re-test.';
        }
        return $errors;
    }

    /**
     * @param list<TestResult> $results
     * @return list<string>
     */
    public static function approvalProblems(Finding $finding, OncFindingData $data, array $results, int $userId, ?int $changeActorUserId): array
    {
        if ($finding->mode !== ModeId::UsOnc) {
            return ['Certification approval applies to US ONC findings only.'];
        }
        if ($finding->state->isClosed()) {
            return ['This finding is already signed off.'];
        }
        if ($data->impact === null || !$data->impact->needsRetest()) {
            return ['Only findings that need a re-test need certification approval.'];
        }
        if ($data->certApprovedBy !== null) {
            return ['The certification side is already approved.'];
        }
        $gap = UsOncPolicy::retestGap($data, $results);
        if ($gap !== null) {
            return [$gap];
        }
        if ($changeActorUserId !== null && $changeActorUserId === $userId) {
            return ['You made this change, so someone else must approve it.'];
        }
        return [];
    }
}
