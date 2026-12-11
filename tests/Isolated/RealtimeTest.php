<?php

/**
 * Tests for immediate detection (configuration save events) and the clinical task list bridge.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Tests\Isolated;

use OpenEMR\Modules\Sentinel\Domain\ScanTrigger;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Integration\TaskBridge;
use OpenEMR\Modules\Sentinel\Realtime\SaveEventListener;
use OpenEMR\Modules\Sentinel\Realtime\SaveTarget;
use OpenEMR\Modules\Sentinel\Scan\Scanner\GlobalsScanner;
use OpenEMR\Modules\Sentinel\Scan\WatchList;
use OpenEMR\Modules\Sentinel\Tests\Fixtures\TaskList\NewTask;
use OpenEMR\Modules\Sentinel\Tests\Fixtures\TaskList\TaskPriority;
use OpenEMR\Modules\Sentinel\Tests\Fixtures\TaskList\TaskRequestedEvent;
use OpenEMR\Modules\Sentinel\Tests\Fixtures\TaskList\TaskResolvedEvent;
use OpenEMR\Modules\Sentinel\Tests\Fixtures\TaskList\TaskStatus;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class RealtimeTest extends TestCase
{
    /** @var list<list<SaveTarget>> */
    private array $flushed = [];

    /** @var list<\Closure> */
    private array $atEnd = [];

    private function listener(): SaveEventListener
    {
        return new SaveEventListener(
            function (array $targets): void {
                $this->flushed[] = $targets;
            },
            function (\Closure $callback): void {
                $this->atEnd[] = $callback;
            },
        );
    }

    private function endRequest(): void
    {
        foreach ($this->atEnd as $callback) {
            $callback();
        }
    }

    public function testSavesAreScannedOnceWhenTheRequestEnds(): void
    {
        $listener = $this->listener();
        $dispatcher = new EventDispatcher();
        foreach ($listener->handlers() as $name => $handler) {
            $dispatcher->addListener($name, $handler);
        }
        $dispatcher->dispatch(new class {
            public string $listId = 'drug_route';
            public int $userId = 7;

            /** @return list<string> */
            public function changedOptionIds(): array
            {
                return ['6', '9'];
            }
        }, SaveEventListener::LIST_OPTIONS_SAVED);
        $dispatcher->dispatch(new class {
            /** @var array<string, array{old: ?string, new: ?string}> */
            public array $changes = ['enable_auditlog' => ['old' => '1', 'new' => '0']];
            public int $userId = 7;
        }, SaveEventListener::GLOBALS_SAVED);
        $dispatcher->dispatch(new class {
            public string $formId = 'DEM';
            public ?int $userId = null;
        }, SaveEventListener::LAYOUT_SAVED);
        $dispatcher->dispatch(new class {
            public string $ruleId = 'rule_htn_bp_measure';
            public int $userId = 7;
        }, SaveEventListener::CLINICAL_RULE_SAVED);
        // Nothing is scanned during the save itself.
        self::assertSame([], $this->flushed);
        self::assertCount(1, $this->atEnd);

        $this->endRequest();
        self::assertCount(1, $this->flushed);
        $targets = $this->flushed[0];
        self::assertSame(['list:drug_route', 'global:enable_auditlog', 'layout:DEM', 'clinical_rule'], array_map(static fn (SaveTarget $t): string => $t->scope, $targets));
        self::assertSame(['drug_route/6', 'drug_route/9'], $targets[0]->keys);
        self::assertSame(7, $targets[0]->actorUserId);
        self::assertSame(['enable_auditlog'], $targets[1]->keys);
        self::assertNull($targets[2]->keys);
        self::assertNull($targets[2]->actorUserId);
        self::assertSame(['rule_htn_bp_measure'], $targets[3]->keys);
    }

    public function testEventsWithoutTheExpectedShapeAreIgnored(): void
    {
        $listener = $this->listener();
        $listener->onListOptionsSaved(new \stdClass());
        $listener->onGlobalsSaved(new class {
            /** @var array<string, mixed> */
            public array $changes = [];
        });
        $listener->onLayoutSaved(new class {
            public int $formId = 3;
        });
        $this->endRequest();
        self::assertSame([], $this->flushed);
    }

    /**
     * Each global is its own scope, so a setting that stops being watched (a rule
     * pack not yet approved, or a mode turned off) is not scanned as removed.
     */
    public function testEachGlobalIsItsOwnScope(): void
    {
        $scanner = new GlobalsScanner();
        self::assertSame(
            ['global:enable_allergy_check', 'global:enable_cdr'],
            $scanner->scopes(new WatchList([], ['enable_allergy_check', 'enable_cdr'])),
        );
        self::assertSame([], $scanner->scopes(new WatchList()));

        $listener = $this->listener();
        $listener->onGlobalsSaved(new class {
            /** @var array<string, array{old: string, new: string}> */
            public array $changes = ['enable_cdr' => ['old' => '1', 'new' => '0'], 'timeout' => ['old' => '7200', 'new' => '900']];
            public int $userId = 4;
        });
        $this->endRequest();
        $targets = $this->flushed[0];
        self::assertSame(['global:enable_cdr', 'global:timeout'], array_map(static fn (SaveTarget $t): string => $t->scope, $targets));
        self::assertSame(['enable_cdr'], $targets[0]->keys);
        self::assertSame(['timeout'], $targets[1]->keys);
        self::assertSame(4, $targets[1]->actorUserId);
    }

    public function testSaveTargetCoversOnlyTheChangedItems(): void
    {
        $target = new SaveTarget('list:drug_route', ['drug_route/6'], 7);
        self::assertTrue($target->covers('drug_route/6'));
        self::assertFalse($target->covers('drug_route/9'));
        $merged = $target->merge(new SaveTarget('list:drug_route', ['drug_route/9'], 8));
        self::assertSame(['drug_route/6', 'drug_route/9'], $merged->keys);
        self::assertSame(8, $merged->actorUserId);
        self::assertNull($target->merge(new SaveTarget('list:drug_route', null, null))->keys);
        self::assertTrue((new SaveTarget('layout:DEM', null, null))->covers('DEM/anything'));
    }

    public function testSaveAndImpactScansDoNotCountAsFullScans(): void
    {
        self::assertSame(['impact', 'save'], ScanTrigger::partialValues());
        self::assertTrue(ScanTrigger::Scheduled->isFull());
    }

    /**
     * @return array{requested: string, resolved: string, task: string, priority: string, status: string}
     */
    private static function fixtureClasses(): array
    {
        return [
            'requested' => TaskRequestedEvent::class,
            'resolved' => TaskResolvedEvent::class,
            'task' => NewTask::class,
            'priority' => TaskPriority::class,
            'status' => TaskStatus::class,
        ];
    }

    public function testFindingOpensAndClosesOneTask(): void
    {
        $dispatcher = new EventDispatcher();
        $requested = [];
        $dispatcher->addListener('task.requested', static function (TaskRequestedEvent $event) use (&$requested): void {
            $requested[] = $event;
            $event->taskUuid = 'uuid-' . $event->key;
        });
        $resolved = [];
        $dispatcher->addListener('task.resolved', static function (TaskResolvedEvent $event) use (&$resolved): void {
            $resolved[] = $event;
            $event->closed = true;
        });
        $bridge = new TaskBridge($dispatcher, 'safety', new NullLogger(), self::fixtureClasses());
        self::assertTrue($bridge->available());

        self::assertSame('uuid-sentinel:finding:42', $bridge->raised(42, 'Route code changed: drug_route/6', Severity::Major, '2026-12-15 09:00:00'));
        self::assertCount(1, $requested);
        $task = $requested[0]->task;
        self::assertSame('Clinical safety finding SEN-42: Route code changed: drug_route/6', $task->description);
        self::assertSame(TaskPriority::Urgent, $task->priority);
        self::assertSame('safety', $task->queue);
        self::assertSame('2026-12-15 09:00:00', $task->due?->format('Y-m-d H:i:s'));
        self::assertNull($task->patientId);

        self::assertTrue($bridge->closed(42));
        self::assertSame('sentinel:finding:42', $resolved[0]->key);
        self::assertSame(TaskStatus::Completed, $resolved[0]->status);
    }

    public function testNoTaskWithoutAQueueOrTheTaskList(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = 0;
        $dispatcher->addListener('task.requested', static function () use (&$calls): void {
            $calls++;
        });
        self::assertNull((new TaskBridge($dispatcher, '', new NullLogger(), self::fixtureClasses()))->raised(1, 'x', Severity::Minor, null));
        $missing = new TaskBridge($dispatcher, 'safety', new NullLogger(), ['requested' => 'No\\Such\\TaskEvent'] + self::fixtureClasses());
        self::assertFalse($missing->available());
        self::assertNull($missing->raised(1, 'x', Severity::Minor, null));
        self::assertFalse($missing->closed(1));
        self::assertSame(0, $calls);
    }

    public function testRefusedTaskIsNotRecorded(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('task.requested', static function (TaskRequestedEvent $event): void {
            $event->refusal = 'No such queue';
        });
        self::assertNull((new TaskBridge($dispatcher, 'gone', new NullLogger(), self::fixtureClasses()))->raised(1, 'x', Severity::Catastrophic, null));
        self::assertSame('asap', TaskBridge::priority(Severity::Catastrophic));
        self::assertSame('routine', TaskBridge::priority(Severity::Considerable));
    }
}
