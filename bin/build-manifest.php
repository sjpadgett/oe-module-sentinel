<?php

/**
 * Builds a release manifest from an OpenEMR checkout, without OpenEMR running.
 *
 * Used by the release-manifests workflow for each OpenEMR release tag:
 *
 *   php bin/build-manifest.php --root=/path/to/openemr --out=openemr-8.1.0.json --source="openemr/openemr@v8_1_0"
 *
 * To sign it, pass --sign-key=<file> with a secret key from bin/manifest-key.php,
 * or set the SENTINEL_SIGNING_KEY environment variable to the key text.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Modules\Sentinel\Upgrade\ManifestBuilder;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestSignature;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'OpenEMR\\Modules\\Sentinel\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

$options = getopt('', ['root:', 'out:', 'source::', 'sign-key::']);
$root = is_string($options['root'] ?? null) ? $options['root'] : '';
$out = is_string($options['out'] ?? null) ? $options['out'] : '';
$source = is_string($options['source'] ?? null) ? $options['source'] : '';
if ($root === '' || $out === '') {
    fwrite(STDERR, "Usage: php bin/build-manifest.php --root=<openemr checkout> --out=<file.json> [--source=<description>] [--sign-key=<secret key file>]\n");
    exit(2);
}
$keyFile = is_string($options['sign-key'] ?? null) ? $options['sign-key'] : '';
$keyText = $keyFile === '' ? getenv('SENTINEL_SIGNING_KEY') : file_get_contents($keyFile);
if ($keyFile !== '' && $keyText === false) {
    fwrite(STDERR, "Could not read {$keyFile}\n");
    exit(1);
}
$secretKey = is_string($keyText) && $keyText !== '' ? ManifestSignature::secretKey($keyText) : null;

$manifest = (new ManifestBuilder())->build($root, gmdate(DATE_ATOM), $source);
if ($secretKey !== null) {
    $manifest = $manifest->signedWith($secretKey);
    sodium_memzero($secretKey);
}
if (file_put_contents($out, $manifest->toJson()) === false) {
    fwrite(STDERR, "Could not write {$out}\n");
    exit(1);
}
fwrite(STDOUT, sprintf(
    "OpenEMR %s: %d files, %d upgrade scripts, sha256 %s, %s -> %s\n",
    $manifest->openemrVersion,
    count($manifest->files),
    count($manifest->upgradeScripts),
    $manifest->checksum(),
    $manifest->signature === null ? 'unsigned' : 'signed by key ' . $manifest->signature->keyId,
    $out,
));
