<?php

/**
 * Entry point for Sentinel's screens.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../globals.php';

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Modules\Sentinel\Container;
use OpenEMR\Modules\Sentinel\Controller\SentinelController;

$controller = new SentinelController(Container::instance(), SessionWrapperFactory::getInstance()->getActiveSession());
$controller->handle(CurrentRequest::get())->send();
