<?php

/**
 * Entry points for OpenEMR's background service runner and upgrade events.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan;

use OpenEMR\Modules\Sentinel\Container;
use OpenEMR\Modules\Sentinel\Domain\ScanTrigger;

final class ScanRunner
{
    public const SERVICE_NAME = 'Sentinel_Scan';

    /** Readiness checks run at most this often from the scheduled service. */
    private const READINESS_INTERVAL_SECONDS = 20 * 3600;

    /**
     * Called by the background service runner (see ModuleManagerListener).
     */
    public static function runScheduled(): void
    {
        $container = Container::instance();
        $container->scanService()->run(ScanTrigger::Scheduled);

        $now = $container->clock()->now();
        foreach ($container->modes() as $mode) {
            $last = $container->readiness()->lastRun($mode);
            if ($last === null || strtotime($last) < $now->getTimestamp() - self::READINESS_INTERVAL_SECONDS) {
                $container->readiness()->run($mode);
            }
        }
    }
}
