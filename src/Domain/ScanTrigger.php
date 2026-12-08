<?php

/**
 * What caused a scan to run.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Domain;

enum ScanTrigger: string
{
    case Scheduled = 'scheduled';
    case Manual = 'manual';
    case PreUpgrade = 'pre_upgrade';
    case PostUpgrade = 'post_upgrade';
    case CodeImport = 'code_import';
    case Impact = 'impact';
    case Save = 'save';

    /**
     * Attribution given to changes found by a scan of this kind when nothing better is known.
     */
    public function defaultAttribution(): string
    {
        return match ($this) {
            self::PreUpgrade, self::PostUpgrade => 'upgrade',
            self::CodeImport => 'import',
            self::Impact => 'predicted',
            self::Save => 'unknown',
            self::Scheduled, self::Manual => 'unknown',
        };
    }

    /**
     * Whether a scan of this kind reads every watched scope. A save scan reads
     * only what was saved, and an impact run reads nothing from the site, so
     * neither marks where the next scan's audit-log window starts, and neither
     * is shown as the last scan.
     */
    public function isFull(): bool
    {
        return match ($this) {
            self::Impact, self::Save => false,
            self::Scheduled, self::Manual, self::PreUpgrade, self::PostUpgrade, self::CodeImport => true,
        };
    }

    /**
     * @return list<string> values of the triggers that are not full scans
     */
    public static function partialValues(): array
    {
        return array_values(array_map(
            static fn (self $t): string => $t->value,
            array_filter(self::cases(), static fn (self $t): bool => !$t->isFull()),
        ));
    }
}
