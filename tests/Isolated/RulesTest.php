<?php

/**
 * Tests for rule pack parsing, the shipped packs and rule matching.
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
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Rules\RulePackException;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\Rules\RulePackRepository;
use OpenEMR\Modules\Sentinel\State\Change;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function shippedPackProvider(): array
    {
        $out = [];
        $files = glob(__DIR__ . '/../../rulepacks/*/*.yaml');
        foreach ($files === false ? [] : $files as $file) {
            $out[basename($file)] = [$file];
        }
        return $out;
    }

    #[DataProvider('shippedPackProvider')]
    public function testShippedPackParses(string $file): void
    {
        $yaml = file_get_contents($file);
        self::assertIsString($yaml);
        $pack = (new RulePackParser())->parse($yaml, $file);
        self::assertNotSame([], $pack->rules);
        self::assertSame(hash('sha256', $yaml), $pack->sha256);
        foreach ($pack->rules as $rule) {
            self::assertNotSame('', $rule->suggestedHazard, $rule->id);
        }
    }

    public function testShippedPacksWatchExpectedItems(): void
    {
        $watch = RulePackRepository::watchList(self::shippedPacks());
        self::assertContains('drug_route', $watch->listIds);
        self::assertContains('enable_allergy_check', $watch->globals);
        self::assertContains('DEM', $watch->layoutForms);
    }

    public function testRuleIdsAreUniqueAcrossShippedPacks(): void
    {
        $ids = [];
        foreach (self::shippedPacks() as $pack) {
            foreach ($pack->rules as $rule) {
                self::assertArrayNotHasKey($rule->id, $ids, 'Duplicate rule ' . $rule->id);
                $ids[$rule->id] = true;
            }
        }
    }

    public function testInvalidPacksAreRejected(): void
    {
        $this->expectException(RulePackException::class);
        (new RulePackParser())->parse("pack: { name: x, version: 1, mode: mars }\nrules: []", 'bad.yaml');
    }

    public function testUnknownSeverityIsRejected(): void
    {
        $this->expectException(RulePackException::class);
        (new RulePackParser())->parse(self::yaml('severity: awful'), 'bad.yaml');
    }

    public function testListRuleMatchesOnlyItsListAndFields(): void
    {
        $pack = (new RulePackParser())->parse(self::yaml('severity: considerable'), 't.yaml');
        $rule = $pack->rules[0];
        self::assertSame(ModeId::UkEu, $pack->mode);
        self::assertSame(Severity::Considerable, $rule->suggestedSeverity);

        $codes = self::listChange('drug_route/6', ['codes']);
        $seqOnly = self::listChange('drug_route/6', ['seq']);
        $otherList = self::listChange('drug_units/6', ['codes']);
        self::assertTrue(RuleMatcher::matches($rule, $codes));
        self::assertFalse(RuleMatcher::matches($rule, $seqOnly));
        self::assertFalse(RuleMatcher::matches($rule, $otherList));
    }

    public function testGlobalRuleWithTargetValue(): void
    {
        $alg = self::rule('ALG-CHECK-OFF');
        $off = new Change(SourceType::GlobalSetting, 'global:enable_allergy_check', 'enable_allergy_check', ChangeKind::Modified, ['value'], ['value' => '1'], ['value' => '0']);
        $on = new Change(SourceType::GlobalSetting, 'global:enable_allergy_check', 'enable_allergy_check', ChangeKind::Modified, ['value'], ['value' => '0'], ['value' => '1']);
        self::assertTrue(RuleMatcher::matches($alg, $off));
        self::assertFalse(RuleMatcher::matches($alg, $on));
    }

    public function testFileRuleMatchesByPathPrefix(): void
    {
        $rule = self::rule('XFER-CCDA');
        $inside = new Change(SourceType::File, 'files', 'src/Cda/InternalToCdaConverter.php', ChangeKind::Modified, ['content'], null, null);
        $outside = new Change(SourceType::File, 'files', 'src/Billing/Claim.php', ChangeKind::Modified, ['content'], null, null);
        self::assertTrue(RuleMatcher::matches($rule, $inside));
        self::assertFalse(RuleMatcher::matches($rule, $outside));
        self::assertSame([$rule], (new RuleMatcher())->match($inside, [$rule, self::rule('MED-ROUTE')]));
    }

    private static function yaml(string $severityLine): string
    {
        return <<<YAML
pack: { name: test, version: 1, mode: uk_eu }
rules:
  - id: T-1
    version: 1
    hazard_area: medicines
    title: Test
    watch: { source: list, targets: [drug_route] }
    fields: [codes, title]
    suggest: { $severityLine, hazard: "Something" }
YAML;
    }

    /**
     * @param list<string> $fields
     */
    private static function listChange(string $key, array $fields): Change
    {
        return new Change(SourceType::ListOption, 'list:' . strstr($key, '/', true), $key, ChangeKind::Modified, $fields, [], []);
    }

    /**
     * @return list<RulePack>
     */
    private static function shippedPacks(): array
    {
        $packs = [];
        foreach (self::shippedPackProvider() as [$file]) {
            $yaml = file_get_contents($file);
            self::assertIsString($yaml);
            $packs[] = (new RulePackParser())->parse($yaml, $file);
        }
        return $packs;
    }

    private static function rule(string $id): \OpenEMR\Modules\Sentinel\Rules\Rule
    {
        foreach (self::shippedPacks() as $pack) {
            foreach ($pack->rules as $rule) {
                if ($rule->id === $id) {
                    return $rule;
                }
            }
        }
        self::fail('No shipped rule ' . $id);
    }
}
