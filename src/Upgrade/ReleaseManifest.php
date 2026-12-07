<?php

/**
 * What an OpenEMR release contains: the fingerprint of every core file, and
 * the watched rows each of its database upgrade scripts writes.
 *
 * Used to detect a modified build (US ONC certified-build check) and to
 * predict what an upgrade will change before it runs. Format 2 manifests carry
 * a SHA-256 checksum of their content; a manifest whose checksum does not
 * match is refused.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Upgrade;

final readonly class ReleaseManifest
{
    public const FORMAT = 2;

    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * @param array<string, string>        $files          relative path => sha256
     * @param array<string, UpgradeScript> $upgradeScripts keyed by file name
     * @param string                       $source         where it was built from, e.g. "openemr/openemr@v8_1_0 (abc123)"
     * @param ?bool                        $verified       true when a checksum was present and matched; null for an unchecked format 1 manifest
     */
    public function __construct(
        public string $openemrVersion,
        public string $generatedAt,
        public array $files,
        public array $upgradeScripts = [],
        public string $source = '',
        public ?bool $verified = null,
    ) {
    }

    /**
     * @throws \UnexpectedValueException when the JSON is not a manifest, or its checksum does not match
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \UnexpectedValueException('Release manifest is not valid JSON', 0, $e);
        }
        if (!is_array($data) || !is_string($data['openemr_version'] ?? null) || !is_array($data['files'] ?? null)) {
            throw new \UnexpectedValueException('Release manifest needs openemr_version and files');
        }
        $files = [];
        foreach ($data['files'] as $path => $hash) {
            if (is_string($hash) && preg_match('/^[0-9a-f]{64}$/', $hash) === 1) {
                $files[(string) $path] = $hash;
            }
        }
        $scripts = [];
        foreach (is_array($data['upgrade_sql'] ?? null) ? $data['upgrade_sql'] : [] as $name => $script) {
            $parsed = is_array($script) ? UpgradeScript::fromArray((string) $name, $script) : null;
            if ($parsed !== null) {
                $scripts[$parsed->name] = $parsed;
            }
        }
        $manifest = new self(
            $data['openemr_version'],
            is_string($data['generated_at'] ?? null) ? $data['generated_at'] : '',
            $files,
            $scripts,
            is_string($data['source'] ?? null) ? $data['source'] : '',
        );
        $checksum = $data['sha256'] ?? null;
        if (!is_string($checksum)) {
            return $manifest;
        }
        if (!hash_equals($manifest->checksum(), $checksum)) {
            throw new \UnexpectedValueException('Release manifest checksum does not match its content');
        }
        return new self($manifest->openemrVersion, $manifest->generatedAt, $manifest->files, $manifest->upgradeScripts, $manifest->source, true);
    }

    public function toJson(): string
    {
        return json_encode([...$this->body(), 'sha256' => $this->checksum()], self::JSON_FLAGS) . "\n";
    }

    /**
     * SHA-256 of the manifest's content, everything except the checksum itself.
     */
    public function checksum(): string
    {
        return hash('sha256', json_encode($this->body(), self::JSON_FLAGS));
    }

    /**
     * @return array{format: int, openemr_version: string, generated_at: string, source: string, files: array<string, string>, upgrade_sql: array<string, array<string, mixed>>}
     */
    private function body(): array
    {
        $files = $this->files;
        ksort($files, SORT_STRING);
        $scripts = [];
        foreach ($this->upgradeScripts as $name => $script) {
            $scripts[$name] = $script->toArray();
        }
        ksort($scripts, SORT_STRING);
        return [
            'format' => self::FORMAT,
            'openemr_version' => $this->openemrVersion,
            'generated_at' => $this->generatedAt,
            'source' => $this->source,
            'files' => $files,
            'upgrade_sql' => $scripts,
        ];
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

    /**
     * Upgrade scripts a site on one version runs to reach this release, in order.
     *
     * @return list<UpgradeScript>
     */
    public function scriptsFrom(string $installedVersion): array
    {
        $scripts = array_values(array_filter(
            $this->upgradeScripts,
            fn (UpgradeScript $s): bool => $s->appliesBetween($installedVersion, $this->openemrVersion),
        ));
        usort($scripts, static function (UpgradeScript $a, UpgradeScript $b): int {
            $byFrom = version_compare($a->from, $b->from);
            return $byFrom !== 0 ? $byFrom : version_compare($a->to, $b->to);
        });
        return $scripts;
    }

    public static function fileName(string $version): string
    {
        return 'openemr-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $version) . '.json';
    }
}
