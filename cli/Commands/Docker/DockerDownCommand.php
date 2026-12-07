<?php

namespace App\Commands\Docker;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use App\ConsoleStyle;

class DockerDownCommand extends DockerCommand
{
    protected function configure()
    {
        parent::configure();
        
        $this
            ->setName('docker:down')
            ->setDescription('destroy docker setup.  stop containers, remove containers and networks. '
                . 'removes the env-specific volumes ' . self::SRC_VOLUME . ', ' . self::RUN_SRC_VOLUME . ' and '
                . self::FILES_VOLUME . ' (recreated on docker:up); all other named volumes persist')
            ->setHelp('')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        $io = new ConsoleStyle($input, $output);

        // inside devctl (aicoding), compose down would stop the container this process runs in
        if (getenv('DEVCTL_SKIP_SERVICES')) {
            $io->error('docker:down stops the container it runs in (devctl), run it on the host');
            return 1;
        }

        // --remove-orphans: also containers of modules no longer in the profile, they would keep the volumes
        // and networks below in use
        passthru($this->getComposeString() . ' down --remove-orphans', $result_code);
        if (0 !== $result_code) {
            return $result_code;
        }

        // env-specific volumes, removed so a second tine-dev env on this machine doesn't pick them up:
        // the tine20-src volumes are bound to this checkout (checkSrcVolume() refuses to start with a stale
        // one), tinefiles is orphaned without the DB (the DB data lives in the db container). All are
        // recreated on docker:up.
        $volumes = [self::SRC_VOLUME, self::RUN_SRC_VOLUME, self::FILES_VOLUME];
        foreach ($volumes as $volume) {
            $out = [];
            exec('docker volume rm ' . escapeshellarg($volume) . ' 2>&1', $out, $rmResult);
            if (0 === $rmResult) {
                $io->info("removed volume $volume");
            } elseif (false === strpos(implode("\n", $out), 'no such volume')) {
                // e.g. still in use by a container outside this compose project (docker run of ./console,
                // a stack started from another checkout)
                $io->warning("could not remove volume $volume: " . implode("\n", $out));
                $result_code = 1;
            }
        }

        return $result_code;
    }
}
