<?php

/**
 * Tells someone outside Sentinel that a finding needs attention, and when it no longer does.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Workflow;

use OpenEMR\Modules\Sentinel\Domain\Severity;

interface FindingNotifier
{
    /**
     * A finding was raised.
     *
     * @param ?string $dueAt Y-m-d H:i:s review deadline
     * @return ?string an ID for the notice (a task UUID), recorded in the finding history; null when none was made
     */
    public function raised(int $findingId, string $title, Severity $suggestedSeverity, ?string $dueAt): ?string;

    /**
     * A finding was signed off.
     *
     * @return bool whether a notice was closed
     */
    public function closed(int $findingId): bool;
}
