<?php

namespace App\Commands\Data;

use App\Commands\Tine\TineCommand;
use App\ConsoleStyle;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class DataDropCommand extends TineCommand
{
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('data:drop')
            ->setDescription('drop datasets: the tables of the table prefix, its files dir and its redis keys')
            ->setHelp('see data:list for the datasets, README "Datasets"')
            ->addArgument('names', InputArgument::REQUIRED | InputArgument::IS_ARRAY,
                'names of the datasets (table prefix without "_")')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'don\'t ask');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        $io = new ConsoleStyle($input, $output);

        $prefixes = [];
        foreach ($input->getArgument('names') as $name) {
            $prefix = rtrim($name, '_') . '_';
            if (!self::validPrefix($prefix)) {
                $io->error("invalid dataset name '$name'");
                return 1;
            }
            $prefixes[] = $prefix;
        }
        return self::dropDatasets($this, $io, $prefixes, (bool)$input->getOption('force'));
    }

    /**
     * asks (unless $force) and drops the datasets
     */
    public static function dropDatasets(TineCommand $cmd, ConsoleStyle $io, array $prefixes, bool $force): int
    {
        if (!$prefixes) {
            $io->info('no datasets to drop');
            return 0;
        }
        $active = in_array($cmd->_getTablePrefix(), $prefixes, true) ? " (the active one: {$cmd->_getTablePrefix()})" : '';
        $question = 'drop the datasets ' . implode(', ', $prefixes) . "$active?";
        if (!$force && !$io->confirm($question, false)) {
            $io->info('nothing dropped (without interaction: --force)');
            return 1;
        }
        $failed = 0;
        foreach ($prefixes as $prefix) {
            $io->infoWithTime("Dropping the dataset $prefix ...");
            $failed += $cmd->dropDataset($io, $prefix) === 0 ? 0 : 1;
        }
        return $failed ? 1 : 0;
    }
}
