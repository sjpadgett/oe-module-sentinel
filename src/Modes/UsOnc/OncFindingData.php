<?php

/**
 * The US ONC fields of a finding, stored in its mode_data_json column.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UsOnc;

use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\State\Change;

final readonly class OncFindingData
{
    /**
     * @param list<string> $criteria affected 170.315 criteria, e.g. "(b)(1)"
     */
    public function __construct(
        public array $criteria,
        public string $obligation,
        public ?TestTool $testTool,
        public bool $sedReview,
        public int $rwtYear,
        public ?CertificationImpact $impact = null,
        public ?bool $sedImpact = null,
        public string $sedNote = '',
        public string $acbReference = '',
        public ?int $certApprovedBy = null,
        public ?string $certApprovedAt = null,
    ) {
    }

    /**
     * Annotate a new finding from its rule's us_onc block. File changes with no
     * criteria in the rule take them from the criteria map.
     */
    public static function fromRule(Rule $rule, Change $change, int $year, CriteriaMap $map): self
    {
        $block = $rule->modes['us_onc'] ?? [];
        $criteria = self::stringList($block['criteria'] ?? []);
        $obligation = is_string($block['obligation'] ?? null) ? $block['obligation'] : '';
        $tool = is_string($block['test_tool'] ?? null) ? TestTool::tryFrom($block['test_tool']) : null;
        if ($change->source === SourceType::File) {
            $entries = $map->entriesFor($change->key);
            if ($criteria === []) {
                $criteria = $map->criteriaFor($change->key);
            }
            if ($obligation === '' && $entries !== []) {
                $obligation = $entries[0]['obligation'];
            }
            if ($tool === null && $entries !== []) {
                $tool = $entries[0]['tool'];
            }
        }
        $sedReview = ($block['sed_review'] ?? null) === true || CriteriaMap::touchesSed($criteria);
        return new self($criteria, $obligation, $tool, $sedReview, $year);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $int = static fn (string $k): ?int => is_int($data[$k] ?? null) ? $data[$k] : null;
        $str = static fn (string $k): string => is_string($data[$k] ?? null) ? $data[$k] : '';
        $sed = $data['sed_impact'] ?? null;
        return new self(
            self::stringList($data['criteria'] ?? []),
            $str('obligation'),
            TestTool::tryFrom($str('test_tool')),
            ($data['sed_review'] ?? false) === true,
            $int('rwt_year') ?? 0,
            CertificationImpact::tryFrom($str('certification_impact')),
            is_bool($sed) ? $sed : null,
            $str('sed_note'),
            $str('acb_reference'),
            $int('cert_approved_by'),
            $str('cert_approved_at') === '' ? null : $str('cert_approved_at'),
        );
    }

    /**
     * @return array<string, string|int|bool|list<string>|null>
     */
    public function toArray(): array
    {
        return [
            'criteria' => $this->criteria,
            'obligation' => $this->obligation,
            'test_tool' => $this->testTool?->value,
            'sed_review' => $this->sedReview,
            'rwt_year' => $this->rwtYear,
            'certification_impact' => $this->impact?->value,
            'sed_impact' => $this->sedImpact,
            'sed_note' => $this->sedNote,
            'acb_reference' => $this->acbReference,
            'cert_approved_by' => $this->certApprovedBy,
            'cert_approved_at' => $this->certApprovedAt,
        ];
    }

    public function withAssessment(CertificationImpact $impact, ?bool $sedImpact, string $sedNote): self
    {
        return new self($this->criteria, $this->obligation, $this->testTool, $this->sedReview, $this->rwtYear, $impact, $sedImpact, $sedNote, $this->acbReference, $this->certApprovedBy, $this->certApprovedAt);
    }

    public function withAcbReference(string $reference): self
    {
        return new self($this->criteria, $this->obligation, $this->testTool, $this->sedReview, $this->rwtYear, $this->impact, $this->sedImpact, $this->sedNote, $reference, $this->certApprovedBy, $this->certApprovedAt);
    }

    public function withCertificationApproval(int $userId, string $at): self
    {
        return new self($this->criteria, $this->obligation, $this->testTool, $this->sedReview, $this->rwtYear, $this->impact, $this->sedImpact, $this->sedNote, $this->acbReference, $userId, $at);
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_filter($value, is_string(...)));
    }
}
