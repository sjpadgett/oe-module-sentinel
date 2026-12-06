<?php

/**
 * Exports findings as a hazard log in the columns NHS hazard logs commonly use.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Reports;

use OpenEMR\Modules\Sentinel\Workflow\Finding;
use OpenEMR\Modules\Sentinel\Workflow\FindingRepository;

final readonly class HazardLogExporter
{
    public const HEADER = [
        'Hazard ID', 'Raised', 'Hazard area', 'Title', 'Item', 'Hazard', 'Cause', 'Effect', 'Possible harm',
        'Existing controls', 'Added controls', 'Initial severity', 'Initial likelihood', 'Initial rating',
        'Residual severity', 'Residual likelihood', 'Residual rating', 'Justification', 'Status',
        'Signed off by (user ID)', 'Signed off at', 'Registration', 'Rule', 'Safety case reference',
    ];

    public function __construct(private FindingRepository $findings)
    {
    }

    /**
     * @param list<Finding> $findings
     */
    public function csv(array $findings): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Could not open a temporary stream for the hazard log');
        }
        fputcsv($handle, self::HEADER, escape: '');
        foreach ($findings as $finding) {
            fputcsv($handle, $this->row($finding), escape: '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return $csv === false ? '' : $csv;
    }

    /**
     * @return list<string>
     */
    public function row(Finding $f): array
    {
        $controls = array_map(
            static fn (array $c): string => ucfirst($c['type']) . ': ' . $c['description'] . ($c['owner'] !== '' ? ' (owner: ' . $c['owner'] . ')' : ''),
            $this->findings->controls($f->id),
        );
        return [
            'SEN-' . $f->id,
            $f->createdAt,
            $f->hazardArea,
            $f->title,
            $f->itemKey,
            $f->hazard,
            $f->cause,
            $f->effect,
            $f->harm,
            $f->existingControls,
            implode('; ', $controls),
            $f->severity?->label() ?? '',
            $f->likelihood?->label() ?? '',
            $f->riskInitial === null ? '' : (string) $f->riskInitial,
            $f->residualSeverity?->label() ?? '',
            $f->residualLikelihood?->label() ?? '',
            $f->riskResidual === null ? '' : (string) $f->riskResidual,
            $f->justification !== '' ? $f->justification : $f->notHazardReason,
            $f->state->label(),
            $f->signedOffBy === null ? '' : (string) $f->signedOffBy,
            $f->signedOffAt ?? '',
            $f->signoffRegistration,
            $f->rulepack . ' / ' . $f->ruleId . ' v' . $f->ruleVersion,
            $f->safetyCaseRef,
        ];
    }
}
