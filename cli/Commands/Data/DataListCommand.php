<?php

namespace App\Commands\Data;

use App\Commands\Tine\TineCommand;
use App\ConsoleStyle;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class DataListCommand extends TineCommand
{
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('data:list')
            ->setDescription('list the datasets (table prefixes) in the db, the active one marked with *')
            ->setHelp('see README "Datasets"');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        $io = new ConsoleStyle($input, $output);

        $datasets = $this->datasets();
        if ($datasets === null) {
            $io->error("database not reachable: {$this->dbError}");
            return 1;
        }
        $active = $this->_getTablePrefix();
        $rows = [];
        foreach ($datasets as $prefix => $info) {
            $rows[] = [($prefix === $active ? '* ' : '  ') . rtrim($prefix, '_'), $prefix, $info['tables'],
                $info['mb']];
        }
        if (!isset($datasets[$active])) {
            $rows[] = ['* ' . rtrim($active, '_'), $active, 'not installed', ''];
        }
        $io->table(['dataset', 'table prefix', 'tables', 'MB'], $rows);

        $data = $this->dataConfig();
        $selected = $this->state()->get('dataset');
        $io->text("data mode {$data['mode']}" . ($data['mode'] === 'single' ? ''
            : ($selected !== null ? ", selected with data:use: $selected" : ', dataset of the branch')));
        return 0;
    }
}
