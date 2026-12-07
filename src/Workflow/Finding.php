<?php

/**
 * A finding as stored: a draft hazard log entry.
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
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Domain\SourceType;

final readonly class Finding
{
    /**
     * @param array<string, mixed> $modeData          mode-specific fields (US ONC: criteria, certification impact, SED review)
     * @param ?string              $upgradeTarget     for a pre-upgrade finding, the release it was predicted from
     * @param ?string              $expectedHash      fingerprint the upgrade should produce ("removed" for a removal); null when any change confirms it
     * @param ?int                 $confirmedChangeId the change seen after the upgrade that confirmed the prediction
     */
    public function __construct(
        public int $id,
        public int $changeId,
        public ?int $reopensFindingId,
        public ModeId $mode,
        public string $rulepack,
        public string $ruleId,
        public int $ruleVersion,
        public string $hazardArea,
        public SourceType $source,
        public string $itemKey,
        public string $title,
        public FindingState $state,
        public Severity $suggestedSeverity,
        public string $hazard,
        public string $cause,
        public string $effect,
        public string $harm,
        public string $existingControls,
        public ?Severity $severity,
        public ?Likelihood $likelihood,
        public ?int $riskInitial,
        public ?Severity $residualSeverity,
        public ?Likelihood $residualLikelihood,
        public ?int $riskResidual,
        public string $justification,
        public string $notHazardReason,
        public string $safetyCaseRef,
        public ?string $dueAt,
        public ?int $signedOffBy,
        public ?string $signedOffAt,
        public string $signoffRegistration,
        public string $createdAt,
        public string $updatedAt,
        public array $modeData = [],
        public ?string $upgradeTarget = null,
        public ?string $expectedHash = null,
        public ?int $confirmedChangeId = null,
    ) {
    }

    /**
     * Raised from a release manifest before an upgrade, and not yet seen to happen.
     */
    public function awaitingUpgrade(): bool
    {
        return $this->upgradeTarget !== null && $this->confirmedChangeId === null;
    }

    /**
     * The rating that currently applies: residual once controls are in, otherwise initial.
     */
    public function effectiveRisk(): ?int
    {
        return $this->riskResidual ?? $this->riskInitial;
    }
}
