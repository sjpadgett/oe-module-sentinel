<?php

/**
 * Tests for comparing stored state with a fresh scan.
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
use OpenEMR\Modules\Sentinel\Scan\SnapshotItem;
use OpenEMR\Modules\Sentinel\State\Differ;
use OpenEMR\Modules\Sentinel\State\StateEntry;
use PHPUnit\Framework\TestCase;

final class DifferTest extends TestCase
{
    public function testUnchangedItemsProduceNoChanges(): void
    {
        $item = self::route('6', 'Left Eye', 'NCI-CONCEPT-ID:C38300');
        self::assertSame([], (new Differ())->diff(['drug_route/6' => self::entry($item)], ['drug_route/6' => $item]));
    }

    public function testModifiedItemReportsOnlyChangedFields(): void
    {
        $before = self::route('6', 'Left Eye', 'NCI-CONCEPT-ID:C38300');
        $after = self::route('6', 'Left Eye', 'NCI-CONCEPT-ID:C38287');
        $changes = (new Differ())->diff(['drug_route/6' => self::entry($before)], ['drug_route/6' => $after]);
        self::assertCount(1, $changes);
        self::assertSame(ChangeKind::Modified, $changes[0]->kind);
        self::assertSame(['codes'], $changes[0]->changedFields);
        self::assertSame('NCI-CONCEPT-ID:C38300', $changes[0]->before['codes'] ?? null);
        self::assertSame('NCI-CONCEPT-ID:C38287', $changes[0]->after['codes'] ?? null);
    }

    public function testAddedAndRemovedItems(): void
    {
        $old = self::route('6', 'Left Eye', 'x');
        $new = self::route('9', 'Both Ears', 'y');
        $changes = (new Differ())->diff(['drug_route/6' => self::entry($old)], ['drug_route/9' => $new]);
        self::assertCount(2, $changes);
        self::assertSame(ChangeKind::Added, $changes[0]->kind);
        self::assertSame('drug_route/9', $changes[0]->key);
        self::assertNull($changes[0]->before);
        self::assertSame(ChangeKind::Removed, $changes[1]->kind);
        self::assertSame('drug_route/6', $changes[1]->key);
        self::assertNull($changes[1]->after);
    }

    public function testFileChangeReportsContent(): void
    {
        $before = new StateEntry(SourceType::File, 'files', 'src/A.php', str_repeat('a', 64), null);
        $after = new SnapshotItem(SourceType::File, 'files', 'src/A.php', str_repeat('b', 64), null);
        $changes = (new Differ())->diff(['src/A.php' => $before], ['src/A.php' => $after]);
        self::assertSame(['content'], $changes[0]->changedFields);
    }

    public function testAFieldNotRecordedBeforeIsStoredButIsNotAChange(): void
    {
        $before = ['rule_a' => self::entry(self::clinicalRule(['targets' => 't1']))];
        $same = ['rule_a' => self::clinicalRule(['targets' => 't1', 'filters' => 'age 50'])];
        $differ = new Differ();
        self::assertSame([], $differ->diff($before, $same));
        self::assertSame([$same['rule_a']], $differ->widened($before, $same));

        $changed = ['rule_a' => self::clinicalRule(['targets' => 't2', 'filters' => 'age 50'])];
        self::assertSame(['targets'], $differ->diff($before, $changed)[0]->changedFields);
        self::assertSame([], $differ->widened($before, $changed));

        $nullBefore = ['rule_a' => self::entry(self::clinicalRule(['targets' => 't1', 'filters' => null]))];
        self::assertSame(['filters'], $differ->diff($nullBefore, $same)[0]->changedFields);
    }

    public function testAnOffSettingSavedAgainIsNotAChange(): void
    {
        $setting = static fn (string $value): SnapshotItem => SnapshotItem::fromContent(SourceType::GlobalSetting, 'global:rest_api', 'rest_api', ['value' => $value]);
        $differ = new Differ();
        foreach ([['0', ''], ['', '0']] as [$old, $new]) {
            $before = ['rest_api' => self::entry($setting($old))];
            self::assertSame([], $differ->diff($before, ['rest_api' => $setting($new)]));
            self::assertSame([], $differ->widened($before, ['rest_api' => $setting($new)]));
        }
        foreach ([['0', '1'], ['1', ''], ['', '1']] as [$old, $new]) {
            self::assertCount(1, $differ->diff(['rest_api' => self::entry($setting($old))], ['rest_api' => $setting($new)]));
        }
    }

    public function testAnEmptyFieldSavedAsBlankInsteadOfNullIsNotAChange(): void
    {
        $option = static fn (?string $notes, string $activity = '1'): SnapshotItem => SnapshotItem::fromContent(
            SourceType::ListOption,
            'list:proc_res_abnormal',
            'proc_res_abnormal/vhigh',
            ['title' => 'Above upper panic limits', 'notes' => $notes, 'activity' => $activity],
        );
        $differ = new Differ();
        $before = ['proc_res_abnormal/vhigh' => self::entry($option(null))];
        $after = ['proc_res_abnormal/vhigh' => $option('')];
        self::assertSame([], $differ->diff($before, $after));
        self::assertSame([], $differ->widened($before, $after), 'kept as stored, so a signed report stays current');

        $deactivated = ['proc_res_abnormal/vhigh' => $option('', '0')];
        self::assertSame(['activity'], $differ->diff($before, $deactivated)[0]->changedFields);
        self::assertSame(['notes'], $differ->diff($before, ['proc_res_abnormal/vhigh' => $option('Call the clinician')])[0]->changedFields);
    }

    public function testContentHashIgnoresKeyOrder(): void
    {
        $a = SnapshotItem::fromContent(SourceType::GlobalSetting, 'global:x', 'x', ['a' => '1', 'b' => '2']);
        $b = SnapshotItem::fromContent(SourceType::GlobalSetting, 'global:x', 'x', ['b' => '2', 'a' => '1']);
        self::assertSame($a->hash, $b->hash);
    }

    /**
     * @param array<string, ?string> $content
     */
    private static function clinicalRule(array $content): SnapshotItem
    {
        return SnapshotItem::fromContent(SourceType::ClinicalRule, 'clinical_rule', 'rule_a', $content);
    }

    private static function route(string $id, string $title, string $codes): SnapshotItem
    {
        return SnapshotItem::fromContent(SourceType::ListOption, 'list:drug_route', 'drug_route/' . $id, [
            'title' => $title,
            'codes' => $codes,
            'notes' => 'OTH',
            'activity' => '1',
        ]);
    }

    private static function entry(SnapshotItem $item): StateEntry
    {
        return new StateEntry($item->source, $item->scope, $item->key, $item->hash, $item->content);
    }
}
