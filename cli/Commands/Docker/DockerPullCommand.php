<?php

namespace App\Commands\Docker;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use App\ConsoleStyle;
//use Symfony\Component\Process\Process;

class DockerPullCommand extends DockerCommand
{
    
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('docker:pull')
            ->setDescription('pull docker images')
            ->setHelp('')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);

        /*
         * this needs symfony update first
         * https://github.com/symfony/symfony/issues/44821
         $process = new Process(array_merge($this->getComposeArray(), ['pull']));
        $process->setPassMode(true);

        $process->run();

        return $process->getExitCode();*/

        $cmd = $this->getComposeString() . ' pull';

        // The monitor image is built locally (docker:buildmonitor) and exists in no registry,
        // so it must be excluded from the pull.
        if ($this->active('monitor')) {
            $rawServices = trim((string)shell_exec($this->getComposeString() . ' config --services 2>/dev/null'));
            $services = array_filter(array_map('trim', explode("\n", $rawServices)));
            $services = array_diff($services, ['monitor']);
            if (count($services) > 0) {
                $cmd .= ' ' . implode(' ', $services);
            }
        }

        $io = new ConsoleStyle($input, $output);
        $io->infoWithTime("Running: $cmd");
        passthru($cmd, $result_code);
        return $result_code;
    }
}

