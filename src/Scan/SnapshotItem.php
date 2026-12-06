<?php

/**
 * One watched item as seen by a scan.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan;

use OpenEMR\Modules\Sentinel\Domain\SourceType;

final readonly class SnapshotItem
{
    /**
     * @param ?array<string, ?string> $content configuration fields; null for files, where only the hash is kept
     */
    public function __construct(
        public SourceType $source,
        public string $scope,
        public string $key,
        public string $hash,
        public ?array $content,
    ) {
    }

    /**
     * Build an item whose hash is derived from its content.
     *
     * @param array<string, ?string> $content
     */
    public static function fromContent(SourceType $source, string $scope, string $key, array $content): self
    {
        ksort($content);
        return new self($source, $scope, $key, hash('sha256', json_encode($content, JSON_THROW_ON_ERROR)), $content);
    }
}
