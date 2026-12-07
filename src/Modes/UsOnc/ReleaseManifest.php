<?php

/**
 * File fingerprints of an OpenEMR release, used to detect a modified build.
 *
 * A site running files that differ from the certified release is no longer
 * running the certified build exactly, which matters when attesting to
 * certified EHR technology (CEHRT).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UsOnc;

final readonly class ReleaseManifest
{
    /**
     * @param array<string, string> $files relative path => sha256
     */
    public function __construct(
        public string $openemrVersion,
        public string $generatedAt,
        public array $files,
    ) {
    }

    /**
     * @throws \UnexpectedValueException when the JSON is not a manifest
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \UnexpectedValueException('Release manifest is not valid JSON', 0, $e);
        }
        if (!is_array($data) || !is_string($data['openemr_version'] ?? null) || !is_array($data['files'] ?? null)) {
            throw new \UnexpectedValueException('Release manifest needs openemr_version and files');
        }
        $files = [];
        foreach ($data['files'] as $path => $hash) {
            if (is_string($path) && is_string($hash) && preg_match('/^[0-9a-f]{64}$/', $hash) === 1) {
                $files[$path] = $hash;
            }
        }
        return new self($data['openemr_version'], is_string($data['generated_at'] ?? null) ? $data['generated_at'] : '', $files);
    }

    public function toJson(): string
    {
        $files = $this->files;
        ksort($files);
        return json_encode(
            ['openemr_version' => $this->openemrVersion, 'generated_at' => $this->generatedAt, 'files' => $files],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ) . "\n";
    }

    /**
     * Compare installed fingerprints with the release.
     *
     * @param array<string, string> $installed relative path => sha256
     * @return array{modified: list<string>, missing: list<string>, added: list<string>}
     */
    public function compare(array $installed): array
    {
        $modified = [];
        $missing = [];
        foreach ($this->files as $path => $hash) {
            if (!isset($installed[$path])) {
                $missing[] = $path;
            } elseif ($installed[$path] !== $hash) {
                $modified[] = $path;
            }
        }
        $added = array_map('strval', array_keys(array_diff_key($installed, $this->files)));
        sort($modified);
        sort($missing);
        sort($added);
        return ['modified' => $modified, 'missing' => $missing, 'added' => $added];
    }

    public static function fileName(string $version): string
    {
        return 'openemr-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $version) . '.json';
    }
}
