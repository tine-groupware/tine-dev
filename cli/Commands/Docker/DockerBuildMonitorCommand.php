<?php

namespace App\Commands\Docker;

use App\ConsoleStyle;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class DockerBuildMonitorCommand extends DockerCommand
{
    public const string MONITOR_IMAGE = 'tine-dev-monitor:local';

    // The monitor image is independent of the tine branch
    protected $skipBranchOption = true;

    protected function configure()
    {
        parent::configure();

        $this
            ->setName('docker:buildmonitor')
            ->setDescription('build the local monitor image ' . self::MONITOR_IMAGE . ' (used by compose/monitor.yml)')
            ->setHelp('')
        ;
    }

    public static function imageExists(): bool
    {
        exec('docker image inspect ' . self::MONITOR_IMAGE . ' 2>/dev/null', $null, $result_code);
        return $result_code === 0;
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        $io = new ConsoleStyle($input, $output);

        // Build context is the tine20 checkout (srcDir), which contains tests/e2etests
        // (package.json + lock pin the Chrome version baked into the image).
        $io->infoWithTime('Building monitor image ' . self::MONITOR_IMAGE . ' (context: ' . $this->srcDir . ') ...');
        passthru('docker build -f dockerfiles/monitor/Dockerfile -t ' . self::MONITOR_IMAGE . ' ' . $this->srcDir, $result_code);

        if (0 === $result_code) {
            $io->success('monitor image built');
        }

        return $result_code;
    }
}
