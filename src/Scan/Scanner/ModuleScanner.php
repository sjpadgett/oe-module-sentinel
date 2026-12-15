<?php

/**
 * Scans custom modules: whether each is enabled, its version and one fingerprint of its code.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan\Scanner;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Scan\ScannerInterface;
use OpenEMR\Modules\Sentinel\Scan\SnapshotItem;
use OpenEMR\Modules\Sentinel\Scan\WatchList;

final readonly class ModuleScanner implements ScannerInterface
{
    public const SCOPE = 'module';

    private const DIRECTORY = 'interface/modules/custom_modules';

    /** Rule packs and module configuration are often YAML, so it counts as code here. */
    private const EXTRA_EXTENSIONS = ['yaml', 'yml', 'phtml', 'mustache'];

    public function __construct(private string $projectDir)
    {
    }

    public function scopes(WatchList $watch): array
    {
        return [self::SCOPE];
    }

    public function scan(WatchList $watch): iterable
    {
        $enabled = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT `mod_directory`, `mod_active` FROM `modules` WHERE `type` = 0')) as $row) {
            $enabled[RowValue::get($row, 'mod_directory') ?? ''] = RowValue::get($row, 'mod_active') === '1';
        }
        yield from $this->modules($enabled);
    }

    /**
     * One item per module directory on disk.
     *
     * @param array<string, bool> $enabled module directory => whether it is enabled; a directory not listed is not registered
     * @return \Generator<SnapshotItem>
     */
    public function modules(array $enabled): \Generator
    {
        $root = rtrim(str_replace('\\', '/', $this->projectDir), '/');
        $entries = is_dir($root . '/' . self::DIRECTORY) ? scandir($root . '/' . self::DIRECTORY) : false;
        foreach ($entries === false ? [] : $entries as $name) {
            if (str_starts_with($name, '.') || !is_dir($root . '/' . self::DIRECTORY . '/' . $name)) {
                continue;
            }
            yield SnapshotItem::fromContent(SourceType::Module, self::SCOPE, $name, [
                'enabled' => ($enabled[$name] ?? false) ? '1' : '0',
                'version' => self::version($root . '/' . self::DIRECTORY . '/' . $name . '/version.php'),
                ...self::fingerprint($root, self::DIRECTORY . '/' . $name),
            ]);
        }
    }

    /**
     * The custom module a path in an OpenEMR code tree belongs to, when it is a file Sentinel fingerprints.
     */
    public static function moduleOf(string $relativePath): ?string
    {
        if (preg_match('#^' . self::DIRECTORY . '/([^/.][^/]*)/.#', $relativePath, $m) !== 1) {
            return null;
        }
        $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        return in_array($extension, [...CodeScanner::EXTENSIONS, ...self::EXTRA_EXTENSIONS], true) ? $m[1] : null;
    }

    /**
     * @return array{code: string, files: string}
     */
    private static function fingerprint(string $root, string $dir): array
    {
        $extensions = [...CodeScanner::EXTENSIONS, ...self::EXTRA_EXTENSIONS];
        $context = hash_init('sha256');
        $count = 0;
        foreach (CodeScanner::walk($root, $dir, [$dir . '/.git/', $dir . '/node_modules/']) as $relative) {
            if (!in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), $extensions, true)) {
                continue;
            }
            $hash = hash_file('sha256', $root . '/' . $relative);
            hash_update($context, substr($relative, strlen($dir) + 1) . "\0" . ($hash === false ? 'unreadable' : $hash) . "\n");
            $count++;
        }
        return ['code' => hash_final($context), 'files' => (string) $count];
    }

    /**
     * Version from the module's version.php, read as text so no module code runs.
     */
    private static function version(string $file): ?string
    {
        $php = is_file($file) ? file_get_contents($file) : false;
        if ($php === false) {
            return null;
        }
        $parts = [];
        foreach (['v_major', 'v_minor', 'v_patch'] as $name) {
            if (preg_match('/\$' . $name . '\s*=\s*[\'"]?(\d+)/', $php, $m) !== 1) {
                return null;
            }
            $parts[] = $m[1];
        }
        return implode('.', $parts);
    }
}
