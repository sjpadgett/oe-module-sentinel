<?php

/**
 * Reports Sentinel can sign, one for each mode that has one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Reports;

use OpenEMR\Modules\Sentinel\Domain\ModeId;

enum ReportKind: string
{
    case SafetyChange = 'safety_change';
    case OncChange = 'onc_change';

    /**
     * The report that covers a mode.
     */
    public static function forMode(ModeId $mode): self
    {
        return match ($mode) {
            ModeId::UsOnc => self::OncChange,
            ModeId::Base, ModeId::UkEu => self::SafetyChange,
        };
    }

    /**
     * The mode whose findings and rule packs the report covers.
     */
    public function mode(): ModeId
    {
        return match ($this) {
            self::SafetyChange => ModeId::UkEu,
            self::OncChange => ModeId::UsOnc,
        };
    }

    /**
     * Name of the report in a sentence.
     */
    public function label(): string
    {
        return match ($this) {
            self::SafetyChange => 'safety change report',
            self::OncChange => 'certified-criteria change report',
        };
    }

    /**
     * What makes a change matter to the report.
     */
    public function relevance(): string
    {
        return match ($this) {
            self::SafetyChange => 'clinically relevant',
            self::OncChange => 'certification-relevant',
        };
    }
}
