<?php

namespace App\Commands\Docker;

use App\Commands\BaseCommand;
use App\ConsoleStyle;
use App\Pullup;
use App\State;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class PullupMigrateCommand extends BaseCommand
{
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('pullup:migrate')
            ->setDescription('pullup.json -> pullup.yml: its composeFiles become the profile "default", the other'
                . ' settings apply to all profiles; pullup.json is renamed to pullup.json.bak')
            ->setHelp('see README "pullup.yml"');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $io = new ConsoleStyle($input, $output);
        try {
            (new Pullup($this->baseDir, new State($this->baseDir)))->migrate();
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());
            return 1;
        }
        $io->success('pullup.yml written, pullup.json renamed to pullup.json.bak');
        return 0;
    }
}
