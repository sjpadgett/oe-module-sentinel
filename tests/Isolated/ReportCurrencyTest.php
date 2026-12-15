<?php

/**
 * Tests for whether a signed report is still current, and whether scanning can be relied on.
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
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckStatus;
use OpenEMR\Modules\Sentinel\Reports\ReportCurrency;
use OpenEMR\Modules\Sentinel\Reports\ReportKind;
use OpenEMR\Modules\Sentinel\Reports\ReportRepository;
use OpenEMR\Modules\Sentinel\Reports\SafetySnapshot;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\Rules\RulePackRepository;
use OpenEMR\Modules\Sentinel\Scan\ScanHealth;
use OpenEMR\Modules\Sentinel\State\Change;
use OpenEMR\Modules\Sentinel\State\StateRepository;
use OpenEMR\Modules\Sentinel\Workflow\FindingRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

final class ReportCurrencyTest extends TestCase
{
    public function testAnOperationalFindingDoesNotMakeASignedReportOutOfDate(): void
    {
        $packs = new RulePackRepository([], new RulePackParser(), new NullLogger());
        $health = new ScanHealth($packs, self::createStub(ClockInterface::class));
        $currency = new ReportCurrency(new ReportRepository(), new StateRepository(), $packs, new FindingRepository(), new RuleMatcher(), $health, '8.6.0');
        $reviewed = new \ReflectionMethod($currency, 'reviewed');
        $open = ['items' => [], 'changes' => [7 => ['X' => false]]];
        foreach ([[SourceType::Operation, null], [SourceType::Module, false]] as [$source, $expected]) {
            $change = new Change($source, 's', 'k', ChangeKind::Existing, [], null, []);
            self::assertSame($expected, $reviewed->invoke($currency, 7, '2026-12-15 10:00:00', $change, [], $open));
        }
    }

    /**
     * @return array<string, array{int, int, bool, list<string>, list<string>, CheckStatus}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function currencyProvider(): array
    {
        return [
            'nothing since' => [0, 0, false, [], [], CheckStatus::Met],
            'unreviewed change' => [1, 2, false, [], [], CheckStatus::Gap],
            'unreviewed change while scans are failing' => [1, 0, false, [], ['stale'], CheckStatus::Gap],
            'scans are failing' => [0, 0, false, [], ['stale'], CheckStatus::NotChecked],
            'reviewed change' => [0, 1, false, [], [], CheckStatus::Partial],
            'new rule packs' => [0, 0, true, [], [], CheckStatus::Partial],
            'unexplained difference' => [0, 0, false, ['global'], [], CheckStatus::Partial],
        ];
    }

    /**
     * @param list<string> $unexplained
     * @param list<string> $problems
     */
    #[DataProvider('currencyProvider')]
    public function testCurrency(int $unreviewed, int $reviewed, bool $packsChanged, array $unexplained, array $problems, CheckStatus $expected): void
    {
        self::assertSame($expected, ReportCurrency::evaluate(ReportKind::SafetyChange, '2026-12-15 10:00:00', $unreviewed, $reviewed, $packsChanged, $unexplained, $problems)->status);
    }

    public function testEachModeWithAReportHasItsOwnKind(): void
    {
        foreach (ReportKind::cases() as $kind) {
            self::assertSame($kind, ReportKind::forMode($kind->mode()));
        }
        self::assertStringContainsString('1 certification-relevant change(s)', ReportCurrency::evaluate(ReportKind::OncChange, '2026-12-15 10:00:00', 1, 0, false, [], [])->detail);
    }

    public function testOnlyDifferencesWithoutARecordedChangeAreUnexplained(): void
    {
        self::assertSame(['module'], ReportCurrency::unexplained(
            ['file' => 'a', 'list' => 'b'],
            ['file' => 'x', 'list' => 'b', 'module' => 'm'],
            ['file'],
        ));
    }

    public function testSnapshotRoundTrip(): void
    {
        $snapshot = new SafetySnapshot(42, ['file' => 'abc'], ['uk-clinical-safety-core' => 'def']);
        self::assertEquals($snapshot, SafetySnapshot::fromJson($snapshot->toJson()));
        self::assertNull(SafetySnapshot::fromJson(null));
        self::assertNull(SafetySnapshot::fromJson('{"packs":{}}'));
    }

    /**
     * @return array<string, array{list<array{started_at: string, status: string}>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function scanProvider(): array
    {
        $scan = static fn (string $at, string $status): array => ['started_at' => '2026-12-' . $at, 'status' => $status];
        return [
            'never scanned' => [[], false],
            'recent' => [[$scan('15 11:00:00', 'complete')], true],
            'stale' => [[$scan('14 11:00:00', 'complete')], false],
            'last one failed' => [[$scan('15 11:00:00', 'failed'), $scan('15 10:00:00', 'complete')], false],
            'one running now' => [[$scan('15 11:55:00', 'running'), $scan('15 10:55:00', 'complete')], true],
            'one stuck' => [[$scan('15 09:00:00', 'running'), $scan('15 08:00:00', 'complete')], false],
        ];
    }

    /**
     * @param list<array{started_at: string, status: string}> $scans
     */
    #[DataProvider('scanProvider')]
    public function testScanProblems(array $scans, bool $healthy): void
    {
        self::assertSame($healthy, ScanHealth::scanProblems($scans, new \DateTimeImmutable('2026-12-15 12:00:00')) === []);
    }
}
