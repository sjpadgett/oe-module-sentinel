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

final readonly class NewTask
{
    public function __construct(
        public string $description,
        public ?int $patientId = null,
        public TaskPriority $priority = TaskPriority::Routine,
        public ?\DateTimeImmutable $due = null,
        public ?int $ownerUserId = null,
        public ?string $queue = null,
    ) {
        if (trim($description) === '') {
            throw new \DomainException('A task needs a description of the work');
        }
    }
}
