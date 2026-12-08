<?php

/**
 * Writes a release manifest from the installed code tree: the fingerprint of
 * every core file, and what each database upgrade script changes.
 *
 * Run it on an unmodified copy of a release. bin/build-manifest.php does the
 * same without OpenEMR running, for CI.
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
use OpenEMR\Modules\Sentinel\Upgrade\ManifestBuilder;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestSignature;
use OpenEMR\Modules\Sentinel\Upgrade\ReleaseManifest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ManifestCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('sentinel:manifest')
            ->setDescription('Write a release manifest (core file fingerprints and upgrade script changes) from this install')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'File to write; defaults to the site manifests folder')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Where the code came from, recorded in the manifest', '')
            ->addOption('sign-key', null, InputOption::VALUE_REQUIRED, 'Secret key file (from bin/manifest-key.php) to sign the manifest with; its .pub must be in the site keys folder for the site to trust it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $c = Container::instance();
        $source = $input->getOption('source');
        $manifest = (new ManifestBuilder())->build($c->projectDir(), $c->clock()->now()->format(DATE_ATOM), is_string($source) ? $source : '');
        $keyFile = $input->getOption('sign-key');
        if (is_string($keyFile) && $keyFile !== '') {
            $keyText = file_get_contents($keyFile);
            if ($keyText === false) {
                $output->writeln('<error>Could not read ' . $keyFile . '</error>');
                return Command::FAILURE;
            }
            $secretKey = ManifestSignature::secretKey($keyText);
            $manifest = $manifest->signedWith($secretKey);
            sodium_memzero($secretKey);
        }
        $target = $input->getOption('output');
        if (!is_string($target) || $target === '') {
            $dir = $c->manifestDirs()[0];
            if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
                $output->writeln('<error>Could not create ' . $dir . '</error>');
                return Command::FAILURE;
            }
            $target = $dir . '/' . ReleaseManifest::fileName($manifest->openemrVersion);
        }
        if (file_put_contents($target, $manifest->toJson()) === false) {
            $output->writeln('<error>Could not write ' . $target . '</error>');
            return Command::FAILURE;
        }
        $output->writeln(sprintf(
            'Wrote %d file fingerprints and %d upgrade scripts for OpenEMR %s to %s (%s)',
            count($manifest->files),
            count($manifest->upgradeScripts),
            $manifest->openemrVersion,
            $target,
            $manifest->signature === null ? 'unsigned: used for impact reports only, not the certified-build check' : 'signed by key ' . $manifest->signature->keyId,
        ));
        return Command::SUCCESS;
    }
}
