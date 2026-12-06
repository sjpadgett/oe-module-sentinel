<?php

/**
 * Test bootstrap: OpenEMR's autoloader plus this module's namespaces.
 * Isolated tests need no database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$loader = require __DIR__ . '/../../../../../vendor/autoload.php';
assert($loader instanceof \Composer\Autoload\ClassLoader);
$loader->addPsr4('OpenEMR\\Modules\\Sentinel\\', __DIR__ . '/../src');
$loader->addPsr4('OpenEMR\\Modules\\Sentinel\\Tests\\', __DIR__);
