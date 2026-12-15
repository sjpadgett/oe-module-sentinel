<?php

/**
 * Measures operational conditions from OpenEMR's own tables and local lab folders.
 * Reads totals and dates only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Operations;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Modules\Sentinel\Domain\ScanTrigger;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;
use OpenEMR\Modules\Sentinel\Scan\ScanRunner;
use Psr\Clock\ClockInterface;

final readonly class DatabaseProbe implements ProbeInterface
{
    /** Scores above this are near-certain duplicates (DuplicatePatientService::HIGHLIGHT_THRESHOLD). */
    private const DUPLICATE_SCORE = 17;

    /** Days back an unlimited window starts. */
    private const ALL_DAYS = 365 * 200;

    public function __construct(private ClockInterface $clock)
    {
    }

    public function measure(OperationCheck $check, OperationLimits $limits): Measurement
    {
        try {
            return match ($check) {
                OperationCheck::CriticalResults => $this->results($limits, true),
                OperationCheck::AbnormalResults => $this->results($limits, false),
                OperationCheck::OrdersWithoutResults => $this->orders($limits),
                OperationCheck::LabFilesWaiting => $this->labFiles($limits),
                OperationCheck::DirectUndelivered => $this->direct($limits),
                OperationCheck::ImportsUnreviewed => $this->imports($limits),
                OperationCheck::PatientSubmissions => $this->submissions($limits),
                OperationCheck::EmailFailed => $this->email($limits),
                OperationCheck::ReferralsUnanswered => $this->referrals($limits),
                OperationCheck::DuplicatePatients => $this->duplicates(),
                OperationCheck::ServicesOverdue => $this->services($limits),
            };
        } catch (SqlQueryException $e) {
            throw new OperationUnavailableException('An operational check could not read the database', 0, $e);
        }
    }

    /**
     * Reports with a flagged result nobody has marked reviewed.
     *
     * Any flag other than "no" counts as abnormal, since labs send their own
     * values and OpenEMR keeps those it does not know.
     */
    private function results(OperationLimits $limits, bool $critical): Measurement
    {
        if (!$this->any('SELECT 1 AS `n` FROM `procedure_report` LIMIT 1')) {
            return Measurement::notUsed('No lab reports are recorded.');
        }
        $flags = $critical
            ? "LOWER(TRIM(r.`abnormal`)) IN ('vhigh', 'vlow', 'hh', 'll', 'aa')"
            : "LOWER(TRIM(r.`abnormal`)) NOT IN ('', 'no', 'n')";
        $when = 'COALESCE(pr.`date_report`, pr.`date_collected`, o.`date_ordered`)';
        return $this->count(
            "SELECT COUNT(DISTINCT pr.`procedure_report_id`) AS `n`, MIN($when) AS `oldest`"
            . ' FROM `procedure_report` AS pr'
            . ' JOIN `procedure_result` AS r ON r.`procedure_report_id` = pr.`procedure_report_id`'
            . ' LEFT JOIN `procedure_order` AS o ON o.`procedure_order_id` = pr.`procedure_order_id`'
            . " WHERE pr.`review_status` <> 'reviewed' AND COALESCE(o.`activity`, 1) = 1"
            . " AND r.`result_status` NOT IN ('cancel', 'error') AND $flags"
            . " AND ($when IS NULL OR (" . self::between($when) . '))',
            self::window($limits),
            'By the date on the report. A report with no date is counted.',
        );
    }

    private function orders(OperationLimits $limits): Measurement
    {
        if (!$this->any('SELECT 1 AS `n` FROM `procedure_order` WHERE `date_transmitted` IS NOT NULL LIMIT 1')) {
            return Measurement::notUsed('No order has been sent to a lab electronically.');
        }
        return $this->count(
            'SELECT COUNT(*) AS `n`, MIN(o.`date_transmitted`) AS `oldest` FROM `procedure_order` AS o'
            . " WHERE o.`activity` = 1 AND o.`order_status` NOT IN ('canceled', 'cancelled', 'complete', 'completed')"
            . ' AND ' . self::between('o.`date_transmitted`')
            . ' AND NOT EXISTS (SELECT 1 FROM `procedure_report` AS pr WHERE pr.`procedure_order_id` = o.`procedure_order_id`)',
            self::window($limits),
            'Orders sent electronically only.',
        );
    }

    /**
     * Files left in a lab's local results folder.
     *
     * OpenEMR deletes a file once it has imported it, and leaves it when it
     * has an error or the patient cannot be matched. Labs that use SFTP or a
     * web service keep their files elsewhere, where Sentinel cannot look.
     */
    private function labFiles(OperationLimits $limits): Measurement
    {
        $labs = RowValue::rows(QueryUtils::fetchRecords("SELECT `results_path` FROM `procedure_providers` WHERE `protocol` = 'FS' AND `active` = 1", [], true));
        if ($labs === []) {
            return Measurement::notUsed('No active lab delivers results to a local folder. Files waiting at other labs cannot be seen from here.');
        }
        $paths = [];
        foreach ($labs as $lab) {
            $path = rtrim(RowValue::get($lab, 'results_path') ?? '', '/\\');
            if ($path === '' || !is_dir($path) || !is_readable($path)) {
                throw new OperationUnavailableException('The results folder of a lab cannot be read');
            }
            $paths[] = $path;
        }
        $now = $this->clock->now()->getTimestamp();
        $times = [];
        foreach (array_unique($paths) as $path) {
            foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || str_starts_with($file->getFilename(), '.')) {
                    continue;
                }
                $age = $now - $file->getMTime();
                if ($age >= $limits->olderThanHours * 3600 && ($limits->withinDays === 0 || $age <= $limits->withinDays * 86400)) {
                    $times[] = $file->getMTime();
                }
            }
        }
        return Measurement::counted(count($times), $times === [] ? null : date('Y-m-d H:i:s', min($times)), 'Labs that deliver to a local folder only.');
    }

    /**
     * Sent Direct messages that failed, or that the recipient's system never confirmed.
     */
    private function direct(OperationLimits $limits): Measurement
    {
        if (!$this->any("SELECT 1 AS `n` FROM `direct_message_log` WHERE `msg_type` = 'S' LIMIT 1")) {
            return Measurement::notUsed('No Direct message has been sent.');
        }
        return $this->count(
            'SELECT COUNT(*) AS `n`, MIN(`create_ts`) AS `oldest` FROM `direct_message_log`'
            . " WHERE `msg_type` = 'S' AND `create_ts` >= NOW() - INTERVAL ? DAY"
            . " AND (`status` = 'F' OR (`status` IN ('Q', 'S') AND `create_ts` <= NOW() - INTERVAL ? HOUR))",
            self::window($limits),
            'Failures count at once; unconfirmed messages after the waiting time.',
        );
    }

    /**
     * Care summaries (C-CDA type 12, CCD type 13) in the Care Coordination approval list.
     */
    private function imports(OperationLimits $limits): Measurement
    {
        if (!$this->any('SELECT 1 AS `n` FROM `audit_master` WHERE `type` IN (12, 13) LIMIT 1')) {
            return Measurement::notUsed('No care summary has been imported.');
        }
        return $this->count(
            'SELECT COUNT(DISTINCT d.`id`) AS `n`, MIN(am.`created_time`) AS `oldest` FROM `documents` AS d'
            . ' JOIN `audit_master` AS am ON am.`id` = d.`audit_master_id`'
            . ' WHERE d.`audit_master_approval_status` = 1 AND d.`deleted` = 0 AND am.`approval_status` = 1 AND am.`type` IN (12, 13)'
            . ' AND ' . self::between('am.`created_time`'),
            self::window($limits),
        );
    }

    /**
     * Information patients sent for review, not payments. OpenEMR versions
     * before patient_review_request keep it in onsite_portal_activity.
     */
    private function submissions(OperationLimits $limits): Measurement
    {
        if ($this->hasTable('patient_review_request')) {
            [$table, $date, $where] = ['patient_review_request', '`created_at`', "`status` IN ('pending', 'approved') AND `type` NOT IN ('payment', 'invoice')"];
        } else {
            [$table, $date, $where] = ['onsite_portal_activity', '`date`', "`status` = 'waiting' AND `activity` NOT IN ('payment', 'invoice')"];
        }
        if (!$this->any("SELECT 1 AS `n` FROM `$table` LIMIT 1")) {
            return Measurement::notUsed('No patient has submitted anything for review.');
        }
        return $this->count(
            "SELECT COUNT(*) AS `n`, MIN($date) AS `oldest` FROM `$table` WHERE $where AND " . self::between($date),
            self::window($limits),
        );
    }

    private function email(OperationLimits $limits): Measurement
    {
        if (!$this->any('SELECT 1 AS `n` FROM `email_queue` LIMIT 1')) {
            return Measurement::notUsed('No email has been queued.');
        }
        return $this->count(
            'SELECT COUNT(*) AS `n`, MIN(`datetime_queued`) AS `oldest` FROM `email_queue`'
            . ' WHERE (`error` = 1 OR `sent` = 0) AND ' . self::between('`datetime_queued`'),
            self::window($limits),
        );
    }

    /**
     * Referrals with a date and no reply date. A completed referral task fills in the reply date too.
     */
    private function referrals(OperationLimits $limits): Measurement
    {
        if (!$this->any("SELECT 1 AS `n` FROM `transactions` WHERE `title` = 'LBTref' LIMIT 1")) {
            return Measurement::notUsed('No referral is recorded.');
        }
        $date = "STR_TO_DATE(LEFT(d.`field_value`, 10), '%Y-%m-%d')";
        return $this->count(
            "SELECT COUNT(*) AS `n`, MIN($date) AS `oldest` FROM `transactions` AS t"
            . " JOIN `lbt_data` AS d ON d.`form_id` = t.`id` AND d.`field_id` = 'refer_date'"
            . " LEFT JOIN `lbt_data` AS reply ON reply.`form_id` = t.`id` AND reply.`field_id` = 'reply_date'"
            . " WHERE t.`title` = 'LBTref' AND TRIM(COALESCE(reply.`field_value`, '')) = '' AND " . self::between($date),
            self::window($limits),
        );
    }

    private function duplicates(): Measurement
    {
        if (!$this->any('SELECT 1 AS `n` FROM `patient_data` WHERE `dupscore` <> -9 LIMIT 1')) {
            return Measurement::notUsed('Duplicate scores have not been calculated. Open Manage Duplicates to calculate them.');
        }
        return $this->count(
            'SELECT COUNT(*) AS `n`, NULL AS `oldest` FROM `patient_data` WHERE `dupscore` > ?',
            [self::DUPLICATE_SCORE],
            'Patients scored as near-certain duplicates and not marked unique.',
        );
    }

    /**
     * Services that were already due at the previous scheduled scan and still
     * have not run. On a site whose services only run while someone is signed
     * in, every service is overdue in the morning, so time alone proves nothing.
     */
    private function services(OperationLimits $limits): Measurement
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            "SELECT `started_at` FROM `mod_sentinel_scan` WHERE `trigger_kind` = ? AND `status` = 'complete' ORDER BY `id` DESC LIMIT 1",
            [ScanTrigger::Scheduled->value],
            true,
        ));
        $last = $rows === [] ? false : strtotime(RowValue::get($rows[0], 'started_at') ?? '');
        if ($last === false) {
            throw new OperationUnavailableException('No scheduled scan has completed yet, so there is nothing to compare the services with');
        }
        $minutes = max(0, intdiv($this->clock->now()->getTimestamp() - $last, 60)) + $limits->olderThanHours * 60;
        $late = RowValue::rows(QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                `name`,
                `next_run`
            FROM `background_services`
            WHERE
                `active` = 1
                AND `execute_interval` > 0
                AND (
                    (`name` <> ? AND `next_run` < NOW() - INTERVAL ? MINUTE)
                    OR (`name` = ? AND `next_run` < NOW() - INTERVAL 24 HOUR)
                )
            ORDER BY `next_run`
            SQL,
            [ScanRunner::SERVICE_NAME, $minutes, ScanRunner::SERVICE_NAME],
            true,
        ));
        $names = array_map(static fn (array $row): string => RowValue::get($row, 'name') ?? '', $late);
        return Measurement::counted(
            count($late),
            $late === [] ? null : RowValue::get($late[0], 'next_run'),
            $names === [] ? 'A service that runs but fails each time is not seen here.' : implode(', ', $names),
        );
    }

    /**
     * @param list<string|int> $binds
     */
    private function count(string $sql, array $binds, string $detail = ''): Measurement
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords($sql, $binds, true));
        $n = $rows === [] ? null : RowValue::get($rows[0], 'n');
        if ($n === null || !ctype_digit($n)) {
            throw new OperationUnavailableException('An operational check returned no count');
        }
        return Measurement::counted((int) $n, RowValue::get($rows[0], 'oldest'), $detail);
    }

    private function any(string $sql): bool
    {
        return QueryUtils::fetchRecords($sql, [], true) !== [];
    }

    private function hasTable(string $table): bool
    {
        return QueryUtils::fetchRecords('SELECT 1 AS `n` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?', [$table], true) !== [];
    }

    /**
     * Condition for a date inside the window and past the waiting time; takes the values of window().
     * It uses the database clock, as OpenEMR does when it writes most of these dates.
     */
    private static function between(string $date): string
    {
        return "$date >= NOW() - INTERVAL ? DAY AND $date <= NOW() - INTERVAL ? HOUR";
    }

    /**
     * @return array{int, int} days back the window starts, and hours an item must have waited
     */
    private static function window(OperationLimits $limits): array
    {
        return [$limits->withinDays === 0 ? self::ALL_DAYS : $limits->withinDays, $limits->olderThanHours];
    }
}
