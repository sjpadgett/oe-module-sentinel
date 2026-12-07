<?php

/**
 * What a mode adds to the shared review workflow: extra fields on a finding
 * and extra conditions on its transitions.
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

interface ModePolicy
{
    /**
     * Mode data for a new finding.
     *
     * @return array<string, mixed>
     */
    public function annotate(Rule $rule, Change $change, \DateTimeImmutable $now): array;

    /**
     * Names of the extra form fields the mode reads on a transition.
     *
     * @return list<string>
     */
    public function fieldNames(): array;

    /**
     * Problems that block the transition, on top of the shared workflow rules.
     *
     * @return list<string>
     */
    public function check(Finding $finding, TransitionRequest $request, ?int $changeActorUserId): array;

    /**
     * The finding's mode data after the transition.
     *
     * @return array<string, mixed>
     */
    public function apply(Finding $finding, TransitionRequest $request): array;
}
