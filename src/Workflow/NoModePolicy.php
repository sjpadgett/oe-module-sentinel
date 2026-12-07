<?php

/**
 * Policy for modes that add nothing to the shared workflow (Base, UK & EU).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Workflow;

use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\State\Change;

final class NoModePolicy implements ModePolicy
{
    public function annotate(Rule $rule, Change $change, \DateTimeImmutable $now): array
    {
        return [];
    }

    public function fieldNames(): array
    {
        return [];
    }

    public function check(Finding $finding, TransitionRequest $request, ?int $changeActorUserId): array
    {
        return [];
    }

    public function apply(Finding $finding, TransitionRequest $request): array
    {
        return $finding->modeData;
    }
}
