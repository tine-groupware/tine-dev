<?php

namespace App\Commands\Src;

use App\ConsoleStyle;
use App\Commands\Docker\DockerCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ComposerCommand extends DockerCommand
{
    protected function configure()
    {
        $this
            ->setName('src:composer')
            ->setDescription('execute composer in tine20 src context')
            ->setHelp('')
            ->addArgument(
                'cmd',
                InputArgument::REQUIRED,
                'composer cmd to execute, like "require metaways/timezoneconverter"')
        ;

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        $io = new ConsoleStyle($input, $output);

        $localCacheDir = $this->cacheDir('composer-cache');

        shell_exec("mkdir -p $this->baseDir/data/composer");

        $env = $this->getComposeEnv();

        // NOTE: docker run instead of the compose services: they mount the source read-only (compose/src-volumes.yml).
        //       The GIT_CONFIG env vars set `safe.directory = *` to bypass Git's "dubious ownership" check
        //       on macOS, where Docker volume mounts trigger ownership mismatches between host and container user.
        //       COMPOSER_DISCARD_CHANGES=stash: packages installed from source (git, e.g. simplesamlphp) with local
        //       changes - e.g. after a branch change to another major - aborted composer without interaction, leaving
        //       vendor half updated; now their changes are stashed, the package updated, the changes applied again.
        $baseCmd = 'docker run --rm --user ' . self::hostUser() .
            ' -e COMPOSER_DISCARD_CHANGES=stash' .
            // git stash creates a commit, the container has no git identity
            ' -e GIT_AUTHOR_NAME=tine-dev -e GIT_AUTHOR_EMAIL=tine-dev@localhost' .
            ' -e GIT_COMMITTER_NAME=tine-dev -e GIT_COMMITTER_EMAIL=tine-dev@localhost' .
            ' -e GIT_CONFIG_COUNT=1' .
            ' -e GIT_CONFIG_KEY_0=safe.directory' .
            ' -e GIT_CONFIG_VALUE_0=\\*' .
            ' ' . $this->srcMount($io, 'tine20', '/usr/share/tine20') .
            ' ' . $this->srcMount($io, 'tests', '/usr/share/tests') .
            ' -v ' . $this->baseDir . '/data/composer:/.composer' .
            ' -v ' . $localCacheDir . ':/composercache' .
            ' ' . $env['WEB_IMAGE'] . ' sh -c "cd /usr/share/tine20;';
        $composerCmd = $baseCmd . ' composer config --global cache-dir /composercache; composer ' . $input->getArgument('cmd') . '"';
        passthru($composerCmd, $result_code);

        if (0 !== $result_code) {
            passthru($baseCmd . ' rm -rf ./vendor/simplesamlphp"');
            passthru($composerCmd, $result_code);
        }

        return $result_code;
    }
}
