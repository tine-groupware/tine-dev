<?php

namespace App\Commands\Src;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use App\ConsoleStyle;
use App\Commands\Docker\DockerCommand;

class NpmInstallCommand extends DockerCommand
{
    protected function configure() {
        $this
            ->setName('src:npminstall')
            ->setDescription('install npm dependencies')
            ->setHelp(<<<'HELP'
node_modules are kept per major branch ("slots" in <git dir of the tine checkout>/tine-dev/node_modules): switching to
another major moves node_modules of the checkout into the slot of its major and the slot of the new major into the
checkout (two renames), npm then applies the differences of the branch. See README "node_modules per major branch".
HELP
            )
        ;

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        $io = new ConsoleStyle($input, $output);

        if (!in_array('compose/webpack.yml', $this->composeFiles)) {
            return 0;
        }

        $key = self::cacheKey($this->srcDir, $this->branch, $this->config);
        $io->infoWithTime("Running npm install (node_modules of $key) ...");
        if (0 !== $this->switchSlot($io, $key)) {
            return 1;
        }

        $jsMount = $this->srcMount($io, 'tine20/Tinebase/js', '/usr/share/tine20/Tinebase/js');
        $result_code = $this->runNpmInstall($jsMount);
        if (0 !== $result_code && $this->removeNpmLeftovers()) {
            $io->warning('npm failed, node_modules had leftovers of an interrupted npm run (ENOTEMPTY) - removed them,'
                . ' running npm again');
            $result_code = $this->runNpmInstall($jsMount);
        }
        if (0 !== $result_code) {
            $io->error("npm prune failed with code $result_code");
            return $result_code;
        }
        $io->infoWithTime('npm install finished');
        return 0;
    }

    /**
     * the key of the node_modules slots: the major branch (feature branches use the node_modules of the major branch
     * they will be merged into, npm install applies their differences), tine20.npminstall.branchmatrix of
     * cli/config.yml overrides it per branch
     */
    public static function cacheKey(string $srcDir, string $branch, array $config): string
    {
        return $config['tine20']['npminstall']['branchmatrix'][$branch]
            ?? self::findMajorBranch($srcDir, $branch) ?? $branch;
    }

    /**
     * Puts the node_modules of $key into the checkout. Slots: <slots dir>/<key>, <slots dir>/current names the key of
     * node_modules in the checkout. Renames on the same file system - no copy of ~60000 files, no writes:
     *
     * - another key in the checkout: it goes into its slot, the slot of $key into the checkout
     * - no slot for $key yet: node_modules of the checkout become the ones of $key (npm applies the differences), the
     *   former key keeps a copy of them (once)
     * - node_modules of unknown origin (before slots): they become the ones of $key, or - if $key has a slot - they
     *   are moved to <slots dir>/unknown (cleanup removes it)
     */
    protected function switchSlot(ConsoleStyle $io, string $key): int
    {
        $dir = $this->getSrcRoot() . '/tine20/Tinebase/js/node_modules';
        $slots = $this->npmSlotsDir($io);
        if ($slots === null) {
            return 1;
        }
        if (is_link($dir)) {
            $io->error("$dir is a symlink");
            return 1;
        }
        $name = str_replace('/', '_', $key);
        $current = is_file("$slots/current") ? trim((string)file_get_contents("$slots/current")) : '';
        $slot = "$slots/$name";
        if ($current === $name && is_dir($dir)) {
            return 0;
        }

        if (is_dir($dir) && $current !== '' && $current !== $name) {
            $park = "$slots/$current";
            self::removeTree($park);
            if (!is_dir($slot) || is_link($slot)) {
                $io->infoWithTime("no node_modules of $name yet: they start with the ones of $current, copying them"
                    . " for $current (once) ...");
                passthru('cp -a ' . escapeshellarg($dir) . ' ' . escapeshellarg($park), $result_code);
                if (0 !== $result_code) {
                    // not fatal: only the slot of $current is missing, npm applies the differences next time
                    $io->warning("can't copy $dir to $park, no node_modules slot for $current");
                    self::removeTree($park);
                }
            } elseif (!@rename($dir, $park)) {
                $io->error("moving $dir to $park failed (the slots have to be on the same file system)");
                return 1;
            } else {
                $io->info("node_modules of $current -> slot");
            }
        }

        if (is_dir($slot) && !is_link($slot)) {
            if (is_dir($dir)) {
                // unknown origin (no current): keep it out of the way
                self::removeTree("$slots/unknown");
                if (!@rename($dir, "$slots/unknown")) {
                    $io->error("moving $dir to $slots/unknown failed");
                    return 1;
                }
            }
            if (!@rename($slot, $dir)) {
                $io->error("moving $slot to $dir failed (the slots have to be on the same file system)");
                return 1;
            }
            $io->info("node_modules of $name from its slot");
        }

        // before npm: if it fails, node_modules belong to $name anyway
        file_put_contents("$slots/current", "$name\n");
        return 0;
    }

    /**
     * npm fails with ENOTEMPTY on the dirs it leaves in node_modules when it is interrupted (.<package>-<8 chars>, also
     * in @scope dirs): removes them
     *
     * @return bool there were some
     */
    protected function removeNpmLeftovers(): bool
    {
        $nodeModules = $this->getSrcRoot() . '/tine20/Tinebase/js/node_modules';
        if (is_link($nodeModules) || !is_dir($nodeModules)) {
            return false;
        }
        $found = false;
        $dirs = [$nodeModules];
        foreach (scandir($nodeModules) ?: [] as $entry) {
            if ($entry[0] === '@' && is_dir("$nodeModules/$entry") && !is_link("$nodeModules/$entry")) {
                $dirs[] = "$nodeModules/$entry";
            }
        }
        foreach ($dirs as $dir) {
            foreach (scandir($dir) ?: [] as $entry) {
                if (preg_match('/^\.[^.].*-[A-Za-z0-9]{8}$/', $entry)) {
                    self::removeTree("$dir/$entry");
                    $found = true;
                }
            }
        }
        return $found;
    }

    /**
     * @param string $jsMount docker run option mounting the dir to install into at /usr/share/tine20/Tinebase/js
     */
    public function runNpmInstall(string $jsMount): int
    {
        $env = $this->getComposeEnv();

        $localCacheDir = $this->cacheDir('npm-cache');

        // NOTE: we can't use getComposeCommand here as mutagen has a ro filesystem and even if we skip mutagen here
        //       it runs in the existing node container with ro filesystem (well we could kill the node-container but
        //       this tradeoff seems to big
        passthru("docker run --rm \
            --user " . self::hostUser() . " \
            -v $localCacheDir:/.npm \
            $jsMount \
            {$env['WEBPACK_IMAGE']} \
            sh -c 'cd /usr/share/tine20/Tinebase/js && npm prune --no-optional --ignore-scripts'", $result_code); // --loglevel verbose
        $this->cleanupNpmTmp();
        return $result_code;
    }
}
