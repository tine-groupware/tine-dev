<?php

namespace App\Commands;

use App\ConsoleStyle;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

class BaseCommand extends Command
{
    /**
     * @var string base dir of console project
     */
    protected $baseDir;

    /**
     * @var string src dir of tine project
     */
    protected $srcDir;

    /**
     * @var string src dir of tine application/server code
     */
    private $tineDir;

    /**
     * @var string src dir of tine application/server unittests
     */
    protected $unitTestsDir;

    /**
     * @var string current branch @see --branch option
     */
    protected $branch = 'main';

    protected $repo = 'https://github.com/tine-groupware/tine.git';

    protected array $config = [];

    protected function configure()
    {
        $this->baseDir = dirname(dirname(__DIR__));
        if (is_file($this->baseDir . '/cli/config.yml')) {
            $this->config = Yaml::parseFile($this->baseDir . '/cli/config.yml');
        }
        $this->srcDir = $this->baseDir . "/tine20";
        $this->tineDir = $this->srcDir . "/tine20";
        $this->unitTestsDir = $this->srcDir . "/tests/tine20";
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $io = new ConsoleStyle($input, $output);
        if ($input->hasOption('branch') && $input->getOption('branch')) {
            $this->branch = $input->getOption('branch');
        } else {
            // asks to clone tine if missing
            $this->getTineDir($io);
            // at the repo root - git in a sub dir would use a (planted) nested repo
            $this->branch = trim(shell_exec(self::git($this->srcDir) . 'rev-parse --abbrev-ref HEAD'));
        }
    }

    /**
     * git command for the repo in $dir that doesn't run code configured in the repo (the checkout is writable
     * for code running in the containers): no fsmonitor, no hooks. Filters, aliases etc. can only be defined in
     * .git/config, see README "AI coding clients" for protecting it.
     */
    public static function git(string $dir): string
    {
        return 'git -c core.fsmonitor=false -c core.hooksPath=/dev/null -c protocol.ext.allow=never -C '
            . escapeshellarg($dir) . ' ';
    }

    /**
     * uid:gid for containers writing to the checkout. TINE_DEV_USER overrides it for ./console running in a
     * container (devctl), where id -u is not the uid of the checkout owner.
     */
    public static function hostUser(): string
    {
        return getenv('TINE_DEV_USER') ?: trim(shell_exec('id -u')) . ':' . trim(shell_exec('id -g'));
    }

    /**
     * TINE_DEV_MACOS=1/0 overrides it for ./console running in a container (devctl: Linux)
     */
    public static function isMacOs(): bool
    {
        $override = getenv('TINE_DEV_MACOS');
        if ($override !== false && $override !== '') {
            return $override === '1';
        }
        return PHP_OS_FAMILY === 'Darwin';
    }

    /**
     * TINE_DEV_ARM64=1/0 overrides it for ./console running in a container (uname: aarch64 instead of arm64)
     */
    public static function isArm64(): bool
    {
        $override = getenv('TINE_DEV_ARM64');
        if ($override !== false && $override !== '') {
            return $override === '1';
        }
        return (bool)stristr((string)shell_exec('uname -a'), 'arm64');
    }

    /**
     * cache dir in tine-dev/data, the host caches (~/.npm etc.) must not be writable for code of the checkout
     */
    public function cacheDir(string $name): string
    {
        $dir = $this->baseDir . "/data/$name";
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        return $dir;
    }

    public function getTineDir($io)
    {
        if (!is_file("{$this->tineDir}/tine20.php")) {
            $io->infoWithTime('Checking if tine20 exists ...');
            $input = $io->choice('tine20 dir is not linked. Should it be cloned?', ['yes', 'no', 'ignore'], 'yes');

            switch ($input) {
                case 'yes':
                    system('git clone ' . $this->repo . ' tine20 2>&1', $retval);
                    if ($retval === 0) {
                        $io->success('tine cloned successfully');
                    } else {
                        $io->error('failed to clone tine');
                        exit;
                    }
                    $io->infoWithTime('tine cloned, now checking out your branch and installing php and npm dependencies');
                    break;

                case 'no':
                    $io->notice('link tine20 dir: ln -s /path/to/tine/repo tine20');
                    exit;

                case 'ignore':
                    $io->text('Ignore');
                    break;
            }
        }
        return $this->tineDir;
    }
}
