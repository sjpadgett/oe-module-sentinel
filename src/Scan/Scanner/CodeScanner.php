<?php

/**
 * Fingerprints OpenEMR core code files.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan\Scanner;

use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Scan\ScannerInterface;
use OpenEMR\Modules\Sentinel\Scan\SnapshotItem;
use OpenEMR\Modules\Sentinel\Scan\WatchList;

final readonly class CodeScanner implements ScannerInterface
{
    public const SCOPE = 'files';

    private const DIRECTORIES = ['src', 'library', 'interface', 'templates', 'sql', 'controllers', 'portal', 'ccdaservice', 'apis', 'oauth2'];

    private const EXCLUDED_PREFIXES = ['interface/modules/custom_modules/'];

    private const EXTENSIONS = ['php', 'twig', 'html', 'tpl', 'js', 'sql', 'xml', 'json', 'inc'];

    public function __construct(private string $projectDir)
    {
    }

    public function scopes(WatchList $watch): array
    {
        return [self::SCOPE];
    }

    public function scan(WatchList $watch): iterable
    {
        $root = rtrim(str_replace('\\', '/', $this->projectDir), '/');
        foreach (self::DIRECTORIES as $dir) {
            foreach (self::walk($root, $dir) as $relative) {
                if (!in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
                    continue;
                }
                $hash = hash_file('sha256', $root . '/' . $relative);
                if ($hash === false) {
                    continue;
                }
                yield new SnapshotItem(SourceType::File, self::SCOPE, $relative, $hash, null);
            }
        }
    }

    /**
     * Relative paths of the files under a directory, in sorted order.
     *
     * Reads each directory whole with scandir() rather than holding handles
     * open with RecursiveDirectoryIterator, which loses entries on some
     * network and container bind mounts (seen on Docker Desktop for Windows).
     * Symbolic links to directories are not followed.
     *
     * @return \Generator<string>
     */
    private static function walk(string $root, string $relativeDir): \Generator
    {
        if (self::isExcluded($relativeDir . '/')) {
            return;
        }
        $entries = is_dir($root . '/' . $relativeDir) ? scandir($root . '/' . $relativeDir) : false;
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $relative = $relativeDir . '/' . $entry;
            $path = $root . '/' . $relative;
            if (is_dir($path)) {
                if (!is_link($path)) {
                    yield from self::walk($root, $relative);
                }
            } elseif (is_file($path) && !self::isExcluded($relative)) {
                yield $relative;
            }
        }
    }

    public static function isExcluded(string $relativePath): bool
    {
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if (str_starts_with($relativePath, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
