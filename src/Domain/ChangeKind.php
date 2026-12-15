<?php

/**
 * How a watched item changed between two scans.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Domain;

enum ChangeKind: string
{
    case Added = 'added';
    case Removed = 'removed';
    case Modified = 'modified';
    /** Not a change: a condition already present in the installed system (see ExistingConditions). */
    case Existing = 'existing';

    /**
     * Kinds that describe a difference between two scans, the ones a rule's "when" may name.
     *
     * @return list<self>
     */
    public static function differences(): array
    {
        return [self::Added, self::Removed, self::Modified];
    }
}
