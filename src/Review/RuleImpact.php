<?php

/**
 * One rule a pull request triggers, and what triggered it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Review;

use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\Rules\RulePack;

final readonly class RuleImpact
{
    /**
     * @param list<string> $items      what changed, e.g. "src/Rx/Dose.php (modified)"
     * @param list<string> $criteria   US ONC criteria; empty in other modes
     * @param string       $obligation what to re-test or check; empty when the rule names nothing
     * @param list<string> $safer      SAFER Guide IDs the rule falls under; empty in other modes
     */
    public function __construct(
        public RulePack $pack,
        public Rule $rule,
        public array $items,
        public array $criteria,
        public string $obligation,
        public bool $sedReview,
        public array $safer = [],
    ) {
    }

    /**
     * @return array{mode: string, pack: string, rule: string, title: string, hazard_area: string, severity: string, hazard: string, fallback: bool, criteria: list<string>, obligation: string, sed_review: bool, safer: list<string>, items: list<string>}
     */
    public function toArray(): array
    {
        return [
            'mode' => $this->pack->mode->value,
            'pack' => $this->pack->name,
            'rule' => $this->rule->id,
            'title' => $this->rule->title,
            'hazard_area' => $this->rule->hazardArea,
            'severity' => $this->rule->suggestedSeverity->value,
            'hazard' => $this->rule->suggestedHazard,
            'fallback' => $this->rule->fallback,
            'criteria' => $this->criteria,
            'obligation' => $this->obligation,
            'sed_review' => $this->sedReview,
            'safer' => $this->safer,
            'items' => $this->items,
        ];
    }
}
