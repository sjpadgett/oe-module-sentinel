<?php

/**
 * Console command: what upgrading to a release would change, and which rules it triggers.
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
use OpenEMR\Modules\Sentinel\Upgrade\ManifestException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ImpactCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('sentinel:impact')
            ->setDescription('Show what upgrading to a release would change, from its release manifest')
            ->addOption('target', 't', InputOption::VALUE_REQUIRED, 'Target OpenEMR version, e.g. 8.2.0')
            ->addOption('create-findings', null, InputOption::VALUE_NONE, 'Raise pre-upgrade findings for review');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $target = $input->getOption('target');
        if (!is_string($target) || $target === '') {
            $output->writeln('<error>Give the target version with --target</error>');
            return Command::INVALID;
        }
        $c = Container::instance();
        $now = $c->clock()->now();
        try {
            $report = $c->upgradeService()->report($target, $now);
        } catch (ManifestException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $output->writeln(sprintf('Upgrade %s -> %s%s', $report->installedVersion, $report->targetVersion, $report->targetSignedBy !== null ? ' (manifest signed by ' . $report->targetSignedBy . ')' : ' (manifest NOT signed by a trusted key)'));
        $output->writeln(sprintf(
            'Core files: %d modified, %d added, %d removed; %d not covered by any rule',
            $report->fileCounts['modified'],
            $report->fileCounts['added'],
            $report->fileCounts['removed'],
            $report->unmatchedFiles,
        ));
        if (!$report->baseAvailable) {
            $output->writeln(sprintf('<comment>No manifest for the installed %s: local changes cannot be told apart from the release.</comment>', $report->installedVersion));
        } else {
            $output->writeln(sprintf('Local changes: %d; replaced by the upgrade: %d', count($report->localChanges), count($report->conflicts)));
            foreach ($report->conflicts as $path) {
                $output->writeln('  will be overwritten: ' . $path);
            }
        }
        $output->writeln(sprintf('Database upgrade scripts: %s', $report->scripts === [] ? 'none' : implode(', ', $report->scripts)));
        $output->writeln('');
        foreach ($report->byHazardArea() as $area => $hits) {
            $output->writeln(sprintf('%s (%d)', $area, count($hits)));
            foreach ($hits as $hit) {
                if ($hit->rule->fallback) {
                    continue; // counted by directory below
                }
                $output->writeln(sprintf(
                    '  %-18s %-8s %s%s%s',
                    $hit->rule->id,
                    $hit->change->kind->value,
                    $hit->change->key,
                    $hit->script === '' ? '' : '  [' . $hit->script . ']',
                    $hit->criteria === [] ? '' : '  ' . implode(' ', $hit->criteria),
                ));
            }
        }
        foreach ($report->unclassified() as $group) {
            $output->writeln(sprintf('  %-18s %s  %d file(s)', $group['rule']->id, $group['directory'], $group['files']));
        }
        if ($report->hits === []) {
            $output->writeln('No approved rule is triggered by this upgrade.');
        }

        if ($input->getOption('create-findings') === true) {
            $counts = $c->upgradeService()->raiseFindings($report, $now);
            $output->writeln('');
            $output->writeln(sprintf(
                'Pre-upgrade findings: %d raised, %d already open, %d not raised because the upgrade names a whole list, layout or code directory',
                $counts['created'],
                $counts['existing'],
                $counts['broad'],
            ));
        }
        return Command::SUCCESS;
    }
}
