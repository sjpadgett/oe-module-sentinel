<?php

/**
 * Creates an Ed25519 key pair for signing release manifests.
 *
 *   php bin/manifest-key.php --secret=<file> --public=<name>.pub
 *
 * Keep the secret key private (for the release workflow, store it as the
 * SENTINEL_SIGNING_KEY repository secret and delete the file). A site that
 * signs its own manifests puts the .pub file in
 * sites/<site>/documents/sentinel/keys/.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$options = getopt('', ['secret:', 'public:']);
$secretFile = is_string($options['secret'] ?? null) ? $options['secret'] : '';
$publicFile = is_string($options['public'] ?? null) ? $options['public'] : '';
if ($secretFile === '' || $publicFile === '' || !str_ends_with($publicFile, '.pub')) {
    fwrite(STDERR, "Usage: php bin/manifest-key.php --secret=<file> --public=<name>.pub\n");
    exit(2);
}
if (file_exists($secretFile) || file_exists($publicFile)) {
    fwrite(STDERR, "Refusing to overwrite an existing key file\n");
    exit(1);
}

$pair = sodium_crypto_sign_keypair();
$public = sodium_crypto_sign_publickey($pair);
$keyId = substr(hash('sha256', $public), 0, 16);
$old = umask(0077);
$written = file_put_contents($secretFile, base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n");
umask($old);
if ($written === false || file_put_contents($publicFile, "# Sentinel release manifest signing key {$keyId}\n" . base64_encode($public) . "\n") === false) {
    fwrite(STDERR, "Could not write the key files\n");
    exit(1);
}
sodium_memzero($pair);
fwrite(STDOUT, "Key {$keyId}: secret key in {$secretFile}, public key in {$publicFile}\n");
