<?php

/**
 * Data for the US ONC certified-criteria change report: the criteria change
 * log, re-test tracker, SED impact list, DSI attribute gaps, certified-build
 * drift and QMS record counts for a period. A calendar-year report is the
 * change evidence for that year's Real World Testing results.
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
use OpenEMR\Modules\Sentinel\Upgrade\ManifestException;
use OpenEMR\Modules\Sentinel\Workflow\Finding;
use OpenEMR\Modules\Sentinel\Workflow\FindingRepository;

/**
 * @phpstan-type ReportRow array{f: Finding, onc: OncFindingData, tests: list<TestResult>, retest_done: bool}
 * @phpstan-type ReportData array{rows: list<ReportRow>, by_criterion: array<string, list<ReportRow>>, retests: list<ReportRow>, sed: list<ReportRow>, dsi: array{rules: list<string>, apps: list<string>}, qms: array{approvals: int, events: int, tests: int}, drift: ?array{modified: list<string>, missing: list<string>, added: list<string>}, has_manifest: bool, manifest_invalid: bool, manifest_unsigned: bool, manifest_signed_by: string, chpl: string, certified_version: string}
 */
final readonly class OncReport
{
    public function __construct(
        private FindingRepository $findings,
        private TestResultRepository $results,
        private UsOncMode $mode,
    ) {
    }

    /**
     * One row per US ONC finding created in the period, with its ONC data and re-tests.
     *
     * @return list<ReportRow>
     */
    public function rows(string $from, string $to): array
    {
        $rows = [];
        foreach ($this->findings->createdBetween($from, $to) as $finding) {
            if ($finding->mode !== ModeId::UsOnc) {
                continue;
            }
            $onc = OncFindingData::fromArray($finding->modeData);
            $tests = $this->results->forFinding($finding->id);
            $rows[] = [
                'f' => $finding,
                'onc' => $onc,
                'tests' => $tests,
                'retest_done' => UsOncPolicy::retestGap($onc, $tests) === null,
            ];
        }
        return $rows;
    }

    /**
     * Finding rows grouped by criterion, criteria in natural order.
     *
     * @param list<ReportRow> $rows
     * @return array<string, list<ReportRow>>
     */
    public static function byCriterion(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            foreach ($row['onc']->criteria === [] ? ['(unmapped)'] : $row['onc']->criteria as $criterion) {
                $out[$criterion][] = $row;
            }
        }
        uksort($out, strnatcmp(...));
        return $out;
    }

    /**
     * Everything the report template needs.
     *
     * @return ReportData
     */
    public function build(string $from, string $to): array
    {
        $rows = $this->rows($from, $to);
        $manifestInvalid = false;
        try {
            $manifest = $this->mode->manifest();
        } catch (ManifestException) {
            // Unreadable, or its checksum or signature does not match: the build cannot be compared.
            $manifest = null;
            $manifestInvalid = true;
        }
        $manifestUnsigned = $manifest !== null && $manifest->signedBy === null;
        if ($manifestUnsigned) {
            // Anyone can build an unsigned manifest from a modified copy, so it proves nothing.
            $manifest = null;
        }
        return [
            'rows' => $rows,
            'by_criterion' => self::byCriterion($rows),
            'retests' => array_values(array_filter($rows, static fn (array $r): bool => $r['onc']->impact?->needsRetest() === true)),
            'sed' => array_values(array_filter($rows, static fn (array $r): bool => $r['onc']->sedReview)),
            'dsi' => $this->mode->dsiGaps(),
            'qms' => $this->mode->qmsCounts(),
            'drift' => $manifest === null ? null : $this->mode->drift($manifest),
            'has_manifest' => $manifest !== null,
            'manifest_invalid' => $manifestInvalid,
            'manifest_unsigned' => $manifestUnsigned,
            'manifest_signed_by' => $manifest->signedBy ?? '',
            'chpl' => CriteriaMap::CHPL_LISTING,
            'certified_version' => CriteriaMap::CERTIFIED_VERSION,
        ];
    }

    /**
     * The criteria change log as CSV, one line per finding and criterion.
     *
     * @param list<ReportRow> $rows
     */
    public static function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Could not open a temporary stream for the CSV export');
        }
        fputcsv($handle, ['Criterion', 'Finding', 'Title', 'Detected', 'State', 'Certification impact', 'SED review', 'SED evidence to update', 'Re-tests', 'Re-test complete', 'RWT year'], escape: '');
        foreach (self::byCriterion($rows) as $criterion => $group) {
            foreach ($group as $row) {
                $tests = implode('; ', array_map(
                    static fn (TestResult $t): string => $t->criterion . ' ' . $t->tool->value . ' ' . $t->outcome->value . ' ' . $t->runAt,
                    $row['tests'],
                ));
                fputcsv($handle, [
                    $criterion,
                    'SEN-' . $row['f']->id,
                    self::safe($row['f']->title),
                    $row['f']->createdAt,
                    $row['f']->state->label(),
                    $row['onc']->impact?->label() ?? '',
                    $row['onc']->sedReview ? 'Yes' : 'No',
                    match ($row['onc']->sedImpact) {
                        true => 'Yes: ' . self::safe($row['onc']->sedNote),
                        false => 'No',
                        null => '',
                    },
                    $tests,
                    match (true) {
                        $row['onc']->impact === null => 'Awaiting assessment',
                        $row['onc']->impact->needsRetest() => $row['retest_done'] ? 'Yes' : 'No',
                        default => 'Not needed',
                    },
                    (string) $row['onc']->rwtYear,
                ], escape: '');
            }
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return $csv === false ? '' : $csv;
    }

    /**
     * Stop spreadsheet programs treating a cell as a formula.
     */
    private static function safe(string $value): string
    {
        return in_array(substr($value, 0, 1), ['=', '+', '-', '@'], true) ? "'" . $value : $value;
    }
}
