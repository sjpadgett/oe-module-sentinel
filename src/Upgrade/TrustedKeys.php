<?php

/**
 * Public keys whose release manifest signatures this site trusts.
 *
 * Each key is a `<name>.pub` file holding one base64 Ed25519 public key
 * (lines starting with # are comments). The module ships the key the
 * Sentinel release workflow signs with; a site adds its own keys in
 * sites/<site>/documents/sentinel/keys/. Nothing in the web interface
 * writes to either folder, so a Sentinel administrator cannot make an
 * unsigned or self-signed manifest trusted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Upgrade;

final readonly class TrustedKeys
{
    /**
     * @param list<string> $dirs folders holding <name>.pub files
     */
    public function __construct(
        private array $dirs,
    ) {
    }

    /**
     * Trusted keys by key ID.
     *
     * @return array<string, array{name: string, key: string}>
     */
    public function all(): array
    {
        $keys = [];
        foreach ($this->dirs as $dir) {
            $names = is_dir($dir) ? scandir($dir) : false;
            foreach ($names === false ? [] : $names as $name) {
                if (preg_match('/^([A-Za-z0-9._-]+)\.pub$/', $name, $m) !== 1) {
                    continue;
                }
                $content = file_get_contents($dir . '/' . $name);
                $key = $content === false ? null : self::parse($content);
                if ($key !== null) {
                    $keys[ManifestSignature::keyId($key)] ??= ['name' => $m[1], 'key' => $key];
                }
            }
        }
        return $keys;
    }

    /**
     * Mark a manifest with the name of the trusted key that signed it.
     *
     * An unsigned manifest, or one signed by a key this site does not trust,
     * comes back unmarked.
     *
     * @throws ManifestException when a trusted key's signature does not verify
     */
    public function check(ReleaseManifest $manifest): ReleaseManifest
    {
        $signature = $manifest->signature;
        if ($signature === null || $manifest->verified !== true) {
            return $manifest;
        }
        $trusted = $this->all()[$signature->keyId] ?? null;
        if ($trusted === null) {
            return $manifest;
        }
        if (!$signature->verifies($manifest->checksum(), $trusted['key'])) {
            throw new ManifestException('Release manifest signature is not valid');
        }
        return $manifest->withSignedBy($trusted['name']);
    }

    /**
     * The raw public key in a .pub file, or null when there is none.
     */
    public static function parse(string $content): ?string
    {
        $lines = preg_split('/\R/', $content);
        foreach ($lines === false ? [] : $lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $key = base64_decode($line, true);
            return $key !== false && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $key : null;
        }
        return null;
    }
}
