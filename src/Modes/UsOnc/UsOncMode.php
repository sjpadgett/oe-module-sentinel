<?php

/**
 * US ONC assurance mode: change control for 45 CFR 170.315 certified
 * criteria, (g)(3) safety-enhanced design, (b)(11) decision support
 * interventions, Real World Testing and the SAFER Guides.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UsOnc;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\Sentinel\Domain\FindingState;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Modes\ModeInterface;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckMethod;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckResult;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckStatus;
use OpenEMR\Modules\Sentinel\Modes\Readiness\ReadinessCheck;
use OpenEMR\Modules\Sentinel\Operations\OperationHealth;
use OpenEMR\Modules\Sentinel\Reports\ReportCurrency;
use OpenEMR\Modules\Sentinel\Scan\ScanHealth;
use OpenEMR\Modules\Sentinel\Scan\Scanner\CodeScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestStore;
use OpenEMR\Modules\Sentinel\Upgrade\ReleaseManifest;
use OpenEMR\Modules\Sentinel\Workflow\Finding;
use OpenEMR\Modules\Sentinel\Workflow\FindingRepository;
use Psr\Clock\ClockInterface;

final readonly class UsOncMode implements ModeInterface
{
    /** Terminologies the certified criteria depend on, as named in standardized_tables_track. */
    public const TERMINOLOGIES = ['RXNORM' => 'RxNorm', 'SNOMED' => 'SNOMED CT', 'ICD10' => 'ICD-10-CM/PCS'];

    /** The 2025 SAFER Guides (eight guides; System Configuration and System Interfaces became System Management). */
    public const SAFER_GUIDES = [
        'SAFER-HPP' => 'High Priority Practices',
        'SAFER-ORG' => 'Organizational Responsibilities',
        'SAFER-CONT' => 'Contingency Planning',
        'SAFER-SYS' => 'System Management',
        'SAFER-PTID' => 'Patient Identification',
        'SAFER-CPOE' => 'Computerized Provider Order Entry with Decision Support',
        'SAFER-TEST' => 'Test Results Reporting and Follow-Up',
        'SAFER-COMM' => 'Clinician Communication',
    ];

    public function __construct(
        private SettingsRepository $settings,
        private OEGlobalsBag $globals,
        private ClockInterface $clock,
        private string $openemrVersion,
        private ManifestStore $manifests,
        private CriteriaMap $map,
        private TestResultRepository $results,
        private ReportCurrency $currency,
        private ScanHealth $health,
        private OperationHealth $operations,
    ) {
    }

    public function id(): ModeId
    {
        return ModeId::UsOnc;
    }

    public function standards(): string
    {
        return '45 CFR 170.315 certified criteria (OpenEMR ' . CriteriaMap::CERTIFIED_VERSION . ', CHPL listing ' . CriteriaMap::CHPL_LISTING . '), (g)(3) SED, (g)(4) QMS, (b)(11) DSI, Real World Testing (170.405), SAFER Guides';
    }

    public function readinessChecks(): array
    {
        $checks = [
            new ReadinessCheck('ONC-01', 'Certified build', 'Installed core files match the certified release', 'File fingerprints against the release manifest', CheckMethod::Auto, $this->certifiedBuild(...)),
            new ReadinessCheck('ONC-02', 'Change control', 'No open findings rated 4-5, none unassessed or overdue, re-tests complete', 'US ONC findings and their re-test results', CheckMethod::Auto, $this->changeControl(...)),
            new ReadinessCheck('ONC-03', 'Terminology', 'RxNorm, SNOMED CT and ICD-10 releases are current', 'Imported terminology releases, maximum age ' . $this->settings->terminologyMaxAgeMonths() . ' months', CheckMethod::Auto, $this->terminologyCurrency(...)),
            new ReadinessCheck('ONC-04', 'Decision support (b)(11)', 'Active rules and predictive DSI apps have source attributes', 'clinical_rules attributes; dsi_source_attributes of enabled predictive apps', CheckMethod::Auto, $this->dsiAttributes(...)),
            new ReadinessCheck('ONC-05', 'Safety-enhanced design (g)(3)', 'Changes to SED-covered workflows are reviewed', 'US ONC findings flagged for SED review', CheckMethod::Auto, $this->sedReview(...)),
            new ReadinessCheck('ONC-06', 'Privacy & security (d)', 'Audit logging, break-glass and API logging are on', 'Settings enable_auditlog, gbl_force_log_breakglass, api_log_option', CheckMethod::Auto, $this->auditLogging(...)),
            new ReadinessCheck('ONC-07', 'Standardized API (g)(10)', 'Every enabled SMART app has been reviewed', 'Attestation, with enabled app and write-scope counts', CheckMethod::Attest, $this->smartApps(...)),
            new ReadinessCheck('ONC-08', 'Real World Testing', 'This year\'s RWT plan is submitted and results are being collected', 'Attestation, with this year\'s criterion changes and re-tests', CheckMethod::Attest, $this->realWorldTesting(...)),
            new ReadinessCheck('ONC-09', 'Quality management (g)(4)', 'Rule pack approvals and review history exist as QMS evidence', 'Sentinel approvals, finding history and re-test records', CheckMethod::Auto, $this->qmsEvidence(...)),
            new ReadinessCheck('ONC-10', 'Change control', 'A signed certified-criteria change report covers the installed system as it is now', 'Signed Sentinel reports, and the changes recorded since', CheckMethod::Auto, fn (): CheckResult => $this->currency->check(ModeId::UsOnc)),
            new ReadinessCheck('ONC-11', 'Change control', 'Scans are running and every rule pack is approved', 'Scan history and rule pack approvals', CheckMethod::Auto, fn (): CheckResult => $this->health->check(ModeId::UsOnc)),
            new ReadinessCheck('ONC-12', 'Operational safety', 'Operational checks are within their approved limits', 'Surveillance results of the last full scan', CheckMethod::Auto, fn (): CheckResult => $this->operations->check(ModeId::UsOnc)),
        ];
        foreach (self::SAFER_GUIDES as $id => $guide) {
            $checks[] = new ReadinessCheck($id, 'SAFER Guides (2025)', 'Annual self-assessment: ' . $guide, 'Attestation by the person who led the assessment', CheckMethod::Attest, static fn (): CheckResult => new CheckResult(CheckStatus::NotChecked, ''));
        }
        return $checks;
    }

    /**
     * The release manifest for the installed version, if one has been provided.
     * Its signedBy is set only when a trusted key signed it.
     *
     * @throws \OpenEMR\Modules\Sentinel\Upgrade\ManifestException when it cannot be read, or its checksum or signature is wrong
     */
    public function manifest(): ?ReleaseManifest
    {
        return $this->manifests->load($this->openemrVersion);
    }

    /**
     * Compare the last scanned file fingerprints with the release manifest.
     *
     * @return ?array{modified: list<string>, missing: list<string>, added: list<string>}
     */
    public function drift(ReleaseManifest $manifest): ?array
    {
        $installed = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT `item_key`, `content_hash` FROM `mod_sentinel_state` WHERE `scope` = ?', [CodeScanner::SCOPE])) as $row) {
            $installed[RowValue::get($row, 'item_key') ?? ''] = RowValue::get($row, 'content_hash') ?? '';
        }
        return $installed === [] ? null : $manifest->compare($installed);
    }

    private function certifiedBuild(): CheckResult
    {
        $versionNote = str_starts_with($this->openemrVersion, CriteriaMap::CERTIFIED_VERSION)
            ? ''
            : sprintf(' Installed OpenEMR %s; the certified listing is for %s.', $this->openemrVersion, CriteriaMap::CERTIFIED_VERSION);
        $manifest = $this->manifest();
        if ($manifest === null) {
            return new CheckResult(CheckStatus::NotChecked, sprintf(
                'No release manifest for OpenEMR %s. Add the signed %s from the Sentinel release under Upgrades.%s',
                $this->openemrVersion,
                ReleaseManifest::fileName($this->openemrVersion),
                $versionNote,
            ));
        }
        if ($manifest->signedBy === null) {
            return new CheckResult(CheckStatus::NotChecked, sprintf(
                'The release manifest for OpenEMR %s is not signed by a key this site trusts, so it cannot show the build is unmodified. Use the signed manifest from the Sentinel release.%s',
                $this->openemrVersion,
                $versionNote,
            ));
        }
        $diff = $this->drift($manifest);
        if ($diff === null) {
            return new CheckResult(CheckStatus::NotChecked, 'Run a scan first, so Sentinel has the installed file fingerprints.' . $versionNote);
        }
        $changed = [...$diff['modified'], ...$diff['missing'], ...$diff['added']];
        if ($changed === []) {
            $detail = sprintf('All %d files match the release manifest signed by "%s".', count($manifest->files), $manifest->signedBy) . $versionNote;
            return $versionNote === '' ? $this->health->metIfCurrent(ModeId::UsOnc, $detail) : new CheckResult(CheckStatus::Partial, $detail);
        }
        $criteria = [];
        foreach ($changed as $path) {
            foreach ($this->map->criteriaFor($path) as $criterion) {
                $criteria[$criterion] = true;
            }
        }
        return new CheckResult(CheckStatus::Gap, sprintf(
            'Modified build: %d changed, %d missing, %d added file(s). Criteria touched: %s. For example: %s.%s',
            count($diff['modified']),
            count($diff['missing']),
            count($diff['added']),
            $criteria === [] ? 'none mapped' : implode(', ', array_keys($criteria)),
            implode(', ', array_slice($changed, 0, 5)),
            $versionNote,
        ));
    }

    private function changeControl(): CheckResult
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $high = 0;
        $overdue = 0;
        $unassessed = 0;
        $awaitingRetest = 0;
        foreach ($this->openFindings() as $finding) {
            if (($finding->effectiveRisk() ?? 0) >= 4) {
                $high++;
            }
            if ($finding->dueAt !== null && $finding->dueAt < $now) {
                $overdue++;
            }
            if ($finding->state === FindingState::Open) {
                $unassessed++;
            }
            $data = OncFindingData::fromArray($finding->modeData);
            if ($data->impact !== null && $data->impact->needsRetest() && UsOncPolicy::retestGap($data, $this->results->forFinding($finding->id)) !== null) {
                $awaitingRetest++;
            }
        }
        $detail = sprintf('%d open finding(s) rated 4-5; %d not yet assessed; %d overdue; %d awaiting a passing re-test.', $high, $unassessed, $overdue, $awaitingRetest);
        return match (true) {
            $high > 0 => new CheckResult(CheckStatus::Gap, $detail),
            $unassessed > 0 || $overdue > 0 || $awaitingRetest > 0 => new CheckResult(CheckStatus::Partial, $detail),
            default => $this->health->metIfCurrent(ModeId::UsOnc, $detail),
        };
    }

    private function terminologyCurrency(): CheckResult
    {
        $latest = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT `name`, `revision_version`, `revision_date`, `imported_date` FROM `standardized_tables_track` ORDER BY `imported_date`, `id`')) as $row) {
            $latest[strtoupper(RowValue::get($row, 'name') ?? '')] = $row;
        }
        $limit = $this->clock->now()->modify('-' . $this->settings->terminologyMaxAgeMonths() . ' months')->format('Y-m-d');
        $current = [];
        $stale = [];
        $missing = [];
        foreach (self::TERMINOLOGIES as $name => $label) {
            $row = $latest[$name] ?? null;
            if ($row === null) {
                $missing[] = $label;
                continue;
            }
            $date = RowValue::get($row, 'revision_date') ?? RowValue::get($row, 'imported_date') ?? '';
            $text = $label . ' ' . (RowValue::get($row, 'revision_version') ?? '') . ' (' . substr($date, 0, 10) . ')';
            if (substr($date, 0, 10) < $limit) {
                $stale[] = $text;
            } else {
                $current[] = $text;
            }
        }
        $parts = [];
        foreach (['Current' => $current, 'Older than the limit' => $stale, 'Not imported' => $missing] as $heading => $items) {
            if ($items !== []) {
                $parts[] = $heading . ': ' . implode(', ', $items) . '.';
            }
        }
        $detail = implode(' ', $parts) . ' LOINC and CVX ship with OpenEMR database upgrades and are not tracked here.';
        return match (true) {
            $stale === [] && $missing === [] => new CheckResult(CheckStatus::Met, $detail),
            $current !== [] => new CheckResult(CheckStatus::Partial, $detail),
            default => new CheckResult(CheckStatus::Gap, $detail),
        };
    }

    private function dsiAttributes(): CheckResult
    {
        ['rules' => $rules, 'apps' => $apps] = $this->dsiGaps();
        if ($rules === [] && $apps === []) {
            return new CheckResult(CheckStatus::Met, 'Every active rule and enabled predictive DSI app has source attributes.');
        }
        $parts = [];
        if ($rules !== []) {
            $parts[] = sprintf('%d active rule(s) missing developer, funding source, citation, release or web reference (%s).', count($rules), implode(', ', array_slice($rules, 0, 5)));
        }
        if ($apps !== []) {
            $parts[] = sprintf('%d enabled predictive DSI app(s) with no source attributes (%s).', count($apps), implode(', ', array_slice($apps, 0, 5)));
        }
        return new CheckResult(CheckStatus::Gap, implode(' ', $parts));
    }

    /**
     * Active clinical rules missing (b)(11) source attributes, and enabled
     * predictive DSI apps with none recorded.
     *
     * @return array{rules: list<string>, apps: list<string>}
     */
    public function dsiGaps(): array
    {
        $rules = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT `id`
            FROM `clinical_rules`
            WHERE
                `pid` = 0
                AND (`active_alert_flag` = 1 OR `passive_alert_flag` = 1 OR `patient_reminder_flag` = 1)
                AND (
                    COALESCE(`developer`, '') = ''
                    OR COALESCE(`funding_source`, '') = ''
                    OR COALESCE(`bibliographic_citation`, '') = ''
                    OR COALESCE(`release_version`, '') = ''
                    OR COALESCE(`web_reference`, '') = ''
                )
            ORDER BY `id`
            SQL,
            'id',
        );
        $apps = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT c.`client_name`
            FROM `oauth_clients` AS c
            WHERE
                c.`is_enabled` = 1
                AND c.`dsi_type` = 2
                AND NOT EXISTS (
                    SELECT 1
                    FROM `dsi_source_attributes` AS a
                    WHERE a.`client_id` = c.`client_id` AND COALESCE(a.`source_value`, '') <> ''
                )
            ORDER BY c.`client_name`
            SQL,
            'client_name',
        );
        return [
            'rules' => array_values(array_filter($rules, is_string(...))),
            'apps' => array_values(array_filter($apps, is_string(...))),
        ];
    }

    private function sedReview(): CheckResult
    {
        $unassessed = 0;
        $pending = 0;
        foreach ($this->openFindings() as $finding) {
            $data = OncFindingData::fromArray($finding->modeData);
            if (!$data->sedReview) {
                continue;
            }
            if ($finding->state === FindingState::Open) {
                $unassessed++;
            } elseif ($data->sedImpact === true) {
                $pending++;
            }
        }
        $detail = sprintf('%d SED-relevant finding(s) not yet assessed; %d with SED evidence to update.', $unassessed, $pending);
        return $unassessed + $pending === 0
            ? $this->health->metIfCurrent(ModeId::UsOnc, $detail)
            : new CheckResult(CheckStatus::Partial, $detail);
    }

    private function auditLogging(): CheckResult
    {
        $audit = $this->globals->getBoolean('enable_auditlog');
        $breakGlass = $this->globals->getBoolean('gbl_force_log_breakglass');
        $api = $this->globals->getInt('api_log_option') > 0;
        $detail = sprintf('Audit logging %s; break-glass logging %s; API logging %s.', $audit ? 'on' : 'off', $breakGlass ? 'forced' : 'not forced', $api ? 'on' : 'off');
        return match (true) {
            $audit && $breakGlass && $api => new CheckResult(CheckStatus::Met, $detail),
            $audit => new CheckResult(CheckStatus::Partial, $detail),
            default => new CheckResult(CheckStatus::Gap, $detail),
        };
    }

    private function smartApps(): CheckResult
    {
        $enabled = 0;
        $writers = 0;
        $predictive = 0;
        foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT `scope`, `dsi_type` FROM `oauth_clients` WHERE `is_enabled` = 1')) as $row) {
            $enabled++;
            if (self::hasWriteScope(RowValue::get($row, 'scope') ?? '')) {
                $writers++;
            }
            if ((RowValue::get($row, 'dsi_type') ?? '0') === '2') {
                $predictive++;
            }
        }
        return new CheckResult(CheckStatus::NotChecked, sprintf(
            '%d enabled app(s), %d with write scopes, %d predictive DSI. Manual approval of new apps is %s.',
            $enabled,
            $writers,
            $predictive,
            $this->globals->getBoolean('oauth_app_manual_approval') ? 'on' : 'off',
        ));
    }

    /**
     * True when a SMART scope string grants create, update or delete (v1 .write or .*, v2 c/u/d).
     */
    public static function hasWriteScope(string $scopes): bool
    {
        $list = preg_split('/\s+/', trim($scopes));
        if ($list === false) {
            return false;
        }
        foreach ($list as $scope) {
            if (preg_match('#^(patient|user|system)/[A-Za-z*]+\.(write|\*|[cruds]*[cud][cruds]*)(\?.*)?$#', $scope) === 1) {
                return true;
            }
        }
        return false;
    }

    private function realWorldTesting(): CheckResult
    {
        $year = $this->clock->now()->format('Y');
        $changes = 0;
        foreach ($this->findingsSince($year . '-01-01 00:00:00') as $finding) {
            if (OncFindingData::fromArray($finding->modeData)->criteria !== []) {
                $changes++;
            }
        }
        $tests = count($this->results->recordedBetween($year . '-01-01 00:00:00', $year . '-12-31 23:59:59'));
        return new CheckResult(CheckStatus::NotChecked, sprintf('%s: %d finding(s) touched certified criteria; %d re-test(s) recorded.', $year, $changes, $tests));
    }

    /**
     * Record counts that serve as (g)(4) quality management evidence.
     *
     * @return array{approvals: int, events: int, tests: int}
     */
    public function qmsCounts(): array
    {
        return [
            'approvals' => $this->count('SELECT COUNT(*) AS `n` FROM `mod_sentinel_rulepack`'),
            'events' => $this->count('SELECT COUNT(*) AS `n` FROM `mod_sentinel_finding_event`'),
            'tests' => $this->count('SELECT COUNT(*) AS `n` FROM `mod_sentinel_test_result`'),
        ];
    }

    private function qmsEvidence(): CheckResult
    {
        ['approvals' => $approvals, 'events' => $events, 'tests' => $tests] = $this->qmsCounts();
        $detail = sprintf('%d rule pack approval(s), %d finding history event(s), %d re-test record(s).', $approvals, $events, $tests);
        return new CheckResult($approvals > 0 ? CheckStatus::Met : CheckStatus::Gap, $detail);
    }

    /**
     * US ONC findings not yet signed off.
     *
     * @return list<Finding>
     */
    private function openFindings(): array
    {
        return array_map(FindingRepository::hydrate(...), RowValue::rows(QueryUtils::fetchRecords(
            'SELECT * FROM `mod_sentinel_finding` WHERE `mode` = ? AND `state` <> ?',
            [ModeId::UsOnc->value, FindingState::SignedOff->value],
        )));
    }

    /**
     * @return list<Finding>
     */
    private function findingsSince(string $from): array
    {
        return array_map(FindingRepository::hydrate(...), RowValue::rows(QueryUtils::fetchRecords(
            'SELECT * FROM `mod_sentinel_finding` WHERE `mode` = ? AND `created_at` >= ?',
            [ModeId::UsOnc->value, $from],
        )));
    }

    private function count(string $sql): int
    {
        $value = QueryUtils::fetchSingleValue($sql, 'n');
        return is_numeric($value) ? (int) $value : 0;
    }
}
