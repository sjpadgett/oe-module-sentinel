<?php

/**
 * Operational surveillance: limits, raising and clearing, readiness and the shipped packs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Tests\Isolated;

use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckStatus;
use OpenEMR\Modules\Sentinel\Operations\Measurement;
use OpenEMR\Modules\Sentinel\Operations\OperationCheck;
use OpenEMR\Modules\Sentinel\Operations\OperationHealth;
use OpenEMR\Modules\Sentinel\Operations\OperationLimits;
use OpenEMR\Modules\Sentinel\Operations\OperationResult;
use OpenEMR\Modules\Sentinel\Operations\OperationStatus;
use OpenEMR\Modules\Sentinel\Operations\Surveillance;
use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Rules\RulePackException;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\Rules\RulePackRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class OperationsTest extends TestCase
{
    private const T1 = '2026-12-15 10:00:00';
    private const T2 = '2026-12-15 11:00:00';

    public function testGoingOverTheLimitRaisesOnceAndKeepsItsStart(): void
    {
        $limits = new OperationLimits(24, 365, 2);
        $ok = OperationResult::next(null, Measurement::counted(2, '2026-12-01 00:00:00'), $limits, self::T1);
        self::assertSame(OperationStatus::Ok, $ok->status);
        self::assertFalse($ok->needsFinding(null));

        $over = OperationResult::next($ok, Measurement::counted(3, '2026-12-01 00:00:00'), $limits, self::T1);
        self::assertSame(OperationStatus::Breach, $over->status);
        self::assertTrue($over->needsFinding($ok));

        $still = OperationResult::next($over, Measurement::counted(4, '2026-12-01 00:00:00'), $limits, self::T2);
        self::assertFalse($still->needsFinding($over));
        self::assertSame(self::T1, $still->breachSince);
    }

    public function testABreachFoundByTheFirstCheckIsRaised(): void
    {
        self::assertTrue(OperationResult::next(null, Measurement::counted(1, null), new OperationLimits(0, 0, 0), self::T1)->needsFinding(null));
    }

    public function testABacklogIsRaisedAgainOnlyWhenItHasDoubled(): void
    {
        $limits = new OperationLimits(24, 365, 0);
        $first = OperationResult::next(null, Measurement::counted(10, null), $limits, self::T1);
        $more = OperationResult::next($first, Measurement::counted(19, null), $limits, self::T2);
        self::assertFalse($more->needsFinding($first));
        $doubled = OperationResult::next($more, Measurement::counted(20, null), $limits, self::T2);
        self::assertTrue($doubled->needsFinding($more));

        $one = OperationResult::next(null, Measurement::counted(1, null), $limits, self::T1);
        self::assertFalse(OperationResult::next($one, Measurement::counted(2, null), $limits, self::T2)->needsFinding($one));
    }

    public function testAFailedCheckNeitherClearsABreachNorRaisesItAgain(): void
    {
        $limits = new OperationLimits(24, 365, 0);
        $over = OperationResult::next(null, Measurement::counted(3, null), $limits, self::T1);
        $failed = OperationResult::next($over, null, $limits, self::T2);
        self::assertSame(OperationStatus::Unavailable, $failed->status);
        self::assertFalse($failed->recovered($over));
        self::assertFalse(OperationResult::next($failed, Measurement::counted(3, null), $limits, self::T2)->needsFinding($failed));
    }

    public function testRecoveryIsNotedAndTheNextBreachIsRaised(): void
    {
        $limits = new OperationLimits(24, 365, 0);
        $over = OperationResult::next(null, Measurement::counted(3, null), $limits, self::T1);
        $clear = OperationResult::next($over, Measurement::counted(0, null), $limits, self::T2);
        self::assertTrue($clear->recovered($over));
        self::assertTrue(OperationResult::next($clear, Measurement::counted(1, null), $limits, self::T2)->needsFinding($clear));
    }

    public function testTheFindingRecordHoldsTotalsOnly(): void
    {
        $limits = new OperationLimits(24, 365, 0);
        $change = Surveillance::change(OperationCheck::CriticalResults, $limits, OperationResult::next(null, Measurement::counted(3, '2026-12-01 00:00:00'), $limits, self::T1));
        self::assertSame('critical_results_unreviewed', $change->key);
        self::assertSame(['condition', 'count', 'limit', 'oldest', 'detail', 'see'], array_keys($change->after ?? []));
        self::assertSame('3', $change->after['count'] ?? null);
    }

    /**
     * @param list<array{?OperationStatus, bool}> $rows status (null when never checked) and whether it is out of date
     */
    #[DataProvider('readinessProvider')]
    public function testReadinessIsNeverMetOnAFailedOrMissingCheck(array $rows, CheckStatus $expected): void
    {
        $pack = self::pack('uk_eu/uk-operational-surveillance.yaml');
        $board = [];
        foreach ($rows as [$status, $stale]) {
            $rule = $pack->rules[0];
            $board[] = [
                'rule' => $rule,
                'check' => OperationCheck::CriticalResults,
                'limits' => new OperationLimits(24, 365, 0),
                'result' => $status === null ? null : new OperationResult($status, 1, null, '', self::T1),
                'stale' => $stale,
            ];
        }
        self::assertSame($expected, OperationHealth::evaluate($board)->status);
    }

    /**
     * @return array<string, array{list<array{?OperationStatus, bool}>, CheckStatus}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function readinessProvider(): array
    {
        return [
            'no approved checks' => [[], CheckStatus::NotChecked],
            'all within limits' => [[[OperationStatus::Ok, false], [OperationStatus::NotUsed, false]], CheckStatus::Met],
            'one over' => [[[OperationStatus::Ok, false], [OperationStatus::Breach, false]], CheckStatus::Gap],
            'over, and one failed' => [[[OperationStatus::Unavailable, false], [OperationStatus::Breach, false]], CheckStatus::Gap],
            'one failed' => [[[OperationStatus::Ok, false], [OperationStatus::Unavailable, false]], CheckStatus::NotChecked],
            'one never checked' => [[[OperationStatus::Ok, false], [null, true]], CheckStatus::NotChecked],
            'out of date' => [[[OperationStatus::Ok, true]], CheckStatus::NotChecked],
            'nothing in use' => [[[OperationStatus::NotUsed, false]], CheckStatus::NotChecked],
        ];
    }

    public function testBothModesCoverEveryCheckWithTheSameLimits(): void
    {
        $limits = static function (RulePack $pack): array {
            $out = [];
            foreach ($pack->rules as $rule) {
                $out[$rule->operation()->value ?? ''] = $rule->limits?->describe();
            }
            return $out;
        };
        $uk = $limits(self::pack('uk_eu/uk-operational-surveillance.yaml'));
        self::assertSame($uk, $limits(self::pack('us_onc/onc-operational-surveillance.yaml')));
        self::assertSame(array_map(static fn (OperationCheck $c): string => $c->value, OperationCheck::cases()), array_keys($uk));
    }

    #[DataProvider('badWatchProvider')]
    public function testAnOperationalRuleMustNameOneCheckAndEveryLimit(string $watch): void
    {
        $this->expectException(RulePackException::class);
        (new RulePackParser())->parse(self::yaml('p', $watch), 'test.yaml');
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badWatchProvider(): array
    {
        $limits = 'limits: { older_than_hours: 24, within_days: 30, max: 0 }';
        return [
            'unknown check' => ["targets: [nope], $limits"],
            'two checks' => ["targets: [email_failed, duplicate_patients], $limits"],
            'no limits' => ['targets: [email_failed]'],
            'a limit missing' => ['targets: [email_failed], limits: { older_than_hours: 24, max: 0 }'],
            'window shorter than the wait' => ['targets: [email_failed], limits: { older_than_hours: 48, within_days: 2, max: 0 }'],
            'negative' => ['targets: [email_failed], limits: { older_than_hours: 1, within_days: 2, max: -1 }'],
            'an existing check' => ["targets: [email_failed], existing: present, $limits"],
        ];
    }

    public function testASitePackReplacesTheShippedPackOfTheSameName(): void
    {
        $dir = sys_get_temp_dir() . '/sentinel-packs-' . bin2hex(random_bytes(4));
        $watch = static fn (int $max): string => "targets: [email_failed], limits: { older_than_hours: 24, within_days: 30, max: $max }";
        $files = [$dir . '/shipped/a.yaml' => self::yaml('a', $watch(0)), $dir . '/shipped/b.yaml' => self::yaml('b', $watch(0)), $dir . '/site/mine.yaml' => self::yaml('a', $watch(7))];
        try {
            foreach ($files as $file => $yaml) {
                if (!is_dir(dirname($file))) {
                    mkdir(dirname($file), 0777, true);
                }
                file_put_contents($file, $yaml);
            }
            $repository = new RulePackRepository([$dir . '/shipped', $dir . '/site'], new RulePackParser(), new NullLogger());
            $max = array_map(static fn (RulePack $p): array => [$p->name, array_map(static fn (Rule $r): ?int => $r->limits?->max, $p->rules)], $repository->all());
            self::assertSame([['a', [7]], ['b', [0]]], $max);
            self::assertSame(['a' => 1], $repository->replaced());
        } finally {
            foreach (array_keys($files) as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            foreach (['/shipped', '/site', ''] as $sub) {
                if (is_dir($dir . $sub)) {
                    rmdir($dir . $sub);
                }
            }
        }
    }

    private static function yaml(string $name, string $watch): string
    {
        return <<<YAML
            pack: { name: $name, version: 1, mode: uk_eu }
            rules:
              - id: X
                version: 1
                hazard_area: a
                title: t
                watch: { source: operation, $watch }
                suggest: { severity: minor, hazard: h }
            YAML;
    }

    private static function pack(string $file): RulePack
    {
        $path = __DIR__ . '/../../rulepacks/' . $file;
        $yaml = file_get_contents($path);
        self::assertIsString($yaml);
        return (new RulePackParser())->parse($yaml, $path);
    }
}
