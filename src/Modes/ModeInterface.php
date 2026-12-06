<?php

/**
 * An assurance mode: what changes mean and what readiness looks like for one regulatory setting.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes;

use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Modes\Readiness\ReadinessCheck;

interface ModeInterface
{
    public function id(): ModeId;

    /**
     * Short description of the standards the mode covers.
     */
    public function standards(): string;

    /**
     * @return list<ReadinessCheck>
     */
    public function readinessChecks(): array;
}
