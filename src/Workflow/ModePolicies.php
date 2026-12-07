<?php

/**
 * Looks up the workflow policy for a finding's mode.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Workflow;

use OpenEMR\Modules\Sentinel\Domain\ModeId;

final readonly class ModePolicies
{
    /**
     * @param array<string, ModePolicy> $byMode keyed by ModeId value; missing modes use NoModePolicy
     */
    public function __construct(private array $byMode = [])
    {
    }

    public function for(ModeId $mode): ModePolicy
    {
        return $this->byMode[$mode->value] ?? new NoModePolicy();
    }
}
