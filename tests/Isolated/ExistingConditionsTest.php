<?php

/**
 * Tests for UK rule coverage, switched-off settings, fallback rules and conditions already installed.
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
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Rules\RulePackException;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\Scan\ExistingConditions;
use OpenEMR\Modules\Sentinel\Scan\SnapshotItem;
use OpenEMR\Modules\Sentinel\State\Change;
use OpenEMR\Modules\Sentinel\Upgrade\ImpactHit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExistingConditionsTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function ukFileProvider(): array
    {
        return [
            'HL7 parser' => ['library/classes/class.Parser_HL7v2.php', ['RES-ORDER-CODE']],
            'LabCorp orders' => ['interface/procedure_tools/labcorp/gen_hl7_order.inc.php', ['RES-ORDER-CODE']],
            'Quest orders' => ['interface/procedure_tools/quest/gen_hl7_order.inc.php', ['RES-ORDER-CODE']],
            'questionnaire manager' => ['src/Controllers/Interface/Super/QuestionnaireImportController.php', ['FORM-QUESTIONNAIRE-CODE']],
            'questionnaire response service' => ['src/Services/QuestionnaireResponseService.php', ['FORM-QUESTIONNAIRE-CODE']],
            'portal' => ['portal/get_medications.php', ['PORTAL-CODE']],
            'allergy popup' => ['interface/patient_file/reminder/active_reminder_popup.php', ['CDS-CODE', 'ALG-CODE']],
            'open patient session' => ['src/Common/Session/PatientSessionUtil.php', ['ID-CONTEXT-CODE']],
            'patient tabs' => ['src/Tabs/PatientTabs/PatientTabGuard.php', ['ID-CONTEXT-CODE']],
            'patient finder' => ['interface/main/finder/dynamic_finder.php', ['ID-CONTEXT-CODE']],
            'e-signature row' => ['library/ESign/DbRow/Signable.php', ['RECORD-SIGNATURE']],
            'e-signature screen' => ['interface/esign/index.php', ['RECORD-SIGNATURE']],
            'LBF form save' => ['interface/forms/LBF/new.php', ['FORM-WRITE']],
            'encounter form list' => ['interface/patient_file/encounter/forms.php', ['FORM-DISPLAY']],
            'page bootstrap' => ['interface/globals.php', ['APP-BOOTSTRAP']],
            'encounter form registry' => ['library/forms.inc.php', ['FORM-WRITE']],
            'general tab code' => ['src/Tabs/TabsWrapper.php', []],
            'migration' => ['sql/8_6_0-to-8_7_0_upgrade.sql', ['DATA-MIGRATION']],
            'sample data' => ['sql/example_patient_data.sql', []],
            'new service' => ['src/Services/MedicationDoseCalculationService.php', ['CODE-UNCLASSIFIED']],
            'new directory' => ['src/Dosing/Calculator.php', ['CODE-UNCLASSIFIED']],
            'billing' => ['src/Billing/Claim.php', []],
            'specific rule wins over fallback' => ['src/Services/VitalsService.php', ['RES-VITALS-CODE']],
            'rule in the other pack wins over fallback' => ['src/Services/PrescriptionService.php', ['MED-CODE']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('ukFileProvider')]
    public function testUkRulesCoverClinicalCode(string $path, array $expected): void
    {
        $hits = (new RuleMatcher())->matchPacks(self::file($path), self::ukPacks());
        self::assertEqualsCanonicalizing($expected, array_map(static fn (array $h): string => $h['rule']->id, $hits));
    }

    public function testAnUntickedSettingIsSwitchedOff(): void
    {
        $rule = self::rule('ALG-CHECK-OFF');
        $change = static fn (ChangeKind $kind, ?string $before, ?string $after): Change => new Change(
            SourceType::GlobalSetting,
            'global:enable_allergy_check',
            'enable_allergy_check',
            $kind,
            ['value'],
            $before === null ? null : ['value' => $before],
            $after === null ? null : ['value' => $after],
        );
        self::assertTrue(RuleMatcher::matches($rule, $change(ChangeKind::Modified, '1', '')), 'the Globals screen stores an unticked box as an empty string');
        self::assertTrue(RuleMatcher::matches($rule, $change(ChangeKind::Modified, '1', '0')));
        self::assertTrue(RuleMatcher::matches($rule, $change(ChangeKind::Removed, '1', null)));
        self::assertFalse(RuleMatcher::matches($rule, $change(ChangeKind::Modified, '0', '')), 'still off');
        self::assertFalse(RuleMatcher::matches($rule, $change(ChangeKind::Modified, '', '1')));
        self::assertFalse(RuleMatcher::matches($rule, $change(ChangeKind::Modified, null, null)), 'an upgrade value that could not be read');
    }

    public function testFallbackFindingsAreGroupedByTheMostSpecificTarget(): void
    {
        $rule = self::rule('CODE-UNCLASSIFIED');
        self::assertSame('src/Services/', $rule->findingKey(self::file('src/Services/New/Thing.php')));
        self::assertSame('src/', $rule->findingKey(self::file('src/New/Thing.php')));
        self::assertSame('src/Services/VitalsService.php', self::rule('RES-VITALS-CODE')->findingKey(self::file('src/Services/VitalsService.php')));
        $pack = self::ukPacks()[0];
        self::assertFalse((new ImpactHit($pack, $rule, self::file('src/New/Thing.php'), '', []))->exact());
    }

    public function testARuleFilterChangeMatches(): void
    {
        $change = new Change(SourceType::ClinicalRule, 'clinical_rule', 'rule_colon', ChangeKind::Modified, ['filters'], ['filters' => 'include, required: age_min year 50'], ['filters' => 'include, required: age_min year 70']);
        self::assertTrue(RuleMatcher::matches(self::rule('CDS-RULE'), $change));
    }

    public function testInstalledConditionsAreFound(): void
    {
        $current = self::byScope([
            SnapshotItem::fromContent(SourceType::GlobalSetting, 'global:enable_allergy_check', 'enable_allergy_check', ['value' => '']),
            SnapshotItem::fromContent(SourceType::GlobalSetting, 'global:enable_cdr', 'enable_cdr', ['value' => '1']),
            SnapshotItem::fromContent(SourceType::Module, 'module', 'oe-module-weno', ['enabled' => '1', 'version' => '3.0.0', 'code' => 'a', 'files' => '1']),
            SnapshotItem::fromContent(SourceType::Module, 'module', 'oe-module-faxsms', ['enabled' => '0', 'version' => null, 'code' => 'b', 'files' => '1']),
            self::route('8', 'Each Eye', 'NCI-CONCEPT-ID:C38276', '1'),
            self::route('11', 'IV', 'NCI-CONCEPT-ID:C38276', '1'),
            self::route('9', 'Subcutaneous', 'NCI-CONCEPT-ID:C38299', '1'),
            self::route('99', 'Old subcutaneous', 'NCI-CONCEPT-ID:C38299', '0'),
            self::route('0', '', '', '1'),
            self::route('4', 'To Affected Area', '', '1'),
        ]);
        $found = [];
        foreach ((new ExistingConditions(new RuleMatcher()))->assess(self::ukPacks(), $current) as $hit) {
            self::assertSame(ChangeKind::Existing, $hit['change']->kind);
            $found[$hit['rule']->id . ' ' . $hit['change']->key] = $hit['change'];
        }
        self::assertEqualsCanonicalizing(
            ['ALG-CHECK-OFF enable_allergy_check', 'MOD-CUSTOM oe-module-weno', 'MED-SHARED-CODE drug_route/code:NCI-CONCEPT-ID:C38276'],
            array_keys($found),
        );
        self::assertSame("Each Eye [8]\nIV [11]", $found['MED-SHARED-CODE drug_route/code:NCI-CONCEPT-ID:C38276']->after['options'] ?? null);
    }

    public function testLocallyChangedCodeIsFound(): void
    {
        $drift = [
            'modified' => ['src/Services/VitalsService.php', 'src/Services/UserService.php'],
            'missing' => ['src/Services/GroupService.php'],
            'added' => ['src/Billing/Local.php'],
        ];
        $conditions = new ExistingConditions(new RuleMatcher());
        $hits = $conditions->assessFiles(self::ukPacks(), $drift, 'OpenEMR 8.6.0 release', static fn (Rule $rule, string $key): array => []);
        self::assertSame(
            ['src/Services/VitalsService.php', 'existing:src/Services/'],
            array_map(static fn (array $h): string => $h['change']->key, $hits),
        );
        self::assertSame("src/Services/UserService.php (modified)\nsrc/Services/GroupService.php (missing)", $hits[1]['change']->after['files'] ?? null);
        self::assertSame('existing:src/Services/', $hits[1]['rule']->findingKey($hits[1]['change']));

        // A file already reported as a change is not reported again as already installed.
        $filed = static fn (string ...$paths): \Closure => static fn (Rule $rule, string $key): array => $key === 'src/Services/' ? array_values($paths) : [];
        $hits = $conditions->assessFiles(self::ukPacks(), $drift, 'r', $filed('src/Services/UserService.php'));
        self::assertSame('src/Services/GroupService.php (missing)', $hits[1]['change']->after['files'] ?? null);
        self::assertCount(1, $conditions->assessFiles(self::ukPacks(), $drift, 'r', $filed('src/Services/UserService.php', 'src/Services/GroupService.php')));
    }

    public function testModuleRuleNeedsAnEnabledModule(): void
    {
        $rule = self::rule('MOD-CUSTOM');
        $change = static fn (string $before, string $after): Change => new Change(SourceType::Module, 'module', 'oe-module-weno', ChangeKind::Modified, ['code', 'enabled'], ['enabled' => $before], ['enabled' => $after]);
        self::assertTrue(RuleMatcher::matches($rule, $change('0', '1')));
        self::assertTrue(RuleMatcher::matches($rule, $change('1', '0')));
        self::assertFalse(RuleMatcher::matches($rule, $change('0', '0')));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badWatchProvider(): array
    {
        return [
            'shared code on a file' => ['{ source: file, targets: [src/], existing: shared_code }'],
            'value without to_value' => ['{ source: global, targets: [x], existing: value }'],
            'unknown check' => ['{ source: global, targets: [x], existing: maybe }'],
        ];
    }

    #[DataProvider('badWatchProvider')]
    public function testUnusableExistingChecksAreRejected(string $watch): void
    {
        $this->expectException(RulePackException::class);
        (new RulePackParser())->parse("pack: { name: x, version: 1, mode: uk_eu }\nrules:\n  - { id: A, version: 1, hazard_area: a, title: t, watch: $watch, suggest: { severity: minor, hazard: h } }", 'bad.yaml');
    }

    private static function file(string $path): Change
    {
        return new Change(SourceType::File, 'files', $path, ChangeKind::Added, ['content'], null, null);
    }

    private static function route(string $id, string $title, string $codes, string $activity): SnapshotItem
    {
        return SnapshotItem::fromContent(SourceType::ListOption, 'list:drug_route', 'drug_route/' . $id, ['title' => $title, 'codes' => $codes, 'activity' => $activity]);
    }

    /**
     * @param list<SnapshotItem> $items
     * @return array<string, array<string, SnapshotItem>>
     */
    private static function byScope(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[$item->scope][$item->key] = $item;
        }
        return $out;
    }

    /**
     * @return list<RulePack>
     */
    private static function ukPacks(): array
    {
        $packs = [];
        foreach (['uk-clinical-safety-core', 'uk-medicines-allergies'] as $name) {
            $file = __DIR__ . '/../../rulepacks/uk_eu/' . $name . '.yaml';
            $yaml = file_get_contents($file);
            self::assertIsString($yaml);
            $packs[] = (new RulePackParser())->parse($yaml, $file);
        }
        return $packs;
    }

    private static function rule(string $id): Rule
    {
        foreach (self::ukPacks() as $pack) {
            foreach ($pack->rules as $rule) {
                if ($rule->id === $id) {
                    return $rule;
                }
            }
        }
        self::fail('No UK rule ' . $id);
    }
}
