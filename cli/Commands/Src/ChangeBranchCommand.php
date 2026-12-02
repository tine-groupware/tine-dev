<?php

namespace App\Commands\Src;

use \Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Input\InputOption;
use App\Commands\Docker\DockerWebpackRestartCommand;
use App\Commands\Tine\TineAwaitDbCommand;
use App\Commands\Tine\TineClearCacheCommand;
use App\Commands\Tine\TineCommand;
use App\ConsoleStyle;

class ChangeBranchCommand extends TineCommand {

    protected function configure()
    {
        parent::configure();

        $this->setName('src:changeBranch')
            ->setDescription('change dev branch in a running dev system')
            ->setHelp(<<<'HELP'
Applies the branch to the stack: images (pulled), submodules, composer install, npm install, restart of the
containers, cache clear. The dataset (table prefix) follows the profile setting "data" (see README "Datasets"):
mode branch (default) - the dataset of the branch, or the one selected with data:use; mode single - one dataset.

--reinstall drops the dataset and installs it again, --demodata (includes --reinstall) creates demo data after the
install - in every data mode. The profile settings data.reinstall / data.demodata turn them on by default (profile ai:
reinstall on every branch change).
HELP
            )
        ;
        $this->addOption(
            'git',
            'g',
            InputOption::VALUE_NONE,
            'run git checkout BRANCH (requires --branch option), submodules are updated anyway'
        );
        $this->addOption(
            'nonpm',
            null,
            InputOption::VALUE_NONE,
            'skip npm install'
        );
        $this->addOption('no-pull', null, InputOption::VALUE_NONE, 'do not pull the images (e.g. offline)');
        $this->addOption('reinstall', null, InputOption::VALUE_NONE,
            'drop the dataset and install it again (default: profile setting data.reinstall)');
        $this->addOption('demodata', null, InputOption::VALUE_NONE,
            'reinstall with demo data (default: profile setting data.demodata)');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        $io = new ConsoleStyle($input, $output);

        if ($input->getOption('git')) {
            if (! $input->getOption('branch')) {
                $io->error("use --branch BRANCH to select a branch");
                return 1;
            }
            $io->infoWithTime("git checkout {$this->branch}");

            passthru(self::git($this->srcDir) . 'checkout ' . escapeshellarg($this->branch), $result_code);
            if (0 !== $result_code) {
                $io->error("git checkout {$this->branch} failed");
                return 1;
            }
        }

        // also after a checkout without --git (by hand, or by an AI client which can't write .git/modules): the
        // submodule (icon-set) has to match the branch - url sync, update, self-heal, see ensureIconSet()
        if (!$this->ensureIconSet($io)) {
            return 1;
        }

        $data = $this->dataConfig();
        $demodata = $input->getOption('demodata') || !empty($data['demodata']);
        $reinstall = $demodata || $input->getOption('reinstall') || !empty($data['reinstall']);
        $io->info("Dataset: {$this->_getTablePrefix()} (data mode {$data['mode']}"
            . ($reinstall ? ', reinstall' . ($demodata ? ' with demo data' : '') : '') . ')');

        // new images with updates are pushed under the same tag, and another major branch might use other images
        if (!$input->getOption('no-pull')) {
            $this->pullImages($io);
        }

        // stop tine/web container to make sure DB PREFIX is correct & tine20_install is executed
        // restart/up is done in DockerWebpackRestartCommand

        $io->info('Stopping web container ...');
        $composeString = $this->getComposeString();
        passthru($composeString . " stop web");

        $io->infoWithTime('Running composer install ...');
        $composerCmd = new ComposerCommand();
        $a = new ArrayInput([]);
        $a->bind($composerCmd->getDefinition());
        $a->setArgument('cmd', 'install');
        // failing steps don't stop the others (the containers have to be started again), but the exit code
        $failed = [];
        if (0 !== ($composerCmd)->execute($a, $output)) {
            $failed[] = 'composer install';
        }

        if (! $input->getOption('nonpm') && 0 !== (new NpmInstallCommand())->execute($input, $output)) {
            $failed[] = 'npm install';
        }
        if (0 !== (new DockerWebpackRestartCommand())->execute($input, $output)) {
            $failed[] = 'webpack restart';
        }
        if ($reinstall && !$failed) {
            if (0 !== (new TineAwaitDbCommand())->execute($input, $output) || 0 !== $this->reinstall($io)) {
                $failed[] = 'reinstall';
            } elseif ($demodata && 0 !== $this->createDemodata($io)) {
                $failed[] = 'demodata';
            }
        }
        if (0 !== (new TineClearCacheCommand())->execute($input, $output)) {
            $failed[] = 'clear cache';
        }

        if ($failed) {
            $io->error('changeBranch failed: ' . implode(', ', $failed));
            return 1;
        }
        return 0;
    }
}
