<?php

namespace App\Commands\Tine;

use App\Commands\Docker\DockerCommand;
use App\ConsoleStyle;

class TineCommand extends DockerCommand
{
    public function mailstackInit($io)
    {
        $io->infoWithTime("Initializing mailstack ...");

        $out = system($this->getComposeString() . ' run --rm mailstack init');

        if ('' == $out) {
            $io->success("mailstack init successful");
            return 0;
        }
        return 1;
    }

    public function mailstackReset($io)
    {
        $io->infoWithTime("Resetting mailstack ...");

        $out = system($this->getComposeString() . ' run --rm mailstack reset');

        if ('' == $out) {
            $io->success("mailstack reset successful");
            return 0;
        }
        return 1;
    }

    public function setupCli($cmd)
    {
        passthru($this->getComposeString()
            . ' exec --user tine20 web sh -c "cd /usr/share/tine20/ && php setup.php ' . $cmd . '"', $result_code);

        return $result_code;
    }

    public function tineCli($cmd)
    {
        //--config \$TINE20_CONFIG_PATH
        passthru($this->getComposeString()
            . ' exec --user tine20 web sh -c "cd /usr/share/tine20/ && php tine20.php ' . $cmd . '"', $result_code);

        return $result_code;
    }

    public function tineInstall($io, $inputOptions) {       
        if(empty($inputOptions)) {
            if ($this->active('mailstack') || $this->active('mailstack-mac')) {
                $this->mailstackInit($io);
                $this->mailstackReset($io);
            }
    
            passthru($this->getComposeString() . ' exec -T cache sh -c "redis-cli flushall"', $result_code);
            $io->infoWithTime("Installing tine ...");
            passthru($this->getComposeString() . ' exec -T web tine20_install', $result_code);
        } else {
            passthru($this->getComposeString() . ' exec --user tine20 -T web sh -c "cd tine20 && php setup.php --install "'
                . implode(" ", $inputOptions), $result_code);
        }

        if (0 !== $result_code) {
            $io->error('Install tine failed!');
            return $result_code;
        }

        if (file_exists('tine20/scripts/postInstallDocker.sh')) {
            $io->infoWithTime("Running postInstallDocker.sh ... ");
            passthru($this->getComposeString()
                . ' exec -T web sh -c "/usr/share/scripts/postInstallDocker.sh"', $result_code);
        }

        if ($this->active('broadcasthub') || $this->active('broadcasthub-dev')) {
            // Key authTokenChanels needs to be set in config,
            // table tine20_auth_token will be created:
            //    'authTokenChanels' => [
            //        'records' => [
            //            'name' => 'broadcasthub'
            //        ],
            //    ],
            // setup.php --add_auth_token was removed in 2026.11 (tine 619039c7f29), only call it where it exists
            exec($this->getComposeString() . ' exec --user tine20 -T web sh -c "cd tine20 && php setup.php --help" 2>/dev/null', $help);
            if (str_contains(implode("\n", $help), '--add_auth_token')) {
                passthru($this->getComposeString() . ' exec --user tine20 -T web sh -c "cd tine20 && php setup.php --add_auth_token -- user=tine20admin id=longlongid auth_token=longlongtoken valid_until=' . date('Y-m-d', strtotime('+1 year', time())) . ' channels=broadcasthub"', $result_code);
            } else {
                $io->info('broadcasthub: setup.php of this branch has no --add_auth_token, no auth token "longlongtoken" created (see README "Add tine Broadcasthub")');
            }
        }

        return $result_code;
    }

    public function tineUninstall($io, ?array $inputOptions) {
        passthru($this->getComposeString() . ' exec -T --user tine20 web sh -c "cd /usr/share/tine20 && php setup.php --uninstall "'
            . implode(" ", $inputOptions ?? []), $result_code);

        if ($this->active('mailstack') || $this->active('mailstack-mac')) {
            if (empty($inputOptions)) {
                $this->mailstackReset($io);
            } else {
                $io->success("skipping mailstack reset - uninstall options set");
            }
        }

        return $result_code;
    }

    /**
     * drop the dataset of the table prefix and install it again (dropping the tables takes < 1s,
     * setup.php --uninstall 7 - 14s)
     */
    public function reinstall(ConsoleStyle $io): int
    {
        $prefix = $this->_getTablePrefix();
        $io->infoWithTime("Dropping the dataset $prefix ...");
        if (0 !== $this->dropDataset($io, $prefix)) {
            $io->warning('dropping the dataset failed, uninstalling tine');
            $result_code = $this->tineUninstall($io, null);
            if (0 !== $result_code) {
                return $result_code;
            }
        }
        return $this->tineInstall($io, null);
    }

    public function createDemodata(ConsoleStyle $io): int
    {
        $io->infoWithTime('Creating demo data ...');
        return $this->tineCli('--method Tinebase.createAllDemoData  --username=\$TINE20_LOGIN_USERNAME --password=\$TINE20_LOGIN_PASSWORD');
    }

    /**
     * drop a dataset: the tables of the prefix (one statement), its files dir and its redis keys
     */
    public function dropDataset(ConsoleStyle $io, string $prefix): int
    {
        if (!self::validPrefix($prefix)) {
            $io->error("invalid table prefix '$prefix'");
            return 1;
        }
        $tables = $this->prefixTables($prefix);
        if ($tables === null) {
            $io->error("database not reachable: {$this->dbError}");
            return 1;
        }
        if ($tables && null === $this->dbQuery('SET FOREIGN_KEY_CHECKS = 0; DROP TABLE '
                . implode(', ', array_map(fn($t) => "`$t`", $tables)) . ';')) {
            $io->error("dropping the tables of $prefix failed: {$this->dbError}");
            return 1;
        }
        // validPrefix(): never empty, no "/" or ".."
        passthru($this->getComposeString() . ' exec -T web rm -rf ' . escapeshellarg("/var/lib/tine20/files/$prefix"),
            $result_code);
        if (0 !== $result_code) {
            $io->warning("could not remove the files dir of $prefix (web not running?)");
        }
        // TINE20_CACHING_REDIS_PREFIX is the table prefix
        passthru($this->getComposeString() . ' exec -T cache sh -c '
            . escapeshellarg('redis-cli --scan --pattern "$1*" | xargs -r redis-cli del > /dev/null') . ' sh '
            . escapeshellarg($prefix), $result_code);
        if (0 !== $result_code) {
            $io->warning("could not remove the redis keys of $prefix (cache not running?)");
        }
        return 0;
    }

    /**
     * the datasets in the db: table prefixes with the table <prefix>applications - the db has other tables too (e.g.
     * dovecot_*, acct_* of the mailstack), they are no datasets. A broken install without that table is not listed,
     * data:drop drops it by name.
     *
     * @return array<string, array{tables: int, mb: float}>|null table prefix => tables, MB; null: db not reachable
     */
    public function datasets(): ?array
    {
        $rows = $this->dbQuery("SELECT SUBSTRING_INDEX(table_name, '_', 1), COUNT(*),"
            . " ROUND(SUM(data_length + index_length) / 1048576, 1)"
            . " FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE '%\\_%'"
            . " GROUP BY 1"
            . " HAVING SUM(table_name = CONCAT(SUBSTRING_INDEX(table_name, '_', 1), '_applications')) > 0 ORDER BY 1");
        if ($rows === null) {
            return null;
        }
        $datasets = [];
        foreach ($rows as [$name, $tables, $mb]) {
            $datasets["{$name}_"] = ['tables' => (int)$tables, 'mb' => (float)$mb];
        }
        return $datasets;
    }

    /** @var string error of the last dbQuery() */
    protected string $dbError = '';

    public static function validPrefix(string $prefix): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9]+_$/', $prefix);
    }

    protected static function sqlString(string $value): string
    {
        return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $value) . "'";
    }

    /**
     * the mariadb / mysql client in the db container as root, the passwords stay in the container
     */
    protected function dbCommand(): string
    {
        $cmd = 'exec $(command -v mariadb || command -v mysql) -uroot -p"$MYSQL_ROOT_PASSWORD" -N -B "$MYSQL_DATABASE"';
        return $this->getComposeString() . ' exec -T db sh -c ' . escapeshellarg($cmd);
    }

    /**
     * @return string[][]|null rows, null on error (see $dbError)
     */
    protected function dbQuery(string $sql): ?array
    {
        $proc = proc_open($this->dbCommand(), [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            $this->dbError = 'proc_open failed';
            return null;
        }
        fwrite($pipes[0], $sql);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (0 !== proc_close($proc)) {
            $this->dbError = trim($err);
            return null;
        }
        $rows = [];
        foreach (explode("\n", rtrim($out, "\n")) as $line) {
            if ($line !== '') {
                $rows[] = explode("\t", $line);
            }
        }
        return $rows;
    }

    /**
     * @return string[]|null
     */
    protected function prefixTables(string $prefix): ?array
    {
        $rows = $this->dbQuery('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            . ' AND table_name LIKE ' . self::sqlString(str_replace('_', '\\_', $prefix) . '%'));
        return $rows === null ? null : array_column($rows, 0);
    }
}

