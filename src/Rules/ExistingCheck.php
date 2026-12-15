<?php

/**
 * Ways a rule can judge what is already installed, rather than a change to it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Rules;

enum ExistingCheck: string
{
    /** A setting already holds the unsafe value named by to_value. */
    case Value = 'value';
    /** The item exists (and meets the rule's "where"), so it needs assessing once. */
    case Present = 'present';
    /** Active options of one pick list share a code, so they cannot be told apart once coded. */
    case SharedCode = 'shared_code';
}
