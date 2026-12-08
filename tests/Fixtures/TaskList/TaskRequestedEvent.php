<?php

/**
 * Stand-in for a class of the clinical task list (#15721), with the same shape, for TaskBridge tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Tests\Fixtures\TaskList;

final class TaskRequestedEvent
{
    public const EVENT_NAME = 'task.requested';

    public ?string $taskUuid = null;

    public ?string $refusal = null;

    public function __construct(
        public readonly string $key,
        public readonly NewTask $task,
    ) {
    }
}
