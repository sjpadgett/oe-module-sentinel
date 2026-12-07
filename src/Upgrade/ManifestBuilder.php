<?php

/**
 * Builds a release manifest from an OpenEMR code tree.
 *
 * Needs nothing but the files: no database and no running OpenEMR, so it can
 * run in CI against a checkout of each release tag (see bin/build-manifest.php).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Upgrade;

use OpenEMR\Modules\Sentinel\Scan\Scanner\CodeScanner;
use OpenEMR\Modules\Sentinel\Scan\WatchList;

final readonly class ManifestBuilder
{
    public function __construct(
        private SqlTouchParser $parser = new SqlTouchParser(),
    ) {
    }

    /**
     * @throws \RuntimeException when the folder is not an OpenEMR code tree
     */
    public function build(string $root, string $generatedAt, string $source = ''): ReleaseManifest
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $version = self::version($root);
        $files = [];
        foreach ((new CodeScanner($root))->scan(new WatchList()) as $item) {
            $files[$item->key] = $item->hash;
        }
        return new ReleaseManifest($version, $generatedAt, $files, $this->upgradeScripts($root), $source);
    }

    /**
     * The release version from version.php, read as text so the file is never run.
     * Formatted the way OpenEMR shows it (OpenEMR\Services\SoftwareVersion).
     *
     * @throws \RuntimeException
     */
    public static function version(string $root): string
    {
        $file = $root . '/version.php';
        $text = is_file($file) ? file_get_contents($file) : false;
        if ($text === false) {
            throw new \RuntimeException('No version.php in the OpenEMR folder');
        }
        $get = static fn (string $name): string => preg_match('/\$' . $name . '\s*=\s*[\'"]([^\'"]*)[\'"]/', $text, $m) === 1 ? $m[1] : '';
        $base = (int) $get('v_major') . '.' . (int) $get('v_minor') . '.' . (int) $get('v_patch');
        $tag = $get('v_tag');
        $realpatch = (int) $get('v_realpatch');
        return match (true) {
            $tag !== '' && $realpatch > 0 => $base . $tag . '.' . $realpatch,
            $tag !== '' => $base . $tag,
            $realpatch > 0 => $base . '.' . $realpatch,
            default => $base,
        };
    }

    /**
     * @return array<string, UpgradeScript>
     */
    private function upgradeScripts(string $root): array
    {
        $scripts = [];
        $names = is_dir($root . '/sql') ? scandir($root . '/sql') : false;
        foreach ($names === false ? [] : $names as $name) {
            $versions = UpgradeScript::versions($name);
            if ($versions === null) {
                continue;
            }
            $sql = file_get_contents($root . '/sql/' . $name);
            if ($sql === false) {
                continue;
            }
            $parsed = $this->parser->parse($sql);
            $scripts[$name] = new UpgradeScript($name, $versions[0], $versions[1], $parsed['touches'], $parsed['tables']);
        }
        ksort($scripts, SORT_STRING);
        return $scripts;
    }
}
