<?php

/**
 * An Ed25519 signature over a release manifest's checksum.
 *
 * The checksum covers the whole manifest body, so signing it signs the
 * manifest. The key ID names the public key that verifies it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Upgrade;

final readonly class ManifestSignature
{
    /** Signed text is this prefix plus the checksum, so the signature can't be reused for anything else. */
    private const CONTEXT = "oe-module-sentinel release manifest v1\n";

    /**
     * @param string $keyId     first 16 hex characters of the SHA-256 of the public key
     * @param string $signature raw 64-byte Ed25519 signature
     */
    public function __construct(
        public string $keyId,
        public string $signature,
    ) {
        if (preg_match('/^[0-9a-f]{16}$/', $keyId) !== 1) {
            throw new ManifestException('Release manifest signature has an invalid key ID');
        }
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new ManifestException('Release manifest signature is not an Ed25519 signature');
        }
    }

    /**
     * Sign a manifest checksum.
     *
     * @param string $secretKey raw 64-byte Ed25519 secret key
     */
    public static function sign(string $checksum, string $secretKey): self
    {
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new \InvalidArgumentException('Signing key is not an Ed25519 secret key');
        }
        return new self(
            self::keyId(sodium_crypto_sign_publickey_from_secretkey($secretKey)),
            sodium_crypto_sign_detached(self::CONTEXT . $checksum, $secretKey),
        );
    }

    /**
     * A secret key from its base64 text, as written by bin/manifest-key.php.
     *
     * @throws \InvalidArgumentException when it is not an Ed25519 secret key
     */
    public static function secretKey(string $base64): string
    {
        $key = base64_decode(trim($base64), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new \InvalidArgumentException('Signing key is not a base64 Ed25519 secret key');
        }
        return $key;
    }

    /**
     * @param string $publicKey raw 32-byte Ed25519 public key
     */
    public static function keyId(string $publicKey): string
    {
        return substr(hash('sha256', $publicKey), 0, 16);
    }

    /**
     * @param string $publicKey raw 32-byte Ed25519 public key
     */
    public function verifies(string $checksum, string $publicKey): bool
    {
        return $this->signature !== ''
            && strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && self::keyId($publicKey) === $this->keyId
            && sodium_crypto_sign_verify_detached($this->signature, self::CONTEXT . $checksum, $publicKey);
    }

    /**
     * @param array<mixed> $data
     * @throws ManifestException when it is not a signature
     */
    public static function fromArray(array $data): self
    {
        $keyId = $data['key_id'] ?? null;
        $signature = is_string($data['ed25519'] ?? null) ? base64_decode($data['ed25519'], true) : false;
        if (!is_string($keyId) || $signature === false) {
            throw new ManifestException('Release manifest signature cannot be read');
        }
        return new self($keyId, $signature);
    }

    /**
     * @return array{key_id: string, ed25519: string}
     */
    public function toArray(): array
    {
        return ['key_id' => $this->keyId, 'ed25519' => base64_encode($this->signature)];
    }
}
