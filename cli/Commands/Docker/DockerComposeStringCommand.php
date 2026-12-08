<?php

namespace App\Commands\Docker;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class DockerComposeStringCommand extends DockerCommand
{
    protected function configure()
    {
        parent::configure();
        
        $this
            ->setName('docker:composestring')
            ->setDescription('prints the docker compose command of the profile (compose files, env) for own compose'
                . ' commands: eval "$(./console docker:composestring) ps"')
            ->setHelp('')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        echo($this->getComposeString());

        return 0;
    }
}

