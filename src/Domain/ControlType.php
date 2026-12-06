<?php

/**
 * Types of risk control recorded against a finding.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Domain;

enum ControlType: string
{
    case Design = 'design';
    case Configuration = 'configuration';
    case Training = 'training';
    case Procedure = 'procedure';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
