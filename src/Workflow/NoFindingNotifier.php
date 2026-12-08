<?php

/**
 * Notifies no one: findings are only shown on Sentinel's own screens.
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

final readonly class NoFindingNotifier implements FindingNotifier
{
    public function raised(int $findingId, string $title, Severity $suggestedSeverity, ?string $dueAt): ?string
    {
        return null;
    }

    public function closed(int $findingId): bool
    {
        return false;
    }
}
