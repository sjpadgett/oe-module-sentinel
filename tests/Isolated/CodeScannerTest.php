<?php

/**
 * Tests for the code fingerprint scanner's directory walk.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Tests\Isolated;

use OpenEMR\Modules\Sentinel\Scan\Scanner\CodeScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\ModuleScanner;
use OpenEMR\Modules\Sentinel\Scan\SnapshotItem;
use OpenEMR\Modules\Sentinel\Scan\WatchList;
use PHPUnit\Framework\TestCase;

final class CodeScannerTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sentinel-scan-' . bin2hex(random_bytes(4));
        $files = [
            'src/B.php' => 'b',
            'src/A.php' => 'a',
            'src/Deep/Er/C.twig' => 'c',
            'src/notes.txt' => 'ignored extension',
            'library/auth.inc.php' => 'auth',
            'interface/modules/custom_modules/oe-module-x/Y.php' => 'excluded module',
            'interface/modules/custom_modules/oe-module-x/version.php' => "<?php\n\$v_major = '2';\n\$v_minor = '1';\n\$v_patch = '0';",
            'interface/modules/custom_modules/oe-module-x/node_modules/z.js' => 'dependency',
            'interface/main.php' => 'main',
            'vendor/z.php' => 'not a scanned directory',
        ];
        foreach ($files as $path => $content) {
            $full = $this->root . '/' . $path;
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0777, true);
            }
            file_put_contents($full, $content);
        }
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->root);
    }

    public function testWalksScannedDirectoriesInOrderAndSkipsModulesAndOtherFiles(): void
    {
        $items = iterator_to_array((new CodeScanner($this->root))->scan(new WatchList()), false);
        self::assertSame(
            ['src/A.php', 'src/B.php', 'src/Deep/Er/C.twig', 'library/auth.inc.php', 'interface/main.php'],
            array_map(static fn (SnapshotItem $i): string => $i->key, $items),
        );
        self::assertSame(hash('sha256', 'a'), $items[0]->hash);
        self::assertNull($items[0]->content);
    }

    public function testModulesAreFingerprintedSeparately(): void
    {
        $scan = fn (): array => iterator_to_array((new ModuleScanner($this->root))->modules(['oe-module-x' => true]), false);
        $before = $scan();
        self::assertCount(1, $before);
        self::assertSame('oe-module-x', $before[0]->key);
        self::assertSame('1', $before[0]->content['enabled'] ?? null);
        self::assertSame('2.1.0', $before[0]->content['version'] ?? null);
        self::assertSame('2', $before[0]->content['files'] ?? null);

        file_put_contents($this->root . '/interface/modules/custom_modules/oe-module-x/Y.php', 'edited');
        $after = $scan();
        self::assertNotSame($before[0]->content['code'] ?? null, $after[0]->content['code'] ?? null);

        $disabled = iterator_to_array((new ModuleScanner($this->root))->modules([]), false);
        self::assertSame('0', $disabled[0]->content['enabled'] ?? null);
    }
}
