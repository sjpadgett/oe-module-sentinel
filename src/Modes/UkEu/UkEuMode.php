<?php

/**
 * UK & EU assurance mode: DCB0129/DCB0160 clinical risk management, DTAC
 * readiness and the EU outlook, following the "OpenEMR: UK & EU Readiness"
 * paper section by section.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UkEu;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\Sentinel\Domain\FindingState;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Modes\ModeInterface;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckMethod;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckResult;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckStatus;
use OpenEMR\Modules\Sentinel\Modes\Readiness\ReadinessCheck;
use OpenEMR\Modules\Sentinel\Reports\ReportCurrency;
use OpenEMR\Modules\Sentinel\Scan\ScanHealth;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use Psr\Clock\ClockInterface;

final readonly class UkEuMode implements ModeInterface
{
    public function __construct(
        private SettingsRepository $settings,
        private OEGlobalsBag $globals,
        private ClockInterface $clock,
        private string $projectDir,
        private ReportCurrency $currency,
        private ScanHealth $health,
    ) {
    }

    public function id(): ModeId
    {
        return ModeId::UkEu;
    }

    public function standards(): string
    {
        return 'DCB0129, DCB0160, DTAC (five areas), UK/EU GDPR, EHDS and International Patient Summary readiness';
    }

    public function readinessChecks(): array
    {
        return [
            new ReadinessCheck('CS-01', 'Clinical safety', 'A Clinical Safety Officer is named, with professional registration', 'Sentinel settings', CheckMethod::Auto, $this->csoNamed(...)),
            new ReadinessCheck('CS-02', 'Clinical safety', 'No open findings rated 4-5, and none overdue', 'Sentinel findings', CheckMethod::Auto, $this->noUnacceptableOpen(...)),
            new ReadinessCheck('CS-03', 'Clinical safety', 'A signed safety change report covers the installed system as it is now', 'Signed Sentinel reports, and the changes recorded since', CheckMethod::Auto, $this->currency->check(...)),
            new ReadinessCheck('CS-04', 'Clinical safety', 'Clinical risk management plan on file', 'Attestation', CheckMethod::Attest, static fn (): CheckResult => new CheckResult(CheckStatus::NotChecked, '')),
            new ReadinessCheck('CS-05', 'Clinical safety', 'Every finding has been assessed', 'Sentinel findings', CheckMethod::Auto, $this->nothingUnassessed(...)),
            new ReadinessCheck('CS-06', 'Clinical safety', 'Scans are running and every rule pack is approved', 'Scan history and rule pack approvals', CheckMethod::Auto, $this->scanningCurrent(...)),
            new ReadinessCheck('DP-01', 'Data protection', 'Audit logging on and break-glass logging forced', 'Settings enable_auditlog, gbl_force_log_breakglass', CheckMethod::Auto, $this->auditLogging(...)),
            new ReadinessCheck('DP-02', 'Data protection', 'DPIA, lawful basis and retention policy recorded', 'Attestation (no OpenEMR feature yet)', CheckMethod::Attest, static fn (): CheckResult => new CheckResult(CheckStatus::NotChecked, '')),
            new ReadinessCheck('SEC-01', 'Technical security', 'Active users are enrolled in multi-factor authentication', 'MFA registrations of active users', CheckMethod::Auto, $this->mfaCoverage(...)),
            new ReadinessCheck('SEC-02', 'Technical security', 'Every enabled SMART app has been reviewed', 'Attestation, with the enabled app count', CheckMethod::Attest, $this->enabledApps(...)),
            new ReadinessCheck('INT-01', 'Interoperability', 'NHS number is captured in demographics', 'Demographics layout fields', CheckMethod::Auto, $this->nhsNumber(...)),
            new ReadinessCheck('INT-02', 'Interoperability', 'SNOMED CT UK edition and dm+d are loaded', 'Imported terminology revisions', CheckMethod::Auto, $this->ukTerminology(...)),
            new ReadinessCheck('INT-03', 'Interoperability', 'Bound pick lists are fully coded', 'Value-set coverage audit', CheckMethod::Depends, static fn (): CheckResult => new CheckResult(CheckStatus::NotChecked, 'Needs value-set bindings (openemr/openemr#15760).')),
            new ReadinessCheck('UX-01', 'Usability & accessibility', 'WCAG 2.2 AA audit and accessibility statement', 'Attestation', CheckMethod::Attest, static fn (): CheckResult => new CheckResult(CheckStatus::NotChecked, '')),
            new ReadinessCheck('EU-01', 'EU (EHDS)', 'International Patient Summary export is available', 'Looks for an IPS document service in this OpenEMR version', CheckMethod::Auto, $this->ipsExport(...)),
        ];
    }

    private function csoNamed(): CheckResult
    {
        $userId = $this->settings->csoUserId();
        if ($userId === null) {
            return new CheckResult(CheckStatus::Gap, 'No Clinical Safety Officer set in Sentinel settings.');
        }
        $rows = RowValue::rows(QueryUtils::fetchRecords('SELECT `fname`, `lname`, `active` FROM `users` WHERE `id` = ?', [$userId]));
        if ($rows === [] || RowValue::get($rows[0], 'active') !== '1') {
            return new CheckResult(CheckStatus::Gap, 'The named Clinical Safety Officer is not an active user.');
        }
        $name = trim((RowValue::get($rows[0], 'fname') ?? '') . ' ' . (RowValue::get($rows[0], 'lname') ?? ''));
        if ($this->settings->csoRegistration() === '') {
            return new CheckResult(CheckStatus::Partial, $name . ' is named, but no professional registration number is recorded.');
        }
        return new CheckResult(CheckStatus::Met, $name . ', registration ' . $this->settings->csoRegistration() . '.');
    }

    private function noUnacceptableOpen(): CheckResult
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $unacceptable = $this->count(
            'SELECT COUNT(*) AS `n` FROM `mod_sentinel_finding` WHERE `state` <> ? AND COALESCE(`risk_residual`, `risk_initial`) >= 4',
            [FindingState::SignedOff->value],
        );
        $overdue = $this->count(
            'SELECT COUNT(*) AS `n` FROM `mod_sentinel_finding` WHERE `state` <> ? AND `due_at` IS NOT NULL AND `due_at` < ?',
            [FindingState::SignedOff->value, $now],
        );
        $detail = sprintf('%d open finding(s) rated 4-5; %d overdue.', $unacceptable, $overdue);
        if ($unacceptable > 0) {
            return new CheckResult(CheckStatus::Gap, $detail);
        }
        return $overdue > 0 ? new CheckResult(CheckStatus::Partial, $detail) : $this->metIfScanning($detail);
    }

    /**
     * A new finding has no rating until someone assesses it, so CS-02 alone cannot show it.
     */
    private function nothingUnassessed(): CheckResult
    {
        $unassessed = 0;
        $serious = 0;
        foreach (RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `suggested_severity`, COUNT(*) AS `n` FROM `mod_sentinel_finding` WHERE `state` = ? GROUP BY `suggested_severity`',
            [FindingState::Open->value],
        )) as $row) {
            $n = (int) (RowValue::get($row, 'n') ?? '0');
            $unassessed += $n;
            if (in_array(RowValue::get($row, 'suggested_severity'), [Severity::Major->value, Severity::Catastrophic->value], true)) {
                $serious += $n;
            }
        }
        $detail = sprintf('%d finding(s) not yet assessed, %d of them with a suggested severity of major or worse.', $unassessed, $serious);
        return match (true) {
            $serious > 0 => new CheckResult(CheckStatus::Gap, $detail),
            $unassessed > 0 => new CheckResult(CheckStatus::Partial, $detail),
            default => $this->metIfScanning($detail),
        };
    }

    private function scanningCurrent(): CheckResult
    {
        $problems = $this->health->problems(ModeId::UkEu);
        return $problems === []
            ? new CheckResult(CheckStatus::Met, sprintf('A full scan completed in the last %d hours and every rule pack is approved.', ScanHealth::MAX_AGE_HOURS))
            : new CheckResult(CheckStatus::Gap, implode(' ', $problems));
    }

    /**
     * No findings means nothing is wrong only while scanning works.
     */
    private function metIfScanning(string $detail): CheckResult
    {
        $problems = $this->health->problems(ModeId::UkEu);
        return $problems === []
            ? new CheckResult(CheckStatus::Met, $detail)
            : new CheckResult(CheckStatus::NotChecked, $detail . ' This cannot be relied on: ' . implode(' ', $problems));
    }

    private function auditLogging(): CheckResult
    {
        $audit = $this->globals->getBoolean('enable_auditlog');
        $breakGlass = $this->globals->getBoolean('gbl_force_log_breakglass');
        $detail = sprintf('Audit logging %s; break-glass logging %s.', $audit ? 'on' : 'off', $breakGlass ? 'forced' : 'not forced');
        return match (true) {
            $audit && $breakGlass => new CheckResult(CheckStatus::Met, $detail),
            $audit || $breakGlass => new CheckResult(CheckStatus::Partial, $detail),
            default => new CheckResult(CheckStatus::Gap, $detail),
        };
    }

    private function mfaCoverage(): CheckResult
    {
        $active = $this->count("SELECT COUNT(*) AS `n` FROM `users` WHERE `active` = 1 AND `username` IS NOT NULL AND `username` <> ''");
        $enrolled = $this->count(
            "SELECT COUNT(DISTINCT u.`id`) AS `n` FROM `users` u JOIN `login_mfa_registrations` m ON m.`user_id` = u.`id` WHERE u.`active` = 1 AND u.`username` IS NOT NULL AND u.`username` <> ''",
        );
        $detail = sprintf('%d of %d active users enrolled.', $enrolled, $active);
        return match (true) {
            $active > 0 && $enrolled >= $active => new CheckResult(CheckStatus::Met, $detail),
            $enrolled > 0 => new CheckResult(CheckStatus::Partial, $detail),
            default => new CheckResult(CheckStatus::Gap, $detail),
        };
    }

    private function enabledApps(): CheckResult
    {
        $enabled = $this->count('SELECT COUNT(*) AS `n` FROM `oauth_clients` WHERE `is_enabled` = 1');
        return new CheckResult(CheckStatus::NotChecked, sprintf('%d SMART/OAuth client(s) currently enabled.', $enabled));
    }

    private function nhsNumber(): CheckResult
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            "SELECT `field_id`, `title`, `uor` FROM `layout_options` WHERE `form_id` = 'DEM' AND (`field_id` LIKE '%nhs%' OR `title` LIKE '%NHS%')",
        ));
        foreach ($rows as $row) {
            if ((RowValue::get($row, 'uor') ?? '0') !== '0') {
                return new CheckResult(CheckStatus::Partial, 'Field "' . (RowValue::get($row, 'field_id') ?? '') . '" is in use. Modulus 11 validation and PDS tracing are not available in OpenEMR.');
            }
        }
        return new CheckResult(CheckStatus::Gap, 'No NHS number field in the demographics layout.');
    }

    private function ukTerminology(): CheckResult
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `name`, `revision_version` FROM `standardized_tables_track` ORDER BY `imported_date` DESC',
        ));
        $installed = [];
        $snomedUk = false;
        $dmd = false;
        foreach ($rows as $row) {
            $name = RowValue::get($row, 'name') ?? '';
            $revision = RowValue::get($row, 'revision_version') ?? '';
            $installed[$name] ??= $name . ' ' . $revision;
            if (stripos($name, 'SNOMED') !== false && stripos($revision, 'UK') !== false) {
                $snomedUk = true;
            }
            if (stripos($name, 'DMD') !== false || stripos($name, 'dm+d') !== false) {
                $dmd = true;
            }
        }
        $detail = 'Installed: ' . ($installed === [] ? 'none' : implode(', ', $installed)) . '.';
        return match (true) {
            $snomedUk && $dmd => new CheckResult(CheckStatus::Met, $detail),
            $snomedUk || $dmd => new CheckResult(CheckStatus::Partial, $detail),
            default => new CheckResult(CheckStatus::Gap, $detail . ' The OpenEMR importer accepts the SNOMED CT International release and US Extension only, and has no dm+d importer.'),
        };
    }

    /**
     * @return list<string>
     */
    private static function globOrEmpty(string $pattern): array
    {
        $found = glob($pattern);
        return $found === false ? [] : $found;
    }

    private function ipsExport(): CheckResult
    {
        $matches = [
            ...(self::globOrEmpty($this->projectDir . '/src/Services/FHIR/*Ips*.php')),
            ...(self::globOrEmpty($this->projectDir . '/src/Services/FHIR/*/*Ips*.php')),
            ...(self::globOrEmpty($this->projectDir . '/src/Services/FHIR/*PatientSummary*.php')),
        ];
        if ($matches === []) {
            return new CheckResult(CheckStatus::Gap, 'No International Patient Summary service found in this OpenEMR version.');
        }
        return new CheckResult(CheckStatus::Partial, 'An IPS-related service exists (' . basename($matches[0]) . '); confirm it produces a conformant IPS document.');
    }

    /**
     * @param list<string|int> $binds
     */
    private function count(string $sql, array $binds = []): int
    {
        $value = QueryUtils::fetchSingleValue($sql, 'n', $binds);
        return is_numeric($value) ? (int) $value : 0;
    }
}
