<?php

/**
 * What a reviewer submitted to move a finding to a new state.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Workflow;

use OpenEMR\Modules\Sentinel\Domain\FindingState;
use OpenEMR\Modules\Sentinel\Domain\Likelihood;
use OpenEMR\Modules\Sentinel\Domain\Severity;

final readonly class TransitionRequest
{
    public const TEXT_FIELDS = ['hazard', 'cause', 'effect', 'harm', 'existing_controls', 'justification', 'not_hazard_reason', 'safety_case_ref', 'registration', 'comment'];

    /**
     * @param array<string, string> $text trimmed free-text fields, keyed by TEXT_FIELDS
     * @param array<string, string> $modeFields trimmed mode-specific fields, keyed by the mode policy's field names
     */
    public function __construct(
        public FindingState $target,
        public int $actorUserId,
        public bool $actorCanSignOff,
        public array $text = [],
        public ?Severity $severity = null,
        public ?Likelihood $likelihood = null,
        public ?Severity $residualSeverity = null,
        public ?Likelihood $residualLikelihood = null,
        public array $modeFields = [],
    ) {
    }

    public function text(string $field): string
    {
        return $this->text[$field] ?? '';
    }

    public function modeField(string $field): string
    {
        return $this->modeFields[$field] ?? '';
    }
}
