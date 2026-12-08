<?php

/**
 * Subscribes Sentinel to OpenEMR events.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel;

use OpenEMR\Events\Codes\CodeTypeInstalledEvent;
use OpenEMR\Events\Command\CommandRunnerFilterEvent;
use OpenEMR\Events\Core\SQLUpgradeEvent;
use OpenEMR\Menu\MenuEvent;
use OpenEMR\Modules\Sentinel\Command\ImpactCommand;
use OpenEMR\Modules\Sentinel\Command\ManifestCommand;
use OpenEMR\Modules\Sentinel\Command\ReadinessCommand;
use OpenEMR\Modules\Sentinel\Command\ScanCommand;
use OpenEMR\Modules\Sentinel\Domain\ScanTrigger;
use OpenEMR\Modules\Sentinel\Realtime\SaveEventListener;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class Bootstrap
{
    private bool $preUpgradeScanned = false;
    private bool $postUpgradeScheduled = false;

    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function subscribeToEvents(): void
    {
        $this->dispatcher->addListener(MenuEvent::MENU_UPDATE, $this->addMenuItem(...));
        $this->dispatcher->addListener(SQLUpgradeEvent::EVENT_UPGRADE_PRE, $this->onUpgradePre(...));
        $this->dispatcher->addListener(SQLUpgradeEvent::EVENT_UPGRADE_POST, $this->onUpgradePost(...));
        $this->dispatcher->addListener(CodeTypeInstalledEvent::EVENT_INSTALLED_POST, $this->onCodesInstalled(...));
        $this->dispatcher->addListener(CommandRunnerFilterEvent::EVENT_NAME, $this->addCommands(...));
        $this->subscribeToSaves();
    }

    /**
     * Scan what an administrator saves as soon as the request ends. The events
     * exist only in newer OpenEMR; subscribing by name is harmless where they don't.
     */
    private function subscribeToSaves(): void
    {
        $listener = new SaveEventListener(
            function (array $targets): void {
                try {
                    Container::instance()->scanService()->runSaved($targets);
                } catch (\RuntimeException | \LogicException | \JsonException $e) {
                    // The save itself already succeeded; the next scheduled scan will find the change.
                    $this->logger->error('Sentinel save scan failed', ['exception' => $e]);
                }
            },
            static function (\Closure $callback): void {
                register_shutdown_function($callback);
            },
        );
        foreach ($listener->handlers() as $eventName => $handler) {
            $this->dispatcher->addListener($eventName, $handler);
        }
    }

    public function addMenuItem(MenuEvent $event): MenuEvent
    {
        $menu = $event->getMenu();
        $item = new \stdClass();
        $item->requirement = 0;
        $item->target = 'adm';
        $item->menu_id = 'sentinel0';
        $item->label = xlt('Clinical Safety Sentinel');
        $item->url = '/interface/modules/custom_modules/' . Container::MODULE_DIR . '/public/index.php';
        $item->children = [];
        $item->acl_req = ['sentinel', 'view'];
        $item->global_req = [];
        foreach ($menu as $entry) {
            if (is_object($entry) && property_exists($entry, 'menu_id') && $entry->menu_id === 'admimg' && property_exists($entry, 'children') && is_array($entry->children)) {
                $entry->children[] = $item;
                break;
            }
        }
        $event->setMenu($menu);
        return $event;
    }

    /**
     * The database upgrade fires this before each SQL file; snapshot once, before the first.
     * OpenEMR's code has already been replaced by then, so code changes found here are the release.
     */
    public function onUpgradePre(SQLUpgradeEvent $event): void
    {
        if ($this->preUpgradeScanned) {
            return;
        }
        $this->preUpgradeScanned = true;
        $this->safely(ScanTrigger::PreUpgrade);
    }

    /**
     * Fired after each SQL file; scan once when the upgrade request finishes.
     */
    public function onUpgradePost(SQLUpgradeEvent $event): void
    {
        if ($this->postUpgradeScheduled) {
            return;
        }
        $this->postUpgradeScheduled = true;
        register_shutdown_function(fn () => $this->safely(ScanTrigger::PostUpgrade));
    }

    public function onCodesInstalled(CodeTypeInstalledEvent $event): void
    {
        $this->safely(ScanTrigger::CodeImport);
    }

    public function addCommands(CommandRunnerFilterEvent $event): void
    {
        $event->setCommand(ScanCommand::class, new ScanCommand());
        $event->setCommand(ReadinessCommand::class, new ReadinessCommand());
        $event->setCommand(ManifestCommand::class, new ManifestCommand());
        $event->setCommand(ImpactCommand::class, new ImpactCommand());
    }

    /**
     * Event-driven scans must never break the upgrade or import that triggered them.
     */
    private function safely(ScanTrigger $trigger): void
    {
        try {
            Container::instance()->scanService()->run($trigger);
        } catch (\RuntimeException | \LogicException | \JsonException $e) {
            $this->logger->error('Sentinel scan failed', ['trigger' => $trigger->value, 'exception' => $e]);
        }
    }
}
