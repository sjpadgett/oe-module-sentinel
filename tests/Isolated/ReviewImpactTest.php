<?php

/**
 * Tests for pull request reports.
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
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\CriteriaMap;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestResultRepository;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\UsOncPolicy;
use OpenEMR\Modules\Sentinel\Review\MarkdownReport;
use OpenEMR\Modules\Sentinel\Review\ReviewImpact;
use OpenEMR\Modules\Sentinel\Review\ReviewReport;
use OpenEMR\Modules\Sentinel\Review\RuleImpact;
use OpenEMR\Modules\Sentinel\Review\SettingDefaults;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\Upgrade\UpgradeImpact;
use OpenEMR\Modules\Sentinel\Workflow\ModePolicies;
use PHPUnit\Framework\TestCase;

final class ReviewImpactTest extends TestCase
{
    public function testFilesAreMatchedForBothModes(): void
    {
        $report = self::analyse([
            'controllers/C_Prescription.class.php' => ChangeKind::Modified,
            'src/Services/UserService.php' => ChangeKind::Modified,
            'src/Billing/Claim.php' => ChangeKind::Modified,
            'tests/Tests/Isolated/FooTest.php' => ChangeKind::Added,
        ]);
        self::assertSame(['MED-CODE', 'CODE-UNCLASSIFIED'], self::ids($report, ModeId::UkEu));
        self::assertSame(['ONC-CPOE-CODE', 'ONC-UNCLASSIFIED'], self::ids($report, ModeId::UsOnc));
        $order = $report->forMode(ModeId::UsOnc)[0];
        self::assertSame(['(a)(1)', '(a)(2)'], $order->criteria);
        self::assertTrue($order->sedReview);
        self::assertStringContainsString('CPOE test procedure', $order->obligation);
        self::assertSame(1, $report->unwatched);
        self::assertSame(['uk_eu' => ['src/Billing/Claim.php'], 'us_onc' => ['src/Billing/Claim.php']], $report->uncovered);
    }

    public function testAChangeToTheOpenPatientIsReportedForBothModes(): void
    {
        $report = self::analyse([
            'src/Common/Session/PatientSessionUtil.php' => ChangeKind::Modified,
            'src/Tabs/PatientTabs/PatientTabGuard.php' => ChangeKind::Added,
            'public/js/patient-tabs/patient-tabs.js' => ChangeKind::Added,
            'public/js/collections_report.js' => ChangeKind::Modified,
            'public/js/package.json' => ChangeKind::Modified,
        ]);
        self::assertSame(['ID-CONTEXT-CODE'], self::ids($report, ModeId::UkEu));
        self::assertCount(3, self::rule($report, 'ID-CONTEXT-CODE')->items);
        self::assertEqualsCanonicalizing(['ONC-SECURITY-CODE', 'ONC-PATIENT-CONTEXT'], self::ids($report, ModeId::UsOnc));
        self::assertSame(['(a)(1)', '(a)(2)', '(a)(5)'], self::rule($report, 'ONC-PATIENT-CONTEXT')->criteria);
        self::assertSame(['public/js/collections_report.js'], $report->uncovered['uk_eu']);
        self::assertSame(1, $report->unwatched);
    }

    public function testSignatureAndFormSaveChangesAreReportedForBothModes(): void
    {
        $report = self::analyse([
            'library/ESign/DbRow/Signable.php' => ChangeKind::Modified,
            'src/Common/ESign/SignatureWriteLock.php' => ChangeKind::Added,
            'interface/forms/LBF/new.php' => ChangeKind::Modified,
            'src/Services/LBF/StatementApplier.php' => ChangeKind::Added,
            'public/js/lbf-statements/generate.js' => ChangeKind::Added,
        ]);
        self::assertEqualsCanonicalizing(['RECORD-SIGNATURE', 'FORM-WRITE'], self::ids($report, ModeId::UkEu));
        self::assertCount(2, self::rule($report, 'RECORD-SIGNATURE')->items);
        self::assertCount(3, self::rule($report, 'FORM-WRITE')->items);
        self::assertEqualsCanonicalizing(['ONC-RECORD-SIGNATURE', 'ONC-FORM-WRITE'], self::ids($report, ModeId::UsOnc));
        self::assertSame(['(d)(4)'], self::rule($report, 'ONC-RECORD-SIGNATURE')->criteria);
        self::assertSame(['(b)(1)', '(b)(10)'], self::rule($report, 'ONC-FORM-WRITE')->criteria);
        self::assertSame([], $report->uncovered['uk_eu'] ?? []);
        self::assertSame(['SAFER-ORG', 'SAFER-SYS'], self::rule($report, 'ONC-RECORD-SIGNATURE')->safer);
        $markdown = MarkdownReport::render($report);
        self::assertStringContainsString('**SAFER Guides to review:** Organizational Responsibilities, System Management', $markdown);
        self::assertStringContainsString('| Rule | Suggested severity | Criteria | Hazard to consider | Check or re-test |', $markdown);
        self::assertStringContainsString('*SAFER: Organizational Responsibilities; System Management.*', $markdown);
    }

    public function testEncounterFormListAndPageBootstrapChangesAreReportedForBothModes(): void
    {
        $report = self::analyse([
            'interface/globals.php' => ChangeKind::Modified,
            'interface/patient_file/encounter/encounter_top.php' => ChangeKind::Modified,
            'interface/patient_file/encounter/forms.php' => ChangeKind::Modified,
            'src/Events/Encounter/EncounterFormsListRenderEvent.php' => ChangeKind::Modified,
            'templates/encounter/forms/navbar.html.twig' => ChangeKind::Modified,
        ]);
        self::assertSame(['APP-BOOTSTRAP', 'FORM-DISPLAY'], self::ids($report, ModeId::UkEu));
        self::assertCount(4, self::rule($report, 'FORM-DISPLAY')->items);
        self::assertSame(['ONC-APP-BOOTSTRAP', 'ONC-FORM-DISPLAY'], self::ids($report, ModeId::UsOnc));
        self::assertSame(['(d)(1)'], self::rule($report, 'ONC-APP-BOOTSTRAP')->criteria);
        self::assertSame(['(b)(1)'], self::rule($report, 'ONC-FORM-DISPLAY')->criteria);
        self::assertSame(['SAFER-PTID', 'SAFER-SYS'], self::rule($report, 'ONC-APP-BOOTSTRAP')->safer);
        self::assertSame([], $report->uncovered);
    }

    public function testOnlyTheOptionWhoseCodeChangedIsReported(): void
    {
        $row = static fn (string $id, string $title, string $code): string => "INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `codes`) VALUES ('drug_route', '$id', '$title', '$code');\n";
        $report = self::analyse(['sql/database.sql' => ChangeKind::Modified], [
            'sql/database.sql' => [
                'before' => $row('1', 'By Mouth', 'C38288') . $row('6', 'Left Eye', 'C38300') . $row('9', 'Old', 'X'),
                'after' => $row('1', 'By Mouth', 'C38288') . $row('6', 'Left Eye', 'C38287') . "CREATE TABLE `dose_note` (`id` int(11));\n",
            ],
        ]);
        self::assertSame(['drug_route/6 (modified in database.sql)', 'drug_route/9 (removed in database.sql)'], self::rule($report, 'MED-ROUTE')->items);
        self::assertSame(['dose_note'], $report->tables);
    }

    public function testOnlyStatementsAddedToAnUpgradeScriptAreReported(): void
    {
        $old = "UPDATE `list_options` SET `codes` = 'A' WHERE `list_id` = 'race' AND `option_id` = 'white';\n";
        $path = 'sql/8_6_0-to-8_7_0_upgrade.sql';
        $report = self::analyse([$path => ChangeKind::Modified], [
            $path => [
                'before' => $old,
                'after' => "#IfNotListOption race asian\n" . $old . "UPDATE `list_options` SET `codes` = 'B' WHERE `list_id` = 'race' AND `option_id` = 'asian';\n#EndIf\nDELETE FROM `list_options` WHERE `activity` = 0;\n",
            ],
        ]);
        self::assertSame(['race/asian (modified in 8_6_0-to-8_7_0_upgrade.sql)'], self::rule($report, 'ONC-DEM-LISTS')->items);
        self::assertSame(['8_6_0-to-8_7_0_upgrade.sql: list_options (removed)'], $report->unplaced);
    }

    public function testASafetySettingSwitchedOffByDefaultIsReported(): void
    {
        $file = static fn (string $allergy, string $label): string => "<?php\n\$GLOBALS_METADATA = ['Clinical' => [\n'enable_allergy_check' => [xl('$label'), 'bool', // data type\n '$allergy', xl('Help, with a comma')],\n'units' => [xl('Units'), ['1' => xl('Both'), '2' => xl('US')], '1', xl('Help')],\n]];";
        $path = 'library/globals.inc.php';
        $report = self::analyse([$path => ChangeKind::Modified], [$path => ['before' => $file('1', 'Check'), 'after' => $file('0', 'Check')]]);
        self::assertSame(['enable_allergy_check (default 1 to 0)'], self::rule($report, 'ALG-CHECK-OFF')->items);

        // A new label or help text is not a new default.
        $report = self::analyse([$path => ChangeKind::Modified], [$path => ['before' => $file('1', 'Check'), 'after' => $file('1', 'Allergy check')]]);
        self::assertNotContains('ALG-CHECK-OFF', self::ids($report, ModeId::UkEu));
        self::assertSame(['enable_allergy_check' => '1', 'units' => '1'], SettingDefaults::parse($file('1', 'Check')));
    }

    public function testAModuleIsReportedOnceForBothModes(): void
    {
        $dir = 'interface/modules/custom_modules/oe-module-weno/';
        $report = self::analyse([$dir . 'src/A.php' => ChangeKind::Modified, $dir . 'src/B.php' => ChangeKind::Added, $dir . 'README.md' => ChangeKind::Modified]);
        self::assertSame(['MOD-CUSTOM'], self::ids($report, ModeId::UkEu));
        self::assertSame(['ONC-MODULE'], self::ids($report, ModeId::UsOnc));
        self::assertSame(['oe-module-weno (2 file(s))'], self::rule($report, 'MOD-CUSTOM')->items);
        self::assertSame(1, $report->unwatched);
    }

    public function testNamesFromAPullRequestCannotAddMarkdown(): void
    {
        $markdown = MarkdownReport::render(self::analyse(["src/Rx/a`\n# Approved @someone <b>.php" => ChangeKind::Added]));
        self::assertStringStartsWith(MarkdownReport::MARKER, $markdown);
        self::assertStringContainsString('`src/Rx/a??# Approved @someone <b>.php (added)`', $markdown);
        self::assertStringNotContainsString("\n# Approved", $markdown);
    }

    public function testALargeReportFitsInAComment(): void
    {
        $files = [];
        for ($i = 0; $i < 2000; $i++) {
            $files['src/Rx/' . str_repeat('x', 150) . $i . '.php'] = ChangeKind::Added;
            $files['src/Billing/' . str_repeat('y', 150) . $i . '.php'] = ChangeKind::Added;
        }
        self::assertLessThan(65536, strlen(MarkdownReport::render(self::analyse($files))));
    }

    public function testAChangeNoRuleCoversSaysSo(): void
    {
        $report = self::analyse(['README.md' => ChangeKind::Modified]);
        self::assertStringContainsString('No rule covers anything this pull request changes.', MarkdownReport::render($report));
        self::assertStringContainsString('"unwatched_files": 1', $report->toJson());
    }

    /**
     * @param array<string, ChangeKind>                           $files
     * @param array<string, array{before: string, after: string}> $content
     */
    private static function analyse(array $files, array $content = []): ReviewReport
    {
        $policies = new ModePolicies([ModeId::UsOnc->value => new UsOncPolicy(new CriteriaMap(), new TestResultRepository(), new SettingsRepository())]);
        $packs = [];
        foreach (['uk_eu/uk-clinical-safety-core', 'uk_eu/uk-medicines-allergies', 'us_onc/onc-certified-criteria'] as $name) {
            $file = dirname(__DIR__, 2) . '/rulepacks/' . $name . '.yaml';
            $packs[] = (new RulePackParser())->parse((string) file_get_contents($file), $file);
        }
        return (new ReviewImpact(new UpgradeImpact(new RuleMatcher(), $policies), $policies))->analyse(
            $files,
            static fn (string $path): array => $content[$path] ?? ['before' => '', 'after' => ''],
            $packs,
            new \DateTimeImmutable('2026-12-15'),
        );
    }

    /**
     * @return list<string>
     */
    private static function ids(ReviewReport $report, ModeId $mode): array
    {
        return array_map(static fn (RuleImpact $r): string => $r->rule->id, $report->forMode($mode));
    }

    private static function rule(ReviewReport $report, string $id): RuleImpact
    {
        foreach ($report->rules as $impact) {
            if ($impact->rule->id === $id) {
                return $impact;
            }
        }
        self::fail($id . ' was not triggered');
    }
}
