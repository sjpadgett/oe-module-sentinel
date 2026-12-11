<?php

/**
 * Called by the Laminas Module Manager when Sentinel is installed, enabled,
 * disabled or unregistered.
 *
 * Install creates the permission objects (sentinel|view, review, signoff,
 * admin) and registers the scheduled scan. Superusers hold every permission;
 * other groups are granted them under Administration > ACL.
 *
 * Reset is the uninstall: it drops every mod_sentinel_ table (the hazard log
 * with them), removes the permission objects and the scheduled scan. The
 * Module Manager offers it once the module is disabled, unregistered and
 * registered again; Install SQL then starts from nothing. Site files under
 * sites/<site>/documents/sentinel (trusted keys, local packs, manifests) are
 * kept, because an administrator put them there.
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
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\AbstractModuleActionListener;
use OpenEMR\Gacl\GaclApi;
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
            'reset_module' => $this->reset($modId, $currentActionStatus),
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

    /**
     * Remove everything install and use created, so Install SQL starts clean.
     *
     * Refuses while the module is enabled, so a running scan cannot write to
     * tables being dropped.
     */
    private function reset(int|string $modId, string $currentActionStatus): string
    {
        $active = QueryUtils::fetchSingleValue('SELECT `mod_active` FROM `modules` WHERE `mod_id` = ?', 'mod_active', [$modId]);
        if ($active !== null && $active !== 0 && $active !== '0') {
            return 'Disable Sentinel before resetting it.';
        }
        try {
            (new BackgroundServiceRegistry())->unregister(ScanRunner::SERVICE_NAME);
            $sectionId = QueryUtils::fetchSingleValue('SELECT `id` FROM `gacl_aco_sections` WHERE `value` = ?', 'id', ['sentinel']);
            if (is_numeric($sectionId)) {
                // Erasing the section deletes its objects and their grants.
                (new GaclApi())->del_object_section((int) $sectionId, 'ACO', true);
            }
            AclExtended::clearUserPermissionsCache();
            foreach (QueryUtils::listTables() as $table) {
                if (str_starts_with($table, 'mod_sentinel_')) {
                    QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS ' . QueryUtils::escapeTableName($table));
                }
            }
            QueryUtils::clearSchemaCache();
        } catch (\RuntimeException | \LogicException $e) {
            ServiceContainer::getLogger()->error('Sentinel reset failed', ['exception' => $e]);
            return 'Sentinel could not finish resetting; see the system log.';
        }
        ServiceContainer::getLogger()->info('Sentinel reset: tables dropped, permissions and scheduled scan removed');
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
