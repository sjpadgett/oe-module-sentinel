<?php

/**
 * Console command: run readiness checks for the enabled modes.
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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ReadinessCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('sentinel:readiness')
            ->setDescription('Run the readiness checks for each enabled Sentinel mode');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $container = Container::instance();
        foreach ($container->modes() as $mode) {
            $output->writeln('<info>' . $mode->id()->label() . '</info>');
            $table = new Table($output);
            $table->setHeaders(['ID', 'Area', 'Check', 'Status', 'Detail']);
            foreach ($container->readiness()->run($mode) as $row) {
                $table->addRow([$row['check']->id, $row['check']->area, $row['check']->title, $row['result']->status->label(), $row['result']->detail]);
            }
            $table->render();
        }
        return Command::SUCCESS;
    }
}
