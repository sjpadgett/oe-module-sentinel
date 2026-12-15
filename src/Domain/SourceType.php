<?php

/**
 * Kinds of item a scanner can watch.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Domain;

enum SourceType: string
{
    case File = 'file';
    case ListOption = 'list';
    case GlobalSetting = 'global';
    case Layout = 'layout';
    case ClinicalRule = 'clinical_rule';
    case Terminology = 'terminology';
    case SmartClient = 'smart_client';
    case DsiAttribute = 'dsi_attribute';
    case Module = 'module';
    /** Not something installed: a condition of the running system (see Operations\Surveillance). */
    case Operation = 'operation';

    public function label(): string
    {
        return match ($this) {
            self::File => 'Code file',
            self::ListOption => 'Pick list',
            self::GlobalSetting => 'Setting',
            self::Layout => 'Form layout',
            self::ClinicalRule => 'Clinical rule',
            self::Terminology => 'Terminology',
            self::SmartClient => 'SMART app',
            self::DsiAttribute => 'DSI source attribute',
            self::Module => 'Custom module',
            self::Operation => 'Operational check',
        };
    }
}
