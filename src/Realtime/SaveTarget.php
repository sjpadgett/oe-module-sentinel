<?php

/**
 * One watched scope a user just saved in OpenEMR, and which of its items they changed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Realtime;

final readonly class SaveTarget
{
    /**
     * @param string        $scope       the scanner scope, e.g. ListOptionsScanner::scope('drug_route')
     * @param ?list<string> $keys        item keys the save changed, as the scanner keys them; null when the
     *                                   save does not say, and then every change in the scope is the user's
     * @param ?int          $actorUserId users.id of who saved, when known
     */
    public function __construct(
        public string $scope,
        public ?array $keys,
        public ?int $actorUserId,
    ) {
    }

    /**
     * Whether a change to this item was made by the save.
     */
    public function covers(string $key): bool
    {
        return $this->keys === null || in_array($key, $this->keys, true);
    }

    /**
     * Combine saves of the same scope in one request.
     */
    public function merge(self $other): self
    {
        $keys = $this->keys === null || $other->keys === null
            ? null
            : array_values(array_unique([...$this->keys, ...$other->keys]));
        return new self($this->scope, $keys, $other->actorUserId ?? $this->actorUserId);
    }
}
