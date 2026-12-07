<?php

/**
 * Writes a release manifest (file fingerprints) from the installed code tree.
 *
 * Run it on an unmodified copy of a certified release to produce the manifest
 * that the US ONC certified-build check compares sites against.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Command;

use OpenEMR\Modules\Sentinel\Container;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\ReleaseManifest;
use OpenEMR\Modules\Sentinel\Scan\Scanner\CodeScanner;
use OpenEMR\Modules\Sentinel\Scan\WatchList;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ManifestCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('sentinel:manifest')
            ->setDescription('Write a release manifest of core file fingerprints for the certified-build check')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'File to write; defaults to the site manifests folder');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $c = Container::instance();
        $files = [];
        foreach ((new CodeScanner($c->projectDir()))->scan(new WatchList()) as $item) {
            $files[$item->key] = $item->hash;
        }
        $manifest = new ReleaseManifest($c->openemrVersion(), $c->clock()->now()->format(DATE_ATOM), $files);
        $target = $input->getOption('output');
        if (!is_string($target) || $target === '') {
            $dir = $c->manifestDirs()[0];
            if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
                $output->writeln('<error>Could not create ' . $dir . '</error>');
                return Command::FAILURE;
            }
            $target = $dir . '/' . ReleaseManifest::fileName($c->openemrVersion());
        }
        if (file_put_contents($target, $manifest->toJson()) === false) {
            $output->writeln('<error>Could not write ' . $target . '</error>');
            return Command::FAILURE;
        }
        $output->writeln(sprintf('Wrote %d file fingerprints for OpenEMR %s to %s', count($files), $c->openemrVersion(), $target));
        return Command::SUCCESS;
    }
}
