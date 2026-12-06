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

final readonly class Rule
{
    /**
     * @param list<string>     $targets  list IDs, layout form IDs, global names, file path prefixes,
     *                                   clinical rule IDs or terminology names; empty matches any item
     * @param list<ChangeKind> $when     change kinds that trigger the rule
     * @param list<string>     $fields   content fields that must have changed; empty means any
     * @param array<string, array<string, mixed>> $modes mode-specific blocks, keyed by mode ID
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
    ) {
    }
}
