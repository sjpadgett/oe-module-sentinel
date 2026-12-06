<?php

/**
 * A detected change to one watched item.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\State;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\SourceType;

final readonly class Change
{
    /**
     * @param list<string>            $changedFields content fields that differ; ['content'] for files
     * @param ?array<string, ?string> $before
     * @param ?array<string, ?string> $after
     */
    public function __construct(
        public SourceType $source,
        public string $scope,
        public string $key,
        public ChangeKind $kind,
        public array $changedFields,
        public ?array $before,
        public ?array $after,
        public ?string $afterHash = null,
    ) {
    }
}
