<?php

/**
 * Console command: run a Sentinel scan now.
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
use OpenEMR\Modules\Sentinel\Domain\ScanTrigger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ScanCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('sentinel:scan')
            ->setDescription('Scan watched code and configuration for clinically relevant changes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $summary = Container::instance()->scanService()->run(ScanTrigger::Manual);
        if ($summary === null) {
            $output->writeln('<comment>Another scan is running; try again shortly.</comment>');
            return Command::FAILURE;
        }
        $output->writeln(sprintf(
            'Scanned %d items. %d scope(s) recorded for the first time, %d change(s), %d new finding(s).',
            $summary->itemsScanned,
            $summary->scopesInitialised,
            $summary->changesFound,
            $summary->findingsRaised,
        ));
        return Command::SUCCESS;
    }
}
