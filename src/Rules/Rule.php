<?php

/**
 * One rule: which changes it watches and what hazard it suggests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Rules;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Operations\OperationCheck;
use OpenEMR\Modules\Sentinel\Operations\OperationLimits;
use OpenEMR\Modules\Sentinel\State\Change;

final readonly class Rule
{
    /**
     * @param list<string>     $targets  list IDs, layout form IDs, global names, file path prefixes,
     *                                   clinical rule IDs or terminology names; empty matches any item
     * @param list<ChangeKind> $when     change kinds that trigger the rule
     * @param list<string>     $fields   content fields that must have changed; empty means any
     * @param array<string, array<string, mixed>> $modes mode-specific blocks, keyed by mode ID
     * @param list<string>          $exclude  item keys or file path prefixes the rule leaves out
     * @param array<string, string> $where    content fields that must hold these values, before or after the change
     * @param bool                  $fallback the rule applies only when no other rule of its mode matches the change
     * @param ?ExistingCheck        $existing how the rule judges what is already installed; null when it only looks at changes
     * @param ?OperationLimits      $limits   limits of an operational check; null for every other source
     */
    public function __construct(
        public string $id,
        public int $version,
        public string $hazardArea,
        public string $title,
        public SourceType $source,
        public array $targets,
        public array $when,
        public array $fields,
        public ?string $toValue,
        public Severity $suggestedSeverity,
        public string $suggestedHazard,
        public bool $reopen,
        public array $modes,
        public array $exclude = [],
        public array $where = [],
        public bool $fallback = false,
        public ?ExistingCheck $existing = null,
        public ?OperationLimits $limits = null,
    ) {
    }

    /**
     * The operational check this rule sets limits for, if it is that kind of rule.
     */
    public function operation(): ?OperationCheck
    {
        return $this->source === SourceType::Operation ? OperationCheck::tryFrom($this->targets[0] ?? '') : null;
    }

    /**
     * The most specific target that covers a file path; empty when none does.
     */
    public function targetFor(string $path): string
    {
        $best = '';
        foreach ($this->targets as $target) {
            if (str_starts_with($path, $target) && strlen($target) > strlen($best)) {
                $best = $target;
            }
        }
        return $best;
    }

    /**
     * The item a finding for this change is filed under. A fallback rule covers
     * whole directories, so its findings are grouped by the target that matched
     * rather than raised once per file.
     */
    public function findingKey(Change $change): string
    {
        if (!$this->fallback || $change->source !== SourceType::File || $change->kind === ChangeKind::Existing) {
            return $change->key;
        }
        $target = $this->targetFor($change->key);
        return $target === '' ? $change->key : $target;
    }
}
