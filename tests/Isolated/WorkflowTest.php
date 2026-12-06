<?php

/**
 * Tests for the review workflow rules and the history hash chain.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Tests\Isolated;

use OpenEMR\Modules\Sentinel\Domain\FindingState;
use OpenEMR\Modules\Sentinel\Domain\Likelihood;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Workflow\Finding;
use OpenEMR\Modules\Sentinel\Workflow\FindingService;
use OpenEMR\Modules\Sentinel\Workflow\HashChain;
use OpenEMR\Modules\Sentinel\Workflow\TransitionGuard;
use OpenEMR\Modules\Sentinel\Workflow\TransitionRequest;
use PHPUnit\Framework\TestCase;

final class WorkflowTest extends TestCase
{
    private const CSO = 7;
    private const ADMIN = 3;

    public function testAssessmentNeedsEveryHazardField(): void
    {
        $errors = $this->check(self::finding(FindingState::Open), new TransitionRequest(FindingState::Assessed, self::CSO, true, ['hazard' => 'x']));
        self::assertCount(5, $errors);
    }

    public function testCompleteAssessmentPasses(): void
    {
        $request = new TransitionRequest(
            FindingState::Assessed,
            self::CSO,
            false,
            ['hazard' => 'h', 'cause' => 'c', 'effect' => 'e', 'harm' => 'h', 'existing_controls' => 'x'],
            Severity::Considerable,
            Likelihood::Low,
        );
        self::assertSame([], $this->check(self::finding(FindingState::Open), $request));
    }

    public function testCannotSkipStates(): void
    {
        $errors = $this->check(self::finding(FindingState::Open), new TransitionRequest(FindingState::SignedOff, self::CSO, true, ['registration' => 'GMC1']));
        self::assertCount(1, $errors);
        self::assertStringContainsString('cannot move', $errors[0]);
    }

    public function testUnacceptableRiskCannotBeAccepted(): void
    {
        $errors = $this->check(self::finding(FindingState::Assessed, initial: 4), new TransitionRequest(FindingState::Accepted, self::CSO, true));
        self::assertStringContainsString('unacceptable', $errors[0]);
    }

    public function testRatingThreeNeedsJustification(): void
    {
        $finding = self::finding(FindingState::Assessed, initial: 3);
        self::assertNotSame([], $this->check($finding, new TransitionRequest(FindingState::Accepted, self::CSO, true)));
        self::assertSame([], $this->check($finding, new TransitionRequest(FindingState::Accepted, self::CSO, true, ['justification' => 'Further reduction is not practical because ...'])));
    }

    public function testResidualRiskIsUsedOnceMitigated(): void
    {
        $finding = self::finding(FindingState::Mitigated, initial: 4, residual: 2);
        self::assertSame([], $this->check($finding, new TransitionRequest(FindingState::Accepted, self::CSO, true)));
    }

    public function testMitigationNeedsAControlAndResidualRating(): void
    {
        $errors = $this->check(self::finding(FindingState::Assessed, initial: 4), new TransitionRequest(FindingState::Mitigated, self::CSO, true), controls: 0);
        self::assertCount(2, $errors);
        $ok = $this->check(
            self::finding(FindingState::Assessed, initial: 4),
            new TransitionRequest(FindingState::Mitigated, self::CSO, true, [], null, null, Severity::Major, Likelihood::VeryLow),
            controls: 1,
        );
        self::assertSame([], $ok);
    }

    public function testSignOffNeedsPermissionAndRegistration(): void
    {
        $finding = self::finding(FindingState::Accepted, initial: 2);
        $errors = $this->check($finding, new TransitionRequest(FindingState::SignedOff, self::CSO, false));
        self::assertCount(2, $errors);
        self::assertSame([], $this->check($finding, new TransitionRequest(FindingState::SignedOff, self::CSO, true, ['registration' => 'GMC 1234567'])));
    }

    public function testPersonWhoMadeTheChangeCannotSignItOff(): void
    {
        $finding = self::finding(FindingState::Accepted, initial: 2);
        $errors = $this->check($finding, new TransitionRequest(FindingState::SignedOff, self::ADMIN, true, ['registration' => 'GMC 1']), actor: self::ADMIN);
        self::assertCount(1, $errors);
        self::assertStringContainsString('someone else', $errors[0]);
    }

    public function testSignOffFromMitigatedStillChecksAcceptability(): void
    {
        $finding = self::finding(FindingState::Mitigated, initial: 5, residual: 4);
        $errors = $this->check($finding, new TransitionRequest(FindingState::SignedOff, self::CSO, true, ['registration' => 'GMC 1']));
        self::assertStringContainsString('unacceptable', $errors[0]);
    }

    public function testNotHazardNeedsAReason(): void
    {
        $finding = self::finding(FindingState::Open);
        self::assertNotSame([], $this->check($finding, new TransitionRequest(FindingState::NotHazard, self::CSO, true)));
        self::assertSame([], $this->check($finding, new TransitionRequest(FindingState::NotHazard, self::CSO, true, ['not_hazard_reason' => 'Display order only'])));
    }

    public function testDueBands(): void
    {
        self::assertSame('high', FindingService::bandForRating(4));
        self::assertSame('medium', FindingService::bandForRating(3));
        self::assertSame('low', FindingService::bandForRating(2));
        self::assertSame('high', FindingService::bandForSeverity(Severity::Major));
        self::assertSame('medium', FindingService::bandForSeverity(Severity::Considerable));
        self::assertSame('low', FindingService::bandForSeverity(Severity::Significant));
    }

    public function testHashChainDetectsTampering(): void
    {
        $first = ['finding_id' => 1, 'to' => 'open', 'fields' => ['b' => 2, 'a' => 1]];
        $second = ['finding_id' => 1, 'to' => 'assessed', 'fields' => ['severity' => 'major']];
        $h1 = HashChain::hash(HashChain::GENESIS, $first);
        $h2 = HashChain::hash($h1, $second);
        $events = [
            ['payload' => $first, 'prev_hash' => HashChain::GENESIS, 'hash' => $h1],
            ['payload' => $second, 'prev_hash' => $h1, 'hash' => $h2],
        ];
        self::assertTrue(HashChain::verify($events));
        self::assertSame($h1, HashChain::hash(HashChain::GENESIS, ['fields' => ['a' => 1, 'b' => 2], 'to' => 'open', 'finding_id' => 1]));

        $events[1]['payload']['fields']['severity'] = 'minor';
        self::assertFalse(HashChain::verify($events));
    }

    /**
     * @return list<string>
     */
    private function check(Finding $finding, TransitionRequest $request, int $controls = 1, ?int $actor = null): array
    {
        return (new TransitionGuard())->check($finding, $request, $controls, $actor);
    }

    private static function finding(FindingState $state, ?int $initial = null, ?int $residual = null): Finding
    {
        return new Finding(
            1, 10, null, ModeId::UkEu, 'uk-medicines-allergies', 'MED-ROUTE', 1, 'medicines', SourceType::ListOption,
            'drug_route/6', 'Medication route list changed: drug_route/6', $state, Severity::Considerable,
            'h', 'c', 'e', 'h', 'x', null, null, $initial, null, null, $residual, '', '', '', null, null, null, '',
            '2026-12-06 10:00:00', '2026-12-06 10:00:00',
        );
    }
}
