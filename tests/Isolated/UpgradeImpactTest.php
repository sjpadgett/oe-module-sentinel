<?php

/**
 * Tests for release manifests, the upgrade script reader and pre-upgrade impact.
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
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\CriteriaMap;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestResultRepository;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\UsOncPolicy;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\State\Change;
use OpenEMR\Modules\Sentinel\Upgrade\ImpactHit;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestBuilder;
use OpenEMR\Modules\Sentinel\Upgrade\ReleaseManifest;
use OpenEMR\Modules\Sentinel\Upgrade\SqlTouch;
use OpenEMR\Modules\Sentinel\Upgrade\SqlTouchParser;
use OpenEMR\Modules\Sentinel\Upgrade\UpgradeImpact;
use OpenEMR\Modules\Sentinel\Upgrade\UpgradeScript;
use OpenEMR\Modules\Sentinel\Workflow\FindingRepository;
use OpenEMR\Modules\Sentinel\Workflow\FindingService;
use OpenEMR\Modules\Sentinel\Workflow\ModePolicies;
use PHPUnit\Framework\TestCase;

final class UpgradeImpactTest extends TestCase
{
    private const SQL = <<<'SQL_UPGRADE'
        --
        -- Comment with a ; semicolon
        --
        #IfNotRow2D list_options list_id drug_route option_id sub
        INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `codes`, `seq`) VALUES ('drug_route', 'sub', 'Sublingual; under the tongue', 'NCI-CONCEPT-ID:C38300', 10),
          ('drug_route', 'o''ral', 'Oral \'PO\'', '', 20);
        #EndIf
        UPDATE `list_options` SET `codes` = 'SNOMED-CT:248153007' WHERE `list_id` = 'administrative_sex' AND `option_id` = 'Male';
        UPDATE `layout_options` SET `uor` = 0 WHERE `form_id` = 'DEM' AND `field_id` IN ('care_team_facility', 'care_team_status') AND `uor` = 1;
        UPDATE `globals` SET `gl_value` = '0' WHERE `gl_name` = 'enable_auditlog';
        DELETE FROM list_options WHERE list_id = 'drug_route';
        INSERT INTO `patient_data` (`fname`) VALUES ('ignored');
        #IfNotTable new_table
        CREATE TABLE `new_table` (`id` int(11) NOT NULL, `note` varchar(10) DEFAULT 'a;b');
        #EndIf
        ALTER TABLE `form_vitals` ADD COLUMN `x` int(11);
        SQL_UPGRADE;

    public function testParserReadsWatchedWritesAndSchemaChanges(): void
    {
        $parsed = (new SqlTouchParser())->parse(self::SQL);
        self::assertSame(['form_vitals', 'new_table'], $parsed['tables']);
        $t = $parsed['touches'];
        self::assertCount(6, $t);

        self::assertEquals(new SqlTouch('list_options', ChangeKind::Added, ['list_id' => ['drug_route'], 'option_id' => ['sub']], ['title', 'codes', 'seq'], []), $t[0]);
        self::assertSame(['o\'ral'], $t[1]->key('option_id'));
        self::assertEquals(new SqlTouch('list_options', ChangeKind::Modified, ['list_id' => ['administrative_sex'], 'option_id' => ['Male']], ['codes'], []), $t[2]);
        self::assertSame(['DEM'], $t[3]->key('form_id'));
        self::assertSame(['care_team_facility', 'care_team_status'], $t[3]->key('field_id'));
        self::assertSame(['gl_name' => ['enable_auditlog']], $t[4]->keys);
        self::assertSame('0', $t[4]->values['gl_value']);
        self::assertEquals(new SqlTouch('list_options', ChangeKind::Removed, ['list_id' => ['drug_route']], [], []), $t[5]);
        self::assertEquals($t[0], SqlTouch::fromArray($t[0]->toArray()));
    }

    public function testParserIgnoresCommentsAfterAStatement(): void
    {
        $sql = <<<'SQL_UPGRADE'
            UPDATE `globals` SET `gl_value` = '1' WHERE `gl_name` = 'a'; -- don't skip what follows
            UPDATE `globals` SET `gl_value` = '2' WHERE `gl_name` = 'b'; # it's a comment
            /* a block; with 'quotes */ UPDATE `globals` SET `gl_value` = '-- not a comment' WHERE `gl_name` = 'c';
            SQL_UPGRADE;
        $touches = (new SqlTouchParser())->parse($sql)['touches'];
        self::assertSame([['a'], ['b'], ['c']], array_map(static fn (SqlTouch $t): array => $t->key('gl_name'), $touches));
        self::assertSame('-- not a comment', $touches[2]->values['gl_value']);
    }

    public function testUpgradeScriptVersionsAndOrdering(): void
    {
        self::assertSame(['8.1.0', '8.2.0'], UpgradeScript::versions('8_1_0-to-8_2_0_upgrade.sql'));
        self::assertNull(UpgradeScript::versions('ippf_upgrade.sql'));
        self::assertSame('8.7.0', UpgradeScript::numeric('8.7.0-dev'));
        $manifest = new ReleaseManifest('8.2.0', '', [], [
            '8_1_1-to-8_2_0_upgrade.sql' => new UpgradeScript('8_1_1-to-8_2_0_upgrade.sql', '8.1.1', '8.2.0', [], []),
            '8_0_0-to-8_1_0_upgrade.sql' => new UpgradeScript('8_0_0-to-8_1_0_upgrade.sql', '8.0.0', '8.1.0', [], []),
            '8_1_0-to-8_1_1_upgrade.sql' => new UpgradeScript('8_1_0-to-8_1_1_upgrade.sql', '8.1.0', '8.1.1', [], []),
        ]);
        self::assertSame(
            ['8_1_0-to-8_1_1_upgrade.sql', '8_1_1-to-8_2_0_upgrade.sql'],
            array_map(static fn (UpgradeScript $s): string => $s->name, $manifest->scriptsFrom('8.1.0')),
        );
        self::assertSame([], $manifest->scriptsFrom('8.2.0'));
    }

    public function testManifestChecksumIsVerifiedAndTamperingRefused(): void
    {
        $script = new UpgradeScript('8_1_0-to-8_2_0_upgrade.sql', '8.1.0', '8.2.0', (new SqlTouchParser())->parse(self::SQL)['touches'], ['new_table']);
        $manifest = new ReleaseManifest('8.2.0', '2026-12-07T00:00:00+00:00', ['src/A.php' => str_repeat('a', 64)], [$script->name => $script], 'openemr/openemr@v8_2_0');
        $read = ReleaseManifest::fromJson($manifest->toJson());
        self::assertTrue($read->verified);
        self::assertSame($manifest->checksum(), $read->checksum());
        self::assertEquals($script, $read->upgradeScripts[$script->name]);

        $old = ReleaseManifest::fromJson('{"openemr_version": "8.1.0", "files": {}}');
        self::assertNull($old->verified);

        $this->expectException(\UnexpectedValueException::class);
        ReleaseManifest::fromJson(str_replace(str_repeat('a', 64), str_repeat('b', 64), $manifest->toJson()));
    }

    public function testBuilderReadsVersionFilesAndUpgradeScripts(): void
    {
        $root = sys_get_temp_dir() . '/sentinel-build-' . bin2hex(random_bytes(4));
        mkdir($root . '/sql', 0777, true);
        mkdir($root . '/src', 0777, true);
        file_put_contents($root . '/version.php', "<?php\n\$v_major = '8';\n\$v_minor = '2';\n\$v_patch = '0';\n\$v_tag   = '';\n\$v_realpatch = '1';\n");
        file_put_contents($root . '/src/A.php', 'a');
        file_put_contents($root . '/sql/8_1_0-to-8_2_0_upgrade.sql', self::SQL);
        file_put_contents($root . '/sql/ippf_upgrade.sql', '');
        try {
            $manifest = (new ManifestBuilder())->build($root, 'now', 'test');
        } finally {
            foreach (['src/A.php', 'sql/8_1_0-to-8_2_0_upgrade.sql', 'sql/ippf_upgrade.sql', 'version.php'] as $file) {
                unlink($root . '/' . $file);
            }
            rmdir($root . '/src');
            rmdir($root . '/sql');
            rmdir($root);
        }
        self::assertSame('8.2.0.1', $manifest->openemrVersion);
        self::assertSame(hash('sha256', 'a'), $manifest->files['src/A.php']);
        self::assertArrayHasKey('sql/8_1_0-to-8_2_0_upgrade.sql', $manifest->files);
        self::assertSame(['8_1_0-to-8_2_0_upgrade.sql'], array_keys($manifest->upgradeScripts));
        self::assertCount(6, $manifest->upgradeScripts['8_1_0-to-8_2_0_upgrade.sql']->touches);
    }

    public function testImpactFindsRuleHitsLocalConflictsAndCriteria(): void
    {
        $h = static fn (string $c): string => str_repeat($c, 64);
        $base = new ReleaseManifest('8.1.0', '', [
            'src/Services/Cda/Gen.php' => $h('a'),
            'src/Services/Cda/Old.php' => $h('a'),
            'interface/billing/x.php' => $h('a'),
            'interface/billing/y.php' => $h('a'),
        ]);
        $script = new UpgradeScript('8_1_0-to-8_2_0_upgrade.sql', '8.1.0', '8.2.0', (new SqlTouchParser())->parse(self::SQL)['touches'], ['new_table']);
        $target = new ReleaseManifest('8.2.0', '', [
            'src/Services/Cda/Gen.php' => $h('b'),
            'src/Services/Cda/New.php' => $h('c'),
            'interface/billing/x.php' => $h('b'),
            'interface/billing/y.php' => $h('a'),
        ], [$script->name => $script]);
        $installed = ['src/Services/Cda/Gen.php' => $h('e'), 'src/Services/Cda/Old.php' => $h('a'), 'interface/billing/x.php' => $h('a'), 'interface/billing/y.php' => $h('f')];

        $packs = [self::pack('uk_eu/uk-medicines-allergies.yaml'), self::pack('us_onc/onc-certified-criteria.yaml')];
        $policies = new ModePolicies([ModeId::UsOnc->value => new UsOncPolicy(new CriteriaMap(), new TestResultRepository(), new SettingsRepository())]);
        $report = (new UpgradeImpact(new RuleMatcher(), $policies))->analyse('8.1.0', $installed, $base, $target, $packs, new \DateTimeImmutable('2026-12-07'));

        self::assertSame(['modified' => 2, 'added' => 1, 'removed' => 1], $report->fileCounts);
        self::assertSame(['interface/billing/y.php', 'src/Services/Cda/Gen.php'], $report->localChanges);
        // y.php is the same in both releases, but the upgrade still reverts the local edit
        self::assertSame(['interface/billing/y.php', 'src/Services/Cda/Gen.php'], $report->conflicts);
        self::assertSame(['8_1_0-to-8_2_0_upgrade.sql'], $report->scripts);
        self::assertSame(['new_table'], $report->schemaTables);
        self::assertSame(2, $report->unmatchedFiles);
        self::assertSame([], $report->unplaced);

        $ids = array_map(static fn (ImpactHit $hit): string => $hit->rule->id . ' ' . $hit->change->key, $report->hits);
        self::assertContains('ONC-CCDA-CODE src/Services/Cda/Gen.php', $ids);
        self::assertContains('ONC-CCDA-CODE src/Services/Cda/Old.php', $ids);
        self::assertContains('MED-ROUTE drug_route/sub', $ids);
        self::assertContains('ONC-ROUTE drug_route/sub', $ids);
        self::assertContains('ONC-DEM-LISTS administrative_sex/Male', $ids);
        self::assertContains('ONC-AUDIT-OFF enable_auditlog', $ids);
        self::assertContains('MED-ROUTE drug_route/*', $ids);

        $cda = self::hit($report->hits, 'ONC-CCDA-CODE', 'src/Services/Cda/Gen.php');
        self::assertSame('', $cda->script);
        self::assertContains('(b)(1)', $cda->criteria);
        self::assertSame($h('b'), $cda->expectedHash());
        self::assertSame('removed', self::hit($report->hits, 'ONC-CCDA-CODE', 'src/Services/Cda/Old.php')->expectedHash());
        $route = self::hit($report->hits, 'MED-ROUTE', 'drug_route/sub');
        self::assertSame([], $route->criteria);
        self::assertTrue($route->exact());
        self::assertNull($route->expectedHash());
        self::assertFalse(self::hit($report->hits, 'MED-ROUTE', 'drug_route/*')->exact());
        self::assertArrayHasKey('(b)(1)', $report->byCriterion());
        self::assertArrayHasKey('medicines', $report->byHazardArea());
        self::assertCount(count($report->hits), [...$report->fileHits(), ...$report->configHits()]);
    }

    public function testFilesOnlyAFallbackRuleCoversAreCountedByDirectory(): void
    {
        $files = static fn (string $c): array => array_fill_keys(['library/a.php', 'library/b.php', 'library/ajax/c.php', 'src/Rx/d.php'], str_repeat($c, 64));
        $base = new ReleaseManifest('8.1.0', '', $files('a'));
        $report = (new UpgradeImpact(new RuleMatcher(), new ModePolicies()))->analyse('8.1.0', $base->files, $base, new ReleaseManifest('8.2.0', '', $files('b')), [self::pack('uk_eu/uk-medicines-allergies.yaml'), self::pack('uk_eu/uk-clinical-safety-core.yaml')], new \DateTimeImmutable('2026-12-07'));
        self::assertSame(
            [['CODE-UNCLASSIFIED', 'library/', 2], ['CODE-UNCLASSIFIED', 'library/ajax/', 1]],
            array_map(static fn (array $g): array => [$g['rule']->id, $g['directory'], $g['files']], $report->unclassified()),
        );
    }

    public function testRevertedLocalEditIsPredictedAndUnplacedStatementsAreListed(): void
    {
        $h = static fn (string $c): string => str_repeat($c, 64);
        $files = ['src/Services/Cda/Gen.php' => $h('a')];
        $sql = "DELETE FROM `list_options` WHERE `option_id` = 'x';\n";
        $script = new UpgradeScript('8_1_0-to-8_2_0_upgrade.sql', '8.1.0', '8.2.0', (new SqlTouchParser())->parse($sql)['touches'], []);
        $base = new ReleaseManifest('8.1.0', '', $files);
        $target = new ReleaseManifest('8.2.0', '', $files, [$script->name => $script]);
        $policies = new ModePolicies([ModeId::UsOnc->value => new UsOncPolicy(new CriteriaMap(), new TestResultRepository(), new SettingsRepository())]);
        $report = (new UpgradeImpact(new RuleMatcher(), $policies))->analyse('8.1.0', ['src/Services/Cda/Gen.php' => $h('e')], $base, $target, [self::pack('us_onc/onc-certified-criteria.yaml')], new \DateTimeImmutable('2026-12-07'));

        self::assertSame(['modified' => 0, 'added' => 0, 'removed' => 0], $report->fileCounts);
        self::assertSame(['src/Services/Cda/Gen.php'], $report->conflicts);
        self::assertSame($h('a'), self::hit($report->hits, 'ONC-CCDA-CODE', 'src/Services/Cda/Gen.php')->expectedHash());
        self::assertSame([['script' => '8_1_0-to-8_2_0_upgrade.sql', 'table' => 'list_options', 'kind' => 'removed']], $report->unplaced);
    }

    public function testWithoutBaseTheInstalledFilesAreTheReference(): void
    {
        $target = new ReleaseManifest('8.2.0', '', ['src/A.php' => str_repeat('b', 64)]);
        $policies = new ModePolicies();
        $report = (new UpgradeImpact(new RuleMatcher(), $policies))->analyse('8.1.0', ['src/A.php' => str_repeat('a', 64)], null, $target, [], new \DateTimeImmutable());
        self::assertFalse($report->baseAvailable);
        self::assertSame([], $report->localChanges);
        self::assertSame(['modified' => 1, 'added' => 0, 'removed' => 0], $report->fileCounts);
    }

    public function testUpgradeScanConfirmsOnlyTheExpectedChange(): void
    {
        $prediction = FindingRepository::hydrate(['id' => '9', 'upgrade_target' => '8.2.0', 'expected_hash' => str_repeat('b', 64)]);
        self::assertTrue($prediction->awaitingUpgrade());
        $file = static fn (ChangeKind $kind, ?string $hash): Change => new Change(SourceType::File, 'files', 'src/A.php', $kind, ['content'], null, null, $hash);
        self::assertTrue(FindingService::confirms($prediction, $file(ChangeKind::Modified, str_repeat('b', 64))));
        self::assertFalse(FindingService::confirms($prediction, $file(ChangeKind::Modified, str_repeat('c', 64))));

        $removal = FindingRepository::hydrate(['upgrade_target' => '8.2.0', 'expected_hash' => 'removed']);
        self::assertTrue(FindingService::confirms($removal, $file(ChangeKind::Removed, null)));

        $anyChange = FindingRepository::hydrate(['upgrade_target' => '8.2.0']);
        self::assertTrue(FindingService::confirms($anyChange, $file(ChangeKind::Modified, str_repeat('d', 64))));

        $confirmed = FindingRepository::hydrate(['upgrade_target' => '8.2.0', 'confirmed_change_id' => '12']);
        self::assertFalse($confirmed->awaitingUpgrade());
        self::assertSame(12, $confirmed->confirmedChangeId);
    }

    private static function pack(string $path): RulePack
    {
        $file = __DIR__ . '/../../rulepacks/' . $path;
        $yaml = file_get_contents($file);
        self::assertIsString($yaml);
        return (new RulePackParser())->parse($yaml, $file);
    }

    /**
     * @param list<ImpactHit> $hits
     */
    private static function hit(array $hits, string $ruleId, string $key): ImpactHit
    {
        foreach ($hits as $hit) {
            if ($hit->rule->id === $ruleId && $hit->change->key === $key) {
                return $hit;
            }
        }
        self::fail('No hit for ' . $ruleId . ' ' . $key);
    }
}
