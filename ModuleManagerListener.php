<?php

/**
 * Called by the Laminas Module Manager when Sentinel is installed, enabled,
 * disabled or unregistered.
 *
 * Install creates the permission objects (sentinel|view, review, signoff,
 * admin) and registers the scheduled scan. Superusers hold every permission;
 * other groups are granted them under Administration > ACL.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Core\AbstractModuleActionListener;
use OpenEMR\Modules\Sentinel\Scan\ScanRunner;
use OpenEMR\Services\Background\BackgroundServiceDefinition;
use OpenEMR\Services\Background\BackgroundServiceRegistry;

class ModuleManagerListener extends AbstractModuleActionListener
{
    private const PERMISSIONS = [
        'view' => 'View findings and reports',
        'review' => 'Assess findings and add controls',
        'signoff' => 'Sign off findings, rule packs and reports',
        'admin' => 'Configure Sentinel and run scans',
    ];

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * @param string $methodName
     * @param int|string $modId
     */
    public function moduleManagerAction($methodName, $modId, string $currentActionStatus = 'Success'): string
    {
        return match ($methodName) {
            'install' => $this->install($currentActionStatus),
            'enable' => $this->setServiceActive(true, $currentActionStatus),
            'disable', 'unregister' => $this->setServiceActive(false, $currentActionStatus),
            default => $currentActionStatus,
        };
    }

    public static function getModuleNamespace(): string
    {
        return 'OpenEMR\\Modules\\Sentinel\\';
    }

    public static function initListenerSelf(): ModuleManagerListener
    {
        return new self();
    }

    private function install(string $currentActionStatus): string
    {
        try {
            // AclExtended reports progress with echo; keep it out of the Module Manager's response.
            ob_start();
            try {
                AclExtended::addObjectSectionAcl('sentinel', 'Clinical Safety Sentinel');
                foreach (self::PERMISSIONS as $name => $title) {
                    AclExtended::addObjectAcl('sentinel', 'Clinical Safety Sentinel', $name, $title);
                }
            } finally {
                ob_end_clean();
            }
            (new BackgroundServiceRegistry())->register(new BackgroundServiceDefinition(
                name: ScanRunner::SERVICE_NAME,
                title: 'Clinical Safety Sentinel scan',
                function: ScanRunner::class . '::runScheduled',
                executeInterval: 60,
                sortOrder: 200,
                active: false,
            ));
        } catch (\RuntimeException | \LogicException $e) {
            ServiceContainer::getLogger()->error('Sentinel install step failed', ['exception' => $e]);
            return 'Sentinel could not finish installing; see the system log.';
        }
        return $currentActionStatus;
    }

    private function setServiceActive(bool $active, string $currentActionStatus): string
    {
        try {
            $registry = new BackgroundServiceRegistry();
            if ($registry->exists(ScanRunner::SERVICE_NAME)) {
                $registry->setActive(ScanRunner::SERVICE_NAME, $active);
            }
        } catch (\RuntimeException | \LogicException $e) {
            ServiceContainer::getLogger()->error('Sentinel could not change its background service', ['exception' => $e]);
        }
        return $currentActionStatus;
    }
}
