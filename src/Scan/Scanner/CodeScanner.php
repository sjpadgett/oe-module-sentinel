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

    public const EXTENSIONS = ['php', 'twig', 'html', 'tpl', 'js', 'sql', 'xml', 'json', 'inc'];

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
            foreach (self::walk($root, $dir, self::EXCLUDED_PREFIXES) as $relative) {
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
     * @param list<string> $excluded path prefixes to leave out
     * @return \Generator<string>
     */
    public static function walk(string $root, string $relativeDir, array $excluded): \Generator
    {
        if (self::startsWithAny($relativeDir . '/', $excluded)) {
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
                    yield from self::walk($root, $relative, $excluded);
                }
            } elseif (is_file($path) && !self::startsWithAny($relative, $excluded)) {
                yield $relative;
            }
        }
    }

    /**
     * Whether a path in an OpenEMR code tree is a core file Sentinel fingerprints.
     */
    public static function watches(string $relativePath): bool
    {
        return in_array(strstr($relativePath, '/', true), self::DIRECTORIES, true)
            && !self::isExcluded($relativePath)
            && in_array(strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    public static function isExcluded(string $relativePath): bool
    {
        return self::startsWithAny($relativePath, self::EXCLUDED_PREFIXES);
    }

    /**
     * @param list<string> $prefixes
     */
    private static function startsWithAny(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
