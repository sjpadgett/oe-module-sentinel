<?php

/**
 * A readiness check defined by an evaluation callback.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\Readiness;

final readonly class ReadinessCheck
{
    /**
     * @param \Closure(): CheckResult $evaluate for Attest checks, supplies extra detail shown beside the attestation
     */
    public function __construct(
        public string $id,
        public string $area,
        public string $title,
        public string $evaluatedBy,
        public CheckMethod $method,
        private \Closure $evaluate,
    ) {
    }

    public function evaluate(): CheckResult
    {
        return ($this->evaluate)();
    }
}
