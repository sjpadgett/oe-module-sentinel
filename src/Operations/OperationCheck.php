<?php

/**
 * An operational condition Sentinel can measure. Rule packs name these and set the limits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Operations;

enum OperationCheck: string
{
    case CriticalResults = 'critical_results_unreviewed';
    case AbnormalResults = 'abnormal_results_unreviewed';
    case OrdersWithoutResults = 'orders_without_results';
    case LabFilesWaiting = 'lab_files_waiting';
    case DirectUndelivered = 'direct_messages_undelivered';
    case ImportsUnreviewed = 'imported_documents_unreviewed';
    case PatientSubmissions = 'patient_submissions_waiting';
    case EmailFailed = 'email_failed';
    case ReferralsUnanswered = 'referrals_without_reply';
    case DuplicatePatients = 'duplicate_patients';
    case ServicesOverdue = 'background_services_overdue';

    public function label(): string
    {
        return match ($this) {
            self::CriticalResults => 'Lab reports with a panic value, not reviewed',
            self::AbnormalResults => 'Lab reports with an abnormal value, not reviewed',
            self::OrdersWithoutResults => 'Lab orders sent, with no result',
            self::LabFilesWaiting => 'Lab result files not imported or not matched',
            self::DirectUndelivered => 'Direct messages failed or not confirmed',
            self::ImportsUnreviewed => 'Imported care summaries waiting for approval',
            self::PatientSubmissions => 'Patient submissions waiting for review',
            self::EmailFailed => 'Emails failed or not sent',
            self::ReferralsUnanswered => 'Referrals with no reply',
            self::DuplicatePatients => 'Likely duplicate patients',
            self::ServicesOverdue => 'Background services not running',
        };
    }

    /**
     * Where in OpenEMR staff can see and work on the individual records, which Sentinel never shows.
     */
    public function where(): string
    {
        return match ($this) {
            self::CriticalResults, self::AbnormalResults, self::OrdersWithoutResults, self::LabFilesWaiting => 'Procedures > Electronic Reports',
            self::DirectUndelivered => 'Reports > Services > Direct Message Log',
            self::ImportsUnreviewed => 'Care Coordination module',
            self::PatientSubmissions => 'Miscellaneous > Portal Dashboard',
            self::EmailFailed => 'Mail settings in Admin > Config, and the email_queue table',
            self::ReferralsUnanswered => 'Reports > Clients > Referrals',
            self::DuplicatePatients => 'Admin > Patients > Manage Duplicates',
            self::ServicesOverdue => 'Reports > Services > Background Services',
        };
    }
}
