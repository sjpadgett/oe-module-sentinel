<?php

/**
 * Tests for the US ONC mode: the criteria map, finding annotation, the
 * workflow additions (certification impact, SED review, re-tests, dual
 * sign-off), release manifests, scope detection and the criteria report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Tests\Isolated;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\FindingState;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\CertificationImpact;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\CriteriaMap;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\OncFindingData;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\OncReport;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\OncWorkflow;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestOutcome;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestResult;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestTool;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\UsOncMode;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\UsOncPolicy;
use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\State\Change;
use OpenEMR\Modules\Sentinel\Upgrade\ReleaseManifest;
use OpenEMR\Modules\Sentinel\Workflow\Finding;
use OpenEMR\Modules\Sentinel\Workflow\ModePolicies;
use OpenEMR\Modules\Sentinel\Workflow\NoModePolicy;
use OpenEMR\Modules\Sentinel\Workflow\TransitionRequest;
use PHPUnit\Framework\TestCase;

final class UsOncTest extends TestCase
{
    private const CHANGE_ACTOR = 7;
    private const REVIEWER = 8;
    private const LEAD = 9;

    public function testShippedPackIsUsOncAndEveryRuleNamesItsTest(): void
    {
        $pack = self::pack();
        self::assertSame(ModeId::UsOnc, $pack->mode);
        foreach ($pack->rules as $rule) {
            $block = $rule->modes['us_onc'] ?? null;
            self::assertIsArray($block, $rule->id);
            self::assertIsString($block['test_tool'] ?? null, $rule->id);
            self::assertNotNull(TestTool::tryFrom($block['test_tool']), $rule->id);
            self::assertIsString($block['obligation'] ?? null, $rule->id);
            $criteria = OncFindingData::fromRule($rule, self::changeFor($rule), 2026, new CriteriaMap())->criteria;
            self::assertNotSame([], $criteria, $rule->id . ' resolves to no criteria');
            foreach ($criteria as $criterion) {
                self::assertMatchesRegularExpression('/^\([a-h]\)\(\d+\)$/', $criterion, $rule->id);
            }
        }
    }

    public function testCriteriaMapUnionsOverlappingAreas(): void
    {
        $map = new CriteriaMap();
        $criteria = $map->criteriaFor('src/Common/Auth/OpenIDConnect/Repositories/ClientRepository.php');
        self::assertContains('(g)(10)', $criteria);
        self::assertContains('(d)(1)', $criteria);
        self::assertSame(['(b)(1)', '(g)(6)'], $map->criteriaFor('src/Services/Cda/CdaTemplateParse.php'));
        self::assertSame([], $map->criteriaFor('src/Billing/Claim.php'));
        self::assertTrue(CriteriaMap::touchesSed(['(a)(5)']));
        self::assertFalse(CriteriaMap::touchesSed(['(g)(10)']));
    }

    /**
     * The certified-build check names criteria from the map alone, so every
     * path an ONC file rule watches must be in it too.
     */
    public function testCriteriaMapCoversEveryWatchedFile(): void
    {
        $map = new CriteriaMap();
        $unmapped = [];
        foreach (self::pack()->rules as $rule) {
            // The fallback rule covers what the map does not.
            if ($rule->source !== SourceType::File || $rule->fallback) {
                continue;
            }
            foreach ($rule->targets as $target) {
                if ($map->criteriaFor($target) === []) {
                    $unmapped[] = $rule->id . ' ' . $target;
                }
            }
        }
        self::assertSame([], $unmapped);
    }

    /**
     * A misspelt guide ID would be dropped without a word, so every one a shipped
     * US pack names must be a guide UsOncMode knows.
     */
    public function testEverySaferGuideAPackNamesIsKnown(): void
    {
        $unknown = [];
        foreach (['onc-certified-criteria', 'onc-operational-surveillance'] as $name) {
            foreach (self::pack($name)->rules as $rule) {
                $safer = $rule->modes['us_onc']['safer'] ?? [];
                foreach (is_array($safer) ? $safer : [$safer] as $id) {
                    if (!is_string($id) || !isset(UsOncMode::SAFER_GUIDES[$id])) {
                        $unknown[] = $rule->id;
                    }
                }
            }
        }
        self::assertSame([], $unknown);
    }

    public function testSaferGuidesTravelWithTheFinding(): void
    {
        $rule = self::rule('ONC-PATIENT-CONTEXT');
        $data = OncFindingData::fromRule($rule, self::changeFor($rule), 2026, new CriteriaMap());
        self::assertSame(['SAFER-HPP', 'SAFER-PTID'], $data->safer);
        self::assertSame(['High Priority Practices', 'Patient Identification'], $data->saferNames());
        $stored = OncFindingData::fromArray($data->toArray())->withAssessment(CertificationImpact::Retest, null, '');
        self::assertSame(['SAFER-HPP', 'SAFER-PTID'], $stored->safer);
        self::assertSame([], OncFindingData::fromArray(['safer' => ['SAFER-NOPE']])->safer);
    }

    public function testRuleAnnotationUsesTheRuleBlockThenTheMap(): void
    {
        $route = OncFindingData::fromRule(self::rule('ONC-ROUTE'), self::changeFor(self::rule('ONC-ROUTE')), 2026, new CriteriaMap());
        self::assertSame(['(a)(1)', '(b)(1)'], $route->criteria);
        self::assertSame(TestTool::Schematron, $route->testTool);
        self::assertTrue($route->sedReview);
        self::assertSame(2026, $route->rwtYear);

        $security = self::rule('ONC-SECURITY-CODE');
        $change = new Change(SourceType::File, 'files', 'src/Common/Acl/AclMain.php', ChangeKind::Modified, ['content'], null, null);
        $data = OncFindingData::fromRule($security, $change, 2026, new CriteriaMap());
        self::assertContains('(d)(1)', $data->criteria);
        self::assertFalse($data->sedReview);
    }

    public function testFindingDataRoundTrips(): void
    {
        $data = (new OncFindingData(['(b)(1)'], 'Re-run Schematron', TestTool::Schematron, true, 2026))
            ->withAssessment(CertificationImpact::RetestNotify, true, 'Update the route screenshot')
            ->withAcbReference('ACB ticket 42')
            ->withCertificationApproval(self::LEAD, '2026-12-07 10:00:00');
        $decoded = json_decode(json_encode($data->toArray(), JSON_THROW_ON_ERROR), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $typed = [];
        foreach ($decoded as $k => $v) {
            $typed[(string) $k] = $v;
        }
        self::assertEquals($data, OncFindingData::fromArray($typed));
        self::assertEquals(new OncFindingData([], '', null, false, 0), OncFindingData::fromArray([]));
    }

    public function testAssessmentNeedsImpactAndSedAnswer(): void
    {
        $sed = new OncFindingData(['(a)(5)'], '', TestTool::Manual, true, 2026);
        self::assertSame(['Choose the certification impact.', 'Say whether the safety-enhanced design (g)(3) evidence needs updating.'], UsOncPolicy::assessmentProblems($sed, '', '', ''));
        self::assertSame(['Describe what in the SED evidence needs updating.'], UsOncPolicy::assessmentProblems($sed, 'retest', 'yes', ''));
        self::assertSame([], UsOncPolicy::assessmentProblems($sed, 'retest', 'no', ''));
        $noSed = new OncFindingData(['(g)(10)'], '', TestTool::Inferno, false, 2026);
        self::assertSame([], UsOncPolicy::assessmentProblems($noSed, 'none', '', ''));
    }

    public function testNoImpactNeedsNoRetest(): void
    {
        $data = self::assessed(CertificationImpact::None, ['(b)(1)']);
        self::assertSame([], UsOncPolicy::signOffProblems($data, [], self::REVIEWER, true));
        self::assertSame(['Record the certification impact before signing off.'], UsOncPolicy::signOffProblems(new OncFindingData(['(b)(1)'], '', null, false, 2026), [], self::REVIEWER, true));
    }

    public function testSignOffNeedsAPassForEveryCriterionAndALeadApproval(): void
    {
        $data = self::assessed(CertificationImpact::Retest, ['(a)(1)', '(b)(1)']);
        self::assertSame([
            'These criteria have no passing re-test yet: (a)(1), (b)(1).',
            'A certification lead must approve the re-test results first.',
        ], UsOncPolicy::signOffProblems($data, [], self::REVIEWER, true));

        $partial = [self::testResult('(a)(1)', TestOutcome::Pass)];
        self::assertSame(['These criteria have no passing re-test yet: (b)(1).'], UsOncPolicy::signOffProblems($data->withCertificationApproval(self::LEAD, 'now'), $partial, self::REVIEWER, true));

        $passed = [...$partial, self::testResult('(b)(1)', TestOutcome::Pass)];
        self::assertSame([], UsOncPolicy::signOffProblems($data->withCertificationApproval(self::LEAD, 'now'), $passed, self::REVIEWER, true));
        self::assertSame([], UsOncPolicy::signOffProblems($data, $passed, self::REVIEWER, false), 'Dual sign-off off: no lead approval needed');
        self::assertSame(
            ['You approved the certification side, so a different person must sign off.'],
            UsOncPolicy::signOffProblems($data->withCertificationApproval(self::LEAD, 'now'), $passed, self::LEAD, true),
        );
    }

    public function testALaterFailureCancelsAnEarlierPass(): void
    {
        $data = self::assessed(CertificationImpact::Retest, ['(g)(10)']);
        $results = [self::testResult('(g)(10)', TestOutcome::Pass), self::testResult('(g)(10)', TestOutcome::Fail)];
        self::assertSame('These criteria have no passing re-test yet: (g)(10).', UsOncPolicy::retestGap($data, $results));
    }

    public function testUnmappedFindingNeedsAnyPass(): void
    {
        $data = self::assessed(CertificationImpact::Retest, []);
        self::assertSame('Record a passing re-test first.', UsOncPolicy::retestGap($data, [self::testResult('(x)', TestOutcome::Fail)]));
        self::assertNull(UsOncPolicy::retestGap($data, [self::testResult('(b)(1)', TestOutcome::Pass)]));
    }

    public function testNotifyingTheAcbNeedsAReference(): void
    {
        $data = self::assessed(CertificationImpact::RetestNotify, ['(b)(1)'])->withCertificationApproval(self::LEAD, 'now');
        $passed = [self::testResult('(b)(1)', TestOutcome::Pass)];
        self::assertSame(['Enter the reference or date of the ONC-ACB notification.'], UsOncPolicy::signOffProblems($data, $passed, self::REVIEWER, true));
        self::assertSame([], UsOncPolicy::signOffProblems($data->withAcbReference('Emailed ACB 2026-12-07'), $passed, self::REVIEWER, true));
    }

    public function testPersonWhoMadeTheChangeCannotRecordAPass(): void
    {
        $finding = self::finding(FindingState::Assessed);
        $data = self::assessed(CertificationImpact::Retest, ['(b)(1)']);
        self::assertSame(
            ['You made this change, so someone else must record a passing re-test.'],
            OncWorkflow::testResultProblems($finding, $data, '(b)(1)', TestOutcome::Pass, 'report.html', '2026-12-07', self::CHANGE_ACTOR, self::CHANGE_ACTOR),
        );
        self::assertSame([], OncWorkflow::testResultProblems($finding, $data, '(b)(1)', TestOutcome::Fail, 'report.html', '2026-12-07', self::CHANGE_ACTOR, self::CHANGE_ACTOR));
        self::assertSame([], OncWorkflow::testResultProblems($finding, $data, '(b)(1)', TestOutcome::Pass, 'report.html', '2026-12-07', self::REVIEWER, self::CHANGE_ACTOR));
    }

    public function testRetestNeedsAKnownCriterionEvidenceAndDate(): void
    {
        $data = self::assessed(CertificationImpact::Retest, ['(b)(1)']);
        self::assertSame(
            ["Choose one of the finding's criteria.", 'Say where the test evidence is kept (report file, document ID or link).', 'Enter the date the test was run.'],
            OncWorkflow::testResultProblems(self::finding(FindingState::Assessed), $data, '(g)(10)', TestOutcome::Pass, '', 'yesterday', self::REVIEWER, null),
        );
        self::assertSame(
            ['This finding is signed off; its re-tests are locked.'],
            OncWorkflow::testResultProblems(self::finding(FindingState::SignedOff), $data, '(b)(1)', TestOutcome::Pass, 'r', '2026-12-07', self::REVIEWER, null),
        );
        self::assertSame(
            ['Re-tests are recorded on US ONC findings only.'],
            OncWorkflow::testResultProblems(self::finding(FindingState::Assessed, ModeId::UkEu), $data, '(b)(1)', TestOutcome::Pass, 'r', '2026-12-07', self::REVIEWER, null),
        );
    }

    public function testCertificationApprovalRules(): void
    {
        $finding = self::finding(FindingState::Assessed);
        $data = self::assessed(CertificationImpact::Retest, ['(b)(1)']);
        $passed = [self::testResult('(b)(1)', TestOutcome::Pass)];
        self::assertSame(['These criteria have no passing re-test yet: (b)(1).'], OncWorkflow::approvalProblems($finding, $data, [], self::LEAD, self::CHANGE_ACTOR));
        self::assertSame(['You made this change, so someone else must approve it.'], OncWorkflow::approvalProblems($finding, $data, $passed, self::CHANGE_ACTOR, self::CHANGE_ACTOR));
        self::assertSame([], OncWorkflow::approvalProblems($finding, $data, $passed, self::LEAD, self::CHANGE_ACTOR));
        self::assertSame(['The certification side is already approved.'], OncWorkflow::approvalProblems($finding, $data->withCertificationApproval(self::LEAD, 'now'), $passed, self::LEAD, null));
        self::assertSame(['Only findings that need a re-test need certification approval.'], OncWorkflow::approvalProblems($finding, self::assessed(CertificationImpact::None, ['(b)(1)']), $passed, self::LEAD, null));
    }

    public function testOtherModesUseTheEmptyPolicy(): void
    {
        $policies = new ModePolicies();
        self::assertInstanceOf(NoModePolicy::class, $policies->for(ModeId::UkEu));
        $finding = self::finding(FindingState::Open, ModeId::UkEu);
        self::assertSame([], $policies->for(ModeId::UkEu)->fieldNames());
        self::assertSame($finding->modeData, $policies->for(ModeId::UkEu)->apply($finding, new TransitionRequest(FindingState::Assessed, 1, false)));
    }

    public function testReleaseManifestComparison(): void
    {
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);
        $manifest = new ReleaseManifest('8.1.0', '2026-01-30T00:00:00+00:00', ['src/A.php' => $a, 'src/B.php' => $b, 'src/C.php' => $a]);
        self::assertSame(
            ['modified' => ['src/B.php'], 'missing' => ['src/C.php'], 'added' => ['src/D.php']],
            $manifest->compare(['src/A.php' => $a, 'src/B.php' => $a, 'src/D.php' => $b]),
        );
        self::assertSame($manifest->files, ReleaseManifest::fromJson($manifest->toJson())->files);
        self::assertSame('openemr-8.7.0-dev.json', ReleaseManifest::fileName('8.7.0-dev'));
        self::assertSame('openemr-8.1.0_x.json', ReleaseManifest::fileName('8.1.0/x'));
    }

    public function testInvalidManifestIsRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        ReleaseManifest::fromJson('{"files": {}}');
    }

    public function testWriteScopeDetection(): void
    {
        self::assertFalse(UsOncMode::hasWriteScope('openid fhirUser launch user/Patient.rs user/Encounter.read patient/Observation.rs'));
        self::assertTrue(UsOncMode::hasWriteScope('openid patient/QuestionnaireResponse.cruds'));
        self::assertTrue(UsOncMode::hasWriteScope('user/Patient.write'));
        self::assertTrue(UsOncMode::hasWriteScope('system/*.*'));
        self::assertTrue(UsOncMode::hasWriteScope('patient/Observation.c?category=survey'));
        self::assertFalse(UsOncMode::hasWriteScope(''));
    }

    public function testReportGroupsByCriterionAndEscapesFormulas(): void
    {
        $finding = self::finding(FindingState::Assessed, ModeId::UsOnc, '=HYPERLINK("x")');
        $rows = [
            ['f' => $finding, 'onc' => self::assessed(CertificationImpact::Retest, ['(g)(10)', '(b)(1)']), 'tests' => [self::testResult('(b)(1)', TestOutcome::Pass)], 'retest_done' => false],
            ['f' => $finding, 'onc' => self::assessed(CertificationImpact::None, []), 'tests' => [], 'retest_done' => true],
        ];
        self::assertSame(['(b)(1)', '(g)(10)', '(unmapped)'], array_keys(OncReport::byCriterion($rows)));
        $csv = OncReport::csv($rows);
        self::assertStringContainsString("'=HYPERLINK", $csv);
        self::assertStringContainsString('(b)(1) schematron pass 2026-12-07', $csv);
        self::assertSame(3, substr_count(trim($csv), "\n"), 'Header plus one line per finding and criterion');
    }

    /**
     * @param list<string> $criteria
     */
    private static function assessed(CertificationImpact $impact, array $criteria): OncFindingData
    {
        return (new OncFindingData($criteria, '', TestTool::Schematron, false, 2026))->withAssessment($impact, null, '');
    }

    private static function testResult(string $criterion, TestOutcome $outcome): TestResult
    {
        return new TestResult(1, 1, $criterion, TestTool::Schematron, '', $outcome, 'report.html', '2026-12-07', self::REVIEWER, '2026-12-07 10:00:00');
    }

    private static function finding(FindingState $state, ModeId $mode = ModeId::UsOnc, string $title = 'C-CDA code changed'): Finding
    {
        return new Finding(
            1, 10, null, $mode, 'onc-certified-criteria', 'ONC-CCDA-CODE', 1, 'transitions_of_care', SourceType::File,
            'src/Services/Cda/X.php', $title, $state, Severity::Considerable,
            '', '', '', '', '', null, null, null, null, null, null, '', '', '', null, null, null, '',
            '2026-12-07 10:00:00', '2026-12-07 10:00:00',
        );
    }

    private static function changeFor(Rule $rule): Change
    {
        $key = match ($rule->source) {
            SourceType::File => ($rule->targets[0] ?? 'src/') . 'Example.php',
            SourceType::ListOption, SourceType::Layout => ($rule->targets[0] ?? 'x') . '/1',
            SourceType::GlobalSetting => $rule->targets[0] ?? 'x',
            SourceType::ClinicalRule, SourceType::Terminology, SourceType::SmartClient, SourceType::DsiAttribute, SourceType::Module, SourceType::Operation => 'item',
        };
        return new Change($rule->source, 'scope', $key, ChangeKind::Modified, ['value'], [], []);
    }

    private static function pack(string $name = 'onc-certified-criteria'): RulePack
    {
        $file = __DIR__ . '/../../rulepacks/us_onc/' . $name . '.yaml';
        $yaml = file_get_contents($file);
        self::assertIsString($yaml);
        return (new RulePackParser())->parse($yaml, $file);
    }

    private static function rule(string $id): Rule
    {
        foreach (self::pack()->rules as $rule) {
            if ($rule->id === $id) {
                return $rule;
            }
        }
        self::fail('No shipped rule ' . $id);
    }
}
