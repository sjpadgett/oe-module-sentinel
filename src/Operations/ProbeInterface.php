<?php

/**
 * Measures operational conditions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Operations;

interface ProbeInterface
{
    /**
     * @throws OperationUnavailableException when the condition cannot be measured
     */
    public function measure(OperationCheck $check, OperationLimits $limits): Measurement;
}
