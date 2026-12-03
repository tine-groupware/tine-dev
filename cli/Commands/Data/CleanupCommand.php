<?php

namespace App\Commands\Data;

use App\Commands\Tine\TineCommand;
use App\ConsoleStyle;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class CleanupCommand extends TineCommand
{
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('cleanup')
            ->setDescription('remove datasets and dependency caches no longer needed')
            ->setHelp(<<<'HELP'
--data    drops all datasets (tables, files dir, redis keys of a table prefix) except the active one
--caches  removes the node_modules of the other major branches (slots, see src:npminstall) and the caches from
          before the slots (cache/node_modules_*, vendor slots)
Without --data / --caches: both. --all: also the active dataset and the download caches of npm and composer
(data/npm-cache, data/composer-cache). Docker images and volumes stay, see scripts/fresh-dev.sh.
HELP
            )
            ->addOption('data', null, InputOption::VALUE_NONE, 'datasets')
            ->addOption('caches', null, InputOption::VALUE_NONE, 'dependency caches')
            ->addOption('all', null, InputOption::VALUE_NONE, 'also the active dataset / cache and the download caches')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'don\'t ask');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        $io = new ConsoleStyle($input, $output);

        $both = !$input->getOption('data') && !$input->getOption('caches');
        $all = (bool)$input->getOption('all');
        $force = (bool)$input->getOption('force');
        $result = 0;

        if ($both || $input->getOption('caches')) {
            $result |= $this->cleanupCaches($io, $all, $force);
        }

        if ($both || $input->getOption('data')) {
            $datasets = $this->datasets();
            if ($datasets === null) {
                $io->error("database not reachable: {$this->dbError}");
                return 1;
            }
            $prefixes = array_filter(array_keys($datasets),
                fn($p) => self::validPrefix($p) && ($all || $p !== $this->_getTablePrefix()));
            $result |= DataDropCommand::dropDatasets($this, $io, array_values($prefixes), $force);
        }
        return $result;
    }

    protected function cleanupCaches(ConsoleStyle $io, bool $all, bool $force): int
    {
        $dirs = [];
        // node_modules of the other majors (the ones of the current major are in the checkout)
        $slots = $this->npmSlotsDir($io, false);
        foreach ($slots === null ? [] : (scandir($slots) ?: []) as $entry) {
            if (!in_array($entry, ['.', '..', 'current'], true)) {
                $dirs[] = "$slots/$entry";
            }
        }
        // from before the slots: node_modules caches of strategy synced, vendor slots of tine-dev!185
        foreach (glob($this->baseDir . '/cache/node_modules_*', GLOB_ONLYDIR) ?: [] as $dir) {
            $dirs[] = $dir;
        }
        if ($slots !== null && is_dir(dirname($slots) . '/vendor') && !is_link(dirname($slots) . '/vendor')) {
            $dirs[] = dirname($slots) . '/vendor';
        }
        if ($all) {
            foreach (['npm-cache', 'composer-cache'] as $name) {
                if (is_dir($this->baseDir . "/data/$name")) {
                    $dirs[] = $this->baseDir . "/data/$name";
                }
            }
        }
        if (!$dirs) {
            $io->info('no caches to remove');
            return 0;
        }
        if (!$force && !$io->confirm('remove ' . implode(', ', $dirs) . '?', false)) {
            $io->info('nothing removed (without interaction: --force)');
            return 1;
        }
        foreach ($dirs as $dir) {
            $io->infoWithTime("Removing $dir ...");
            // without following symlinks (the slots are in the checkout, writable for code running in the containers)
            self::removeTree($dir);
        }
        return 0;
    }
}
