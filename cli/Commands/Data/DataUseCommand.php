<?php

namespace App\Commands\Data;

use App\Commands\Tine\TineCommand;
use App\ConsoleStyle;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class DataUseCommand extends TineCommand
{
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('data:use')
            ->setDescription('select the dataset (table prefix) by name - e.g. of a customer or a feature - for all'
                . ' branches, and recreate the containers')
            ->setHelp(<<<'HELP'
The name is the table prefix without "_" (letters, digits, at most 9 chars), it is kept until data:use selects another one.
--reset goes back to the dataset of the branch (the default). A dataset not installed yet needs ./console tine:install.
Only for data mode branch: in data mode single (profile setting data.mode) there is only one dataset.
HELP
            )
            ->addArgument('name', InputArgument::OPTIONAL, 'name of the dataset')
            ->addOption('reset', null, InputOption::VALUE_NONE, 'use the dataset of the branch again');
    }

    protected function beforeInitCompose(InputInterface $input, ConsoleStyle $io): void
    {
        if ($this->dataConfig()['mode'] === 'single') {
            $io->error("data mode single ({$this->configName()}): there is only one dataset");
            exit(1);
        }
        $name = (string)$input->getArgument('name');
        if ($input->getOption('reset') === ($name !== '')) {
            $io->error('either a name or --reset');
            exit(1);
        }
        if ($name !== '' && !self::validDatasetName($name)) {
            $io->error("invalid name '$name': letters, digits, at most 9 chars");
            exit(1);
        }
        $this->state()->set('dataset', $name !== '' ? $name : null);
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        $io = new ConsoleStyle($input, $output);

        $prefix = $this->_getTablePrefix();
        $io->info("Dataset: $prefix");

        // the table prefix is in the env of web (and of the worker)
        $this->assertSafeMounts($io);
        passthru($this->getComposeString() . ' up -d' . $this->upServices(), $result_code);
        if (0 !== $result_code) {
            return $result_code;
        }
        $this->prepareAiLogs($io);

        $datasets = $this->datasets();
        if ($datasets !== null && !isset($datasets[$prefix])) {
            $io->note("dataset $prefix is not installed: ./console tine:install (and tine:demodata)");
        }
        return 0;
    }
}
