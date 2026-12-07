<?php

/**
 * Finds, reads and saves release manifests.
 *
 * Folders are searched in order; the first holds uploads, so a site's own
 * manifest for a version takes precedence over one shipped with the module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Upgrade;

final readonly class ManifestStore
{
    /**
     * Largest manifest accepted, in bytes. A release is about 5,000 files, well under 2 MB.
     */
    public const MAX_BYTES = 20 * 1024 * 1024;

    /**
     * @param list<string> $dirs folders searched in order; the first is where uploads are saved
     */
    public function __construct(
        private array $dirs,
    ) {
    }

    public function uploadDir(): string
    {
        return $this->dirs[0] ?? '';
    }

    /**
     * @throws \UnexpectedValueException when the file exists but is not a valid manifest
     */
    public function load(string $version): ?ReleaseManifest
    {
        $path = $this->path($version);
        if ($path === null) {
            return null;
        }
        $json = file_get_contents($path);
        if ($json === false) {
            return null;
        }
        return ReleaseManifest::fromJson($json);
    }

    /**
     * Every manifest found, newest version first.
     *
     * @return list<array{version: string, path: string, files: int, scripts: int, verified: ?bool, source: string, generated_at: string, error: string}>
     */
    public function all(): array
    {
        $seen = [];
        foreach ($this->dirs as $dir) {
            $names = is_dir($dir) ? scandir($dir) : false;
            foreach ($names === false ? [] : $names as $name) {
                if (isset($seen[$name]) || preg_match('/^openemr-.+\.json$/', $name) !== 1) {
                    continue;
                }
                $seen[$name] = $dir . '/' . $name;
            }
        }
        $out = [];
        foreach ($seen as $name => $path) {
            $row = ['version' => substr($name, 8, -5), 'path' => $path, 'files' => 0, 'scripts' => 0, 'verified' => null, 'source' => '', 'generated_at' => '', 'error' => ''];
            $json = file_get_contents($path);
            try {
                $manifest = ReleaseManifest::fromJson($json === false ? '' : $json);
                $row = [...$row, 'version' => $manifest->openemrVersion, 'files' => count($manifest->files), 'scripts' => count($manifest->upgradeScripts), 'verified' => $manifest->verified, 'source' => $manifest->source, 'generated_at' => $manifest->generatedAt];
            } catch (\UnexpectedValueException $e) {
                $row['error'] = $e->getMessage();
            }
            $out[] = $row;
        }
        usort($out, static fn (array $a, array $b): int => version_compare($b['version'], $a['version']));
        return $out;
    }

    /**
     * Check and save an uploaded manifest under its canonical name.
     *
     * @throws \UnexpectedValueException when it is not a valid manifest
     * @throws \RuntimeException when it cannot be written
     */
    public function save(string $json): ReleaseManifest
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new \UnexpectedValueException('Release manifest is too large');
        }
        $manifest = ReleaseManifest::fromJson($json);
        if ($manifest->verified !== true) {
            throw new \UnexpectedValueException('Release manifest has no checksum; build it again with this version of Sentinel');
        }
        $dir = $this->uploadDir();
        if ($dir === '' || (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir))) {
            throw new \RuntimeException('Could not create the manifests folder');
        }
        if (file_put_contents($dir . '/' . ReleaseManifest::fileName($manifest->openemrVersion), $manifest->toJson()) === false) {
            throw new \RuntimeException('Could not save the release manifest');
        }
        return $manifest;
    }

    private function path(string $version): ?string
    {
        foreach ($this->dirs as $dir) {
            $file = $dir . '/' . ReleaseManifest::fileName($version);
            if (is_file($file)) {
                return $file;
            }
        }
        return null;
    }
}
