<?php

/**
 * A versioned set of rules loaded from one YAML file.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Rules;

use OpenEMR\Modules\Sentinel\Domain\ModeId;

final readonly class RulePack
{
    /**
     * @param list<Rule> $rules
     */
    public function __construct(
        public string $name,
        public int $version,
        public ModeId $mode,
        public string $title,
        public string $sha256,
        public string $file,
        public array $rules,
    ) {
    }
}
