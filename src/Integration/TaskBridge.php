<?php

/**
 * Puts Sentinel findings on the clinical task list (#15721), so the safety
 * officer's queue shows them beside other work.
 *
 * Each finding gets one task, keyed sentinel:finding:<id>, in the queue chosen
 * in Settings. Its priority and due date follow the finding's suggested
 * severity. Signing the finding off completes the task.
 *
 * The task list is part of newer OpenEMR versions. Its classes are probed and
 * created by name, so the module loads where it is missing, and does nothing
 * until a queue is chosen.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Integration;

use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Workflow\FindingNotifier;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

final readonly class TaskBridge implements FindingNotifier
{
    public const KEY_PREFIX = 'sentinel:finding:';

    /** Setting holding the task_queue option_id findings go to; empty turns the bridge off. */
    public const QUEUE_SETTING = 'task_queue';

    /**
     * @param string $queue   task_queue option_id findings go to (the task_queue setting); empty turns the bridge off
     * @param array{requested: string, resolved: string, task: string, priority: string, status: string} $classes
     *        core class names; replaceable in tests
     */
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private string $queue,
        private LoggerInterface $logger,
        private array $classes = [
            'requested' => 'OpenEMR\\Events\\Task\\TaskRequestedEvent',
            'resolved' => 'OpenEMR\\Events\\Task\\TaskResolvedEvent',
            'task' => 'OpenEMR\\Task\\NewTask',
            'priority' => 'OpenEMR\\Task\\TaskPriority',
            'status' => 'OpenEMR\\Task\\TaskStatus',
        ],
    ) {
    }

    /**
     * Whether this OpenEMR has the clinical task list.
     */
    public function available(): bool
    {
        foreach ($this->classes as $class) {
            if (!class_exists($class)) {
                return false;
            }
        }
        return is_subclass_of($this->classes['priority'], \BackedEnum::class) && is_subclass_of($this->classes['status'], \BackedEnum::class);
    }

    public function raised(int $findingId, string $title, Severity $suggestedSeverity, ?string $dueAt): ?string
    {
        $queue = $this->queue;
        if ($queue === '' || !$this->available()) {
            return null;
        }
        $due = $dueAt === null ? null : \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $dueAt);
        try {
            $task = new $this->classes['task'](
                sprintf('Clinical safety finding SEN-%d: %s', $findingId, $title),
                null,
                $this->enum('priority', self::priority($suggestedSeverity)),
                $due === false ? null : $due,
                null,
                $queue,
            );
            $event = new $this->classes['requested'](self::KEY_PREFIX . $findingId, $task);
        } catch (\DomainException $e) {
            $this->logger->warning('Sentinel could not describe a task for a finding', ['finding' => $findingId, 'exception' => $e]);
            return null;
        }
        $this->dispatcher->dispatch($event, $this->eventName('requested'));
        $uuid = property_exists($event, 'taskUuid') ? $event->taskUuid : null;
        if (!is_string($uuid) || $uuid === '') {
            $refusal = property_exists($event, 'refusal') ? $event->refusal : null;
            $this->logger->warning('The task list did not open a task for a Sentinel finding', ['finding' => $findingId, 'queue' => $queue, 'refusal' => is_string($refusal) ? $refusal : null]);
            return null;
        }
        return $uuid;
    }

    public function closed(int $findingId): bool
    {
        if (!$this->available()) {
            return false;
        }
        $event = new $this->classes['resolved'](self::KEY_PREFIX . $findingId, $this->enum('status', 'completed'));
        $this->dispatcher->dispatch($event, $this->eventName('resolved'));
        return property_exists($event, 'closed') && $event->closed === true;
    }

    /**
     * Task priority for a finding nobody has assessed yet.
     */
    public static function priority(Severity $severity): string
    {
        return match ($severity) {
            Severity::Catastrophic => 'asap',
            Severity::Major => 'urgent',
            Severity::Considerable, Severity::Significant, Severity::Minor => 'routine',
        };
    }

    /**
     * @param 'requested'|'resolved' $which
     */
    private function eventName(string $which): ?string
    {
        $name = constant($this->classes[$which] . '::EVENT_NAME');
        return is_string($name) ? $name : null;
    }

    /**
     * A case of one of core's backed enums, by value.
     *
     * @param 'priority'|'status' $which
     */
    private function enum(string $which, string $value): \BackedEnum
    {
        $class = $this->classes[$which];
        if (!is_subclass_of($class, \BackedEnum::class)) {
            throw new \LogicException('Not a backed enum: ' . $class);
        }
        return $class::from($value);
    }
}
