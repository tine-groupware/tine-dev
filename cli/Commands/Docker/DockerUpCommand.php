<?php

namespace App\Commands\Docker;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputArgument;
use App\ConsoleStyle;

const MICRO_VM_CERT_NAME = '/var/run/secrets/opencode-instance/service/tls';

class DockerUpCommand extends DockerCommand
{
    
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('docker:up')
            ->setDescription('start docker setup.  pulls/builds images, creates containers, starts containers and shows logs')
            ->setHelp('')
            ->addArgument(
                'container',
                InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                'names of additional containers'
            )
            ->addOption(
                'detached',
                'd',
                InputOption::VALUE_NONE,
                'set detached mode'
            )
            ->addOption(
                'default',
                'D',
                InputOption::VALUE_NONE,
                'start docker with the default containers'
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        parent::execute($input, $output);
        $io = new ConsoleStyle($input, $output);

        if ($input->getOption('default') && is_file('pullup.json')) {
            $io->info('default options does nothing, if you want to delete your pullup.json file do it yourself!');
        }

        $inputContainer = $input->getArgument('container');

        $tinedir = $this->getTineDir($io);
        $this->getBroadcasthubDir($io);
        $this->getElementIntegrationDir($io);
        $this->anotherConfig($io);

        $this->set_up_tls_certs($io);

        // composer install, npm install and icon-set init are getting baked into the image during build mode, so skip if applicable.
        if (!$this->active('build')) {
            $io->infoWithTime('Init vendor: ' . $tinedir . '/vendor');
            passthru('./console src:composer install');

            if (in_array('compose/webpack.yml', $this->composeFiles)
                && !is_dir($tinedir . '/Tinebase/js/node_modules')
            ) {
                $io->infoWithTime('Init node_modules: ' . $tinedir . '/Tinebase/js/node_modules');
                passthru('./console src:npminstall', $npminstallResultCode);
                if (0 !== $npminstallResultCode) {
                    $io->error("src:npminstall failed with code $npminstallResultCode, not starting containers");
                    return $npminstallResultCode;
                }
            }

            $this->ensureIconSet($io);
        }

        // The monitor container needs the locally built image; build it if missing
        // so `up` doesn't fail with a confusing registry pull error.
        if ($this->active('monitor') && !DockerBuildMonitorCommand::imageExists()) {
            $io->infoWithTime('Monitor image ' . DockerBuildMonitorCommand::MONITOR_IMAGE . ' not found, building it ...');
            passthru('./console docker:buildmonitor', $buildResultCode);
            if (0 !== $buildResultCode) {
                $io->error("docker:buildmonitor failed with code $buildResultCode, not starting containers");
                return $buildResultCode;
            }
        }

        if (!empty($inputContainer)) {
            $this->updateConfig($io, ['composeFiles' => $inputContainer]);
        }

        $this->assertSafeMounts($io);

        $io->infoWithTime('Starting containers ...');

        $cmd = $this->getComposeString() . ' up --remove-orphans' . ($input->getOption('detached') === true ? ' -d' : '') . $this->upServices();

        $io->infoWithTime("Running: $cmd");
        passthru($cmd, $result_code);

        // in the foreground (without -d) up only returns when the containers are stopped
        if (0 === $result_code && $input->getOption('detached') === true) {
            $this->prepareAiLogs($io);
        }

        return $result_code;
    }



    protected function set_up_tls_certs(ConsoleStyle $io) {
        $configFile = 'configs/traefik/dynamic/certs.yaml';
        $prefix = $this->ensure_tls_cert($io);

        if (is_file($configFile)) {
            unlink($configFile);
        }

        if ($prefix !== null) {
            file_put_contents($configFile, "
tls:
  certificates:
    - certFile: /etc/traefik/{$prefix}fullchain.pem
      keyFile: /etc/traefik/{$prefix}privkey.pem
            ");
        }
    }

    protected function ensure_tls_cert(ConsoleStyle $io) {
        $certFolder = 'configs/traefik/';
        $letsencryptPrefix = 'letsencrypt.';

        if (is_file(MICRO_VM_CERT_NAME . '.crt') && is_file(MICRO_VM_CERT_NAME . '.key')) {
            # files need to be copied. symlinks cant be mounted. 
            if (!copy(MICRO_VM_CERT_NAME.'.crt', "{$certFolder}microvm.fullchain.pem")) {
                $io->error('failed to copy microvm crt');
            }
            if (!copy(MICRO_VM_CERT_NAME.'.key', "{$certFolder}microvm.privkey.pem")) {
                $io->error('failed to copy microvm key');
            }

            $io->info('found microvm tls certificate');
            return "microvm.";
        }

        // in case the letsencrypt.privkey.pem.aes file has been updated we need to delete the decrypted privkey
        if (($letsencryptMTime = @filemtime("{$certFolder}{$letsencryptPrefix}privkey.pem.aes")) &&
                ($privKeyMTime = @filemtime("{$certFolder}{$letsencryptPrefix}privkey.pem")) &&
                $letsencryptMTime > $privKeyMTime) {
            $io->info('found outdated letsencrypt tls certificate, deleting');
            unlink("{$certFolder}{$letsencryptPrefix}privkey.pem");
        }

        foreach (['', $letsencryptPrefix] as $prefix) {
            if(is_file("{$certFolder}{$prefix}privkey.pem")) {
                $io->info('found tls certificate');
                return $prefix;
            }
        }

        $result_code = 0;
        $output = null;
        exec('which openssl', $null, $result_code);

        if ($result_code === 0) {
            $output = "";
            exec("cat {$certFolder}{$letsencryptPrefix}privkey.pem.aes | openssl enc -aes-256-cbc -a -d -salt -pbkdf2 -pass pass:well-known 1> {$certFolder}{$letsencryptPrefix}privkey.pem", $output, $result_code);
            $io->debug($output);
            if ($result_code === 0) {
                $io->info('decrypted tls certificate');
                return $letsencryptPrefix;
            }
        } else {
            $io->info('openssl binary not found. Openssl is needed to decrypt the lets encrypt private key');
        }

        return null;
    }
}
