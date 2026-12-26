<?php

/**
 * GitHub could not give Sentinel a pull request or a file in it.
 *
 * The message is written for the person who asked for the report and never
 * carries GitHub's response body.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Review;

final class GitHubException extends \RuntimeException
{
}
