<?php

/**
 * Tools that show a certified criterion still works after a change.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UsOnc;

enum TestTool: string
{
    case Inferno = 'inferno';
    case Cypress = 'cypress';
    case Schematron = 'schematron';
    case Direct = 'direct';
    case EhiExport = 'ehi_export';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Inferno => 'ONC Inferno (g)(10) test kit',
            self::Cypress => 'Cypress (CQM)',
            self::Schematron => 'C-CDA Schematron and reference files',
            self::Direct => 'Direct send and receive test',
            self::EhiExport => 'EHI export run',
            self::Manual => 'Manual test procedure',
        };
    }
}
