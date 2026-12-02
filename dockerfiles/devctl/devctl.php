<?php
/**
 * devctl - MCP server (streamable HTTP) offering a fixed set of tine-dev operations to AI coding clients.
 *
 * AI coding clients get no docker access at all. devctl has the docker socket and runs ./console of the tine-dev
 * checkout (mounted at its host path, so compose resolves bind sources like on the host), clients can only call
 * the tools below. Run by the PHP built-in server (router script), see Dockerfile and compose/aicoding.yml.
 *
 * Responses of tools/call are sent as SSE stream with keepalive comments: operations like change_branch take
 * minutes, HTTP clients time out on idle connections.
 */

declare(strict_types=1);

const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
const MAX_OUTPUT = 20000;
const KEEPALIVE = 15;
const CONTAINERS = ['web', 'e2etests'];
const TINE_COMMANDS = ['install', 'uninstall', 'reinstall', 'update', 'demodata', 'clearcache', 'awaitdb', 'test',
    'setuptest'];
const PROJECT = 'tine20';
// modes of the tool lang_helper => options of langHelper.php
const LANG_HELPER_MODES = ['update' => ['-u'], 'pot' => ['--pot'], 'potmerge' => ['--pot', '--potmerge'],
    'mo' => ['--mo'], 'statistics' => ['--statistics']];

function tools(): array
{
    $none = ['type' => 'object', 'properties' => new stdClass()];
    return [
        [
            'name' => 'change_branch',
            'description' => 'Apply the branch currently checked out in the tine repo (do the git checkout yourself'
                . ' first): pull of the images, composer install, npm install, restart of the containers, cache clear'
                . ' (./console src:changeBranch). Takes minutes. The line "Dataset: <prefix> (data mode ...[,'
                . ' reinstall])" of the output: with reinstall the dataset was dropped and installed again (the'
                . ' profile of the user may do that on every change), else it is used as it is - one never installed'
                . ' needs tine_console install (and demodata).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'reinstall' => ['type' => 'boolean', 'default' => false,
                        'description' => 'drop the dataset and install it again (its data is gone)'],
                    'demodata' => ['type' => 'boolean', 'default' => false,
                        'description' => 'reinstall with demo data'],
                ],
            ],
        ],
        [
            'name' => 'data_list',
            'description' => 'List the datasets of the stack (./console data:list): the table prefixes with an installed'
                . ' tine (tables, MB), the active one marked with *, the data mode and how the active one is selected.',
            'inputSchema' => $none,
        ],
        [
            'name' => 'data_use',
            'description' => 'Select the dataset (table prefix) by name for all branches and recreate the containers'
                . ' (./console data:use), e.g. a dataset of a customer or a feature of the user; reset: back to the'
                . ' dataset of the branch. Only in data mode branch. Changes which data the user\'s stack shows - only'
                . ' when the user asked for it.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => 'name of the dataset: letters, digits, at most 9 chars'],
                    'reset' => ['type' => 'boolean', 'default' => false],
                ],
            ],
        ],
        [
            'name' => 'data_drop',
            'description' => 'Drop datasets (./console data:drop): all db tables of the table prefix, its files dir and'
                . ' its redis keys. Irreversible - only datasets the user named or confirmed.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'names' => ['type' => 'array', 'items' => ['type' => 'string'],
                        'description' => 'names of the datasets (table prefix without "_"), see data_list'],
                ],
                'required' => ['names'],
            ],
        ],
        [
            'name' => 'cleanup',
            'description' => 'Drop all datasets except the active one and remove the node_modules caches except the one'
                . ' of the current major branch (./console cleanup). Irreversible - only when the user asked for it,'
                . ' show the datasets (data_list) first.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'data' => ['type' => 'boolean', 'default' => false, 'description' => 'only the datasets'],
                    'caches' => ['type' => 'boolean', 'default' => false, 'description' => 'only the caches'],
                    'all' => ['type' => 'boolean', 'default' => false,
                        'description' => 'also the active dataset, the cache of the current major branch and the'
                            . ' download caches of npm and composer'],
                ],
            ],
        ],
        [
            'name' => 'up',
            'description' => 'Start/recreate the containers of the stack (./console docker:up -d).',
            'inputSchema' => $none,
        ],
        [
            'name' => 'restart_webpack',
            'description' => 'Restart the webpack dev server, needed after large js changes (./console docker:webpackrestart).',
            'inputSchema' => $none,
        ],
        [
            'name' => 'exec',
            'description' => 'Run a shell command (sh -c) in the tine web container (tine source at /usr/share/tine20,'
                . ' e.g. phpunit, tine20.php cli) or in the e2e test runner (tests at /tine20/tests/e2etests, e.g.'
                . ' npm test src/test/...). Returns exit code and output (stdout+stderr, last 20k chars).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'container' => ['type' => 'string', 'enum' => CONTAINERS],
                    'command' => ['type' => 'string'],
                    'workdir' => ['type' => 'string', 'description' => 'working directory in the container'],
                ],
                'required' => ['container', 'command'],
            ],
        ],
        [
            'name' => 'tine_console',
            'description' => 'Run a tine command of ./console (tine:<command>), e.g. install, demodata, clearcache,'
                . ' test (phpunit), with optional arguments/options.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'command' => ['type' => 'string', 'enum' => TINE_COMMANDS],
                    'args' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['command'],
            ],
        ],
        [
            'name' => 'lang_helper',
            'description' => 'Update the translations of the tine checkout (./console src:langHelper, runs in an own'
                . ' container with the checkout writable): extract the strings (xgettext) of an app into its'
                . ' template.pot, merge them into the po file(s) and build the mo files, without line numbers.'
                . ' Writes into <App>/translations of the checkout.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'app' => ['type' => 'string', 'description' => 'application, e.g. HumanResources'],
                    'language' => ['type' => 'string', 'description' => 'only this language, e.g. de; empty: all'],
                    'mode' => ['type' => 'string', 'enum' => array_keys(LANG_HELPER_MODES), 'default' => 'update',
                        'description' => 'update: pot + merge into po + mo (default); pot: only the template;'
                            . ' potmerge: template + merge into po; mo: only build the mo files;'
                            . ' statistics: translation statistics'],
                    'verbose' => ['type' => 'boolean', 'default' => false],
                ],
                'required' => ['app'],
            ],
        ],
        [
            'name' => 'ps',
            'description' => 'List the containers of the stack with status and image.',
            'inputSchema' => $none,
        ],
        [
            'name' => 'logs',
            'description' => 'Last log lines of a service of the stack (e.g. web, webpack, db, e2etests).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service' => ['type' => 'string'],
                    'tail' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5000, 'default' => 200],
                ],
                'required' => ['service'],
            ],
        ],
        [
            'name' => 'push',
            'description' => 'Push the branch checked out in the tine repo to its remote (DEVCTL_GIT_REMOTE, default origin) - only own branches '
                . 'pu/<developer>/... (developer: DEVCTL_DEVELOPER). Commit first. Returns the git output incl. the '
                . 'link to create a merge request.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'force' => ['type' => 'boolean', 'default' => false,
                        'description' => 'force push with lease (after rebase/amend of the own branch)'],
                ],
            ],
        ],
        [
            'name' => 'fetch',
            'description' => 'Fetch from the remote of the tine repo (DEVCTL_GIT_REMOTE, default origin) into the '
                . 'remote-tracking branches: one branch (any, e.g. the source branch of a merge request, then '
                . 'available as origin/<branch>) or the whole remote.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'branch' => ['type' => 'string', 'description' => 'branch to fetch, empty: all'],
                ],
            ],
        ],
    ];
}

class ToolError extends Exception
{
}

/**
 * name of a dataset (table prefix without "_"), validated like ./console does
 */
function datasetName($name): string
{
    if (!is_string($name) || !preg_match('/^[A-Za-z0-9]{1,9}$/', $name)) {
        throw new ToolError('a dataset name is letters, digits, at most 9 chars');
    }
    return $name;
}

/**
 * the options for langHelper.php from the arguments of the tool lang_helper
 *
 * src:langHelper puts its argument into "sh -c" of a docker run unescaped: only the fixed options and validated
 * values (letters, digits, _) are passed, never a string of the client.
 */
function langHelperArgs(array $args): string
{
    $app = (string)($args['app'] ?? '');
    if (!preg_match('/^[A-Z][A-Za-z0-9]{1,63}$/', $app)) {
        throw new ToolError('app must be the name of an application, e.g. HumanResources');
    }
    $mode = (string)($args['mode'] ?? 'update');
    if (!isset(LANG_HELPER_MODES[$mode])) {
        throw new ToolError('mode must be one of ' . implode(', ', array_keys(LANG_HELPER_MODES)));
    }
    $options = [...LANG_HELPER_MODES[$mode], '--app', $app];
    $language = (string)($args['language'] ?? '');
    if ($language !== '') {
        if (!preg_match('/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/', $language)) {
            throw new ToolError('language must be a language code, e.g. de or pt_BR');
        }
        array_push($options, '-l', $language);
    }
    if (!empty($args['verbose'])) {
        $options[] = '-v';
    }
    return implode(' ', $options);
}

/**
 * @return string tool output
 */
function callTool(string $name, array $args, callable $keepalive): string
{
    // as the owner of the checkout, see asOwner()
    $console = asOwner(['./console']);
    switch ($name) {
        case 'change_branch':
            return locked(fn() => run([...$console, 'src:changeBranch', '-n',
                ...(!empty($args['reinstall']) ? ['--reinstall'] : []),
                ...(!empty($args['demodata']) ? ['--demodata'] : [])], $keepalive));
        case 'data_list':
            return run([...$console, 'data:list', '-n'], $keepalive);
        case 'data_use':
            if (!empty($args['reset'])) {
                $use = ['--reset'];
            } else {
                $use = [datasetName($args['name'] ?? null)];
            }
            return locked(fn() => run([...$console, 'data:use', '-n', ...$use], $keepalive));
        case 'data_drop':
            $names = $args['names'] ?? null;
            if (!is_array($names) || !$names || count($names) > 50) {
                throw new ToolError('names must be a list of dataset names');
            }
            $names = array_map('datasetName', array_values($names));
            return locked(fn() => run([...$console, 'data:drop', '-n', '--force', '--', ...$names], $keepalive));
        case 'cleanup':
            $options = array_values(array_filter(['data', 'caches', 'all'], fn($o) => !empty($args[$o])));
            return locked(fn() => run([...$console, 'cleanup', '-n', '--force',
                ...array_map(fn($o) => "--$o", $options)], $keepalive));
        case 'up':
            return locked(fn() => run([...$console, 'docker:up', '-d', '-n'], $keepalive));
        case 'restart_webpack':
            return locked(fn() => run([...$console, 'docker:webpackrestart', '-n'], $keepalive));
        case 'exec':
            $container = (string)($args['container'] ?? '');
            if (!in_array($container, CONTAINERS, true)) {
                throw new ToolError('container must be one of ' . implode(', ', CONTAINERS));
            }
            $cmd = ['docker', 'exec'];
            if (isset($args['workdir']) && $args['workdir'] !== '') {
                $cmd[] = '-w';
                $cmd[] = (string)$args['workdir'];
            }
            array_push($cmd, containerId($container), 'sh', '-c', (string)($args['command'] ?? ''));
            return run($cmd, $keepalive);
        case 'tine_console':
            $command = (string)($args['command'] ?? '');
            if (!in_array($command, TINE_COMMANDS, true)) {
                throw new ToolError('command must be one of ' . implode(', ', TINE_COMMANDS));
            }
            $extra = $args['args'] ?? [];
            if (!is_array($extra) || array_filter($extra, fn($a) => !is_string($a) || strlen($a) > 1000)) {
                throw new ToolError('args must be a list of strings');
            }
            return run([...$console, "tine:$command", ...array_values($extra), '-n'], $keepalive);
        case 'lang_helper':
            // writes into the checkout (like change_branch)
            return locked(fn() => run([...$console, 'src:langHelper', '-n', '--', langHelperArgs($args)],
                $keepalive));
        case 'ps':
            return run(['docker', 'ps', '-a', '--filter', 'label=com.docker.compose.project=' . PROJECT,
                '--format', 'table {{.Label "com.docker.compose.service"}}\t{{.Names}}\t{{.Status}}\t{{.Image}}'],
                $keepalive);
        case 'logs':
            $tail = max(1, min(5000, (int)($args['tail'] ?? 200)));
            return run(['docker', 'logs', '--tail', (string)$tail, containerId((string)($args['service'] ?? ''))],
                $keepalive);
        case 'push':
            return locked(fn() => push((bool)($args['force'] ?? false), $keepalive));
        case 'fetch':
            return locked(fn() => fetch((string)($args['branch'] ?? ''), $keepalive));
    }
    throw new ToolError("unknown tool $name");
}

/**
 * git with GITLAB_GIT_TOKEN on the tine repo, the client never sees the token.
 *
 * The client controls the checkout but not .git/config and hooks (read-only for it, see
 * compose/aicoding-claude-code.yml): the remote url comes from there and is checked against DEVCTL_GIT_URL_PREFIX,
 * so the token can't be sent elsewhere. Hooks, fsmonitor and credential helpers are disabled, https only.
 *
 * @return array{git: string[], out: callable, remote: string, token: string}
 */
function gitContext(bool $forPush): array
{
    $token = (string)getenv('GITLAB_GIT_TOKEN');
    $urlPrefix = (string)(getenv('DEVCTL_GIT_URL_PREFIX') ?: 'https://gitlab.metaways.net/');
    $remote = (string)(getenv('DEVCTL_GIT_REMOTE') ?: 'origin');
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $remote)) {
        throw new ToolError("invalid DEVCTL_GIT_REMOTE '$remote'");
    }
    if ($token === '') {
        throw new ToolError('not configured: GITLAB_GIT_TOKEN in .env of tine-dev');
    }
    $repo = realpath(getenv('TINE_DEV_DIR') . '/tine20');
    if ($repo === false) {
        throw new ToolError('tine checkout not found');
    }

    $git = ['git', '-c', 'safe.directory=*', '-c', 'core.hooksPath=/dev/null', '-c', 'core.fsmonitor=false',
        '-c', 'credential.helper=', '-c', 'protocol.allow=never', '-c', 'protocol.https.allow=always', '-C', $repo];
    $out = function (array $args) use ($git): string {
        return trim((string)shell_exec(implode(' ', array_map('escapeshellarg', [...$git, ...$args])) . ' 2>/dev/null'));
    };

    // get-url resolves pushurl and insteadOf like push/fetch do
    $url = $out($forPush ? ['remote', 'get-url', '--push', $remote] : ['remote', 'get-url', $remote]);
    if (!str_starts_with($url, $urlPrefix) || preg_match('#^https://[^/]*@#', $url)) {
        throw new ToolError("url of $remote '$url' doesn't start with $urlPrefix (DEVCTL_GIT_URL_PREFIX)");
    }

    // the token comes from the environment via askpass, never on the command line or in a file
    $askpass = '/tmp/devctl-askpass.sh';
    file_put_contents($askpass, "#!/bin/sh\ncase \"\$1\" in Username*) echo oauth2 ;; *) echo \"\$GITLAB_GIT_TOKEN\" ;; esac\n");
    chmod($askpass, 0700);
    // git runs as the owner of the checkout, see asOwner()
    if (($owner = checkoutOwner()) !== null) {
        chown($askpass, $owner[0]);
    }
    putenv("GIT_ASKPASS=$askpass");
    putenv('GIT_TERMINAL_PROMPT=0');

    return ['git' => $git, 'out' => $out, 'remote' => $remote, 'token' => $token];
}

/**
 * uid/gid of the owner of the tine checkout, null if commands can run as devctl itself: devctl runs as root, on Linux
 * files root creates in the checkout (.git/objects, .git/modules, ...) or in tine-dev break git and ./console of the
 * host user. Root-owned checkout (e.g. Docker Desktop, which maps the ownership anyway): nothing to do.
 *
 * @return array{int, int}|null
 */
function checkoutOwner(): ?array
{
    $st = @stat(getenv('TINE_DEV_DIR') . '/tine20');
    if ($st === false || $st['uid'] === 0 || posix_geteuid() !== 0) {
        return null;
    }
    return [$st['uid'], $st['gid']];
}

/**
 * runs $cmd as the owner of the checkout (see checkoutOwner()), with the group of the docker socket (./console)
 */
function asOwner(array $cmd): array
{
    $owner = checkoutOwner();
    if ($owner === null) {
        return $cmd;
    }
    [$uid, $gid] = $owner;
    // $HOME (host home dir path, see Dockerfile) is created by root in the container, git and docker read it
    $home = (string)getenv('HOME');
    if ($home !== '' && is_dir($home) && fileowner($home) !== $uid) {
        chown($home, $uid);
        chgrp($home, $gid);
    }
    $sock = @stat('/var/run/docker.sock');
    return ['setpriv', "--reuid=$uid", "--regid=$gid",
        $sock === false ? '--clear-groups' : '--groups=' . $sock['gid'], '--', ...$cmd];
}

function isBranchName(string $branch): bool
{
    return preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]*$#', $branch) && !str_contains($branch, '..')
        && !str_ends_with($branch, '.lock') && !str_ends_with($branch, '/') && !str_contains($branch, '//');
}

/**
 * Pushes the checked out branch - only own branches pu/<DEVCTL_DEVELOPER>/..., protected branches are protected by
 * gitlab as well.
 */
function push(bool $force, callable $keepalive): string
{
    $developer = (string)getenv('DEVCTL_DEVELOPER');
    if (!preg_match('/^[a-z0-9]+$/', $developer)) {
        throw new ToolError('push is not configured: DEVCTL_DEVELOPER (e.g. cw) in .env of tine-dev');
    }
    $ctx = gitContext(true);

    $branch = ($ctx['out'])(['symbolic-ref', '--short', 'HEAD']);
    $prefix = "pu/$developer/";
    if (!str_starts_with($branch, $prefix) || !isBranchName($branch)) {
        throw new ToolError("only own branches $prefix... can be pushed, checked out: '$branch'");
    }

    $args = ['push'];
    if ($force) {
        $args[] = "--force-with-lease=refs/heads/$branch";
    }
    // the remote (not the url): --force-with-lease compares with its remote-tracking branch
    array_push($args, $ctx['remote'], "HEAD:refs/heads/$branch");
    return str_replace($ctx['token'], '***', run(asOwner([...$ctx['git'], ...$args]), $keepalive));
}

/**
 * Fetches a branch (any, e.g. the one of a merge request) or the whole remote into the remote-tracking branches.
 */
function fetch(string $branch, callable $keepalive): string
{
    if ($branch !== '' && !isBranchName($branch)) {
        throw new ToolError("invalid branch name '$branch'");
    }
    $ctx = gitContext(false);
    $remote = $ctx['remote'];
    $args = ['fetch', '--no-recurse-submodules', $remote];
    if ($branch !== '') {
        $args[] = "+refs/heads/$branch:refs/remotes/$remote/$branch";
    }
    return str_replace($ctx['token'], '***', run(asOwner([...$ctx['git'], ...$args]), $keepalive));
}

function containerId(string $service): string
{
    if (!preg_match('/^[a-z0-9][a-z0-9_.-]*$/', $service)) {
        throw new ToolError("invalid service $service");
    }
    $ids = trim((string)shell_exec('docker ps -aq --filter ' . escapeshellarg('label=com.docker.compose.project=' . PROJECT)
        . ' --filter ' . escapeshellarg("label=com.docker.compose.service=$service")));
    if ($ids === '' || str_contains($ids, "\n")) {
        throw new ToolError("expected one container of service $service, got: '$ids' (see ps)");
    }
    return $ids;
}

/**
 * operations changing the stack must not run concurrently
 */
function locked(callable $fn): string
{
    $lock = fopen('/tmp/devctl.lock', 'c');
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        throw new ToolError('another operation (change_branch, up, restart_webpack) is running');
    }
    try {
        return $fn();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * runs $cmd (no shell) in the tine-dev dir, returns "exit code" + output (stdout+stderr, ANSI stripped, tail)
 */
function run(array $cmd, callable $keepalive): string
{
    $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes,
        getenv('TINE_DEV_DIR') ?: null);
    if (!is_resource($proc)) {
        throw new ToolError('failed to start ' . $cmd[0]);
    }
    stream_set_blocking($pipes[1], false);
    $output = '';
    $lastPing = time();
    while (true) {
        $read = [$pipes[1]];
        $write = $except = null;
        $ready = stream_select($read, $write, $except, KEEPALIVE);
        // the client sees nothing of the output until the end, ping it regularly - also while output flows
        if (time() - $lastPing >= KEEPALIVE) {
            $lines = preg_split('/[\r\n]+/', trim(preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', substr($output, -2000))));
            $keepalive(substr(trim((string)end($lines)), 0, 200));
            $lastPing = time();
        }
        if ($ready === 0) {
            continue;
        }
        $chunk = fread($pipes[1], 65536);
        if ($chunk === '' || $chunk === false) {
            if (feof($pipes[1])) {
                break;
            }
            continue;
        }
        $output .= $chunk;
        if (strlen($output) > 4 * MAX_OUTPUT) {
            $output = substr($output, -2 * MAX_OUTPUT);
        }
    }
    fclose($pipes[1]);
    $code = proc_close($proc);

    $output = preg_replace('/\e\[[0-9;?]*[A-Za-z]|\e\][^\a]*\a|\r(?!\n)/', '', $output);
    if (strlen($output) > MAX_OUTPUT) {
        $output = "[... output truncated ...]\n" . substr($output, -MAX_OUTPUT);
    }
    return "exit code: $code\n\n$output";
}

// ---------------------------------------------------------------------------------------------------- http

function sendJson(int $status, $body = null): void
{
    http_response_code($status);
    if ($body !== null) {
        header('Content-Type: application/json');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}

function rpcResult($id, $result): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
}

function rpcError($id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/mcp') {
    sendJson(404, ['error' => 'not found']);
    return true;
}

$token = (string)getenv('DEVCTL_TOKEN');
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
$auth = $headers['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if ($token === '' || !hash_equals("Bearer $token", $auth)) {
    sendJson(401, ['error' => 'unauthorized']);
    return true;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    // no server initiated messages
    header('Allow: POST');
    sendJson(405, ['error' => 'method not allowed']);
    return true;
}

$msg = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($msg) || ($msg['jsonrpc'] ?? null) !== '2.0' || !isset($msg['method'])) {
    sendJson(400, rpcError(null, -32600, 'invalid request (batches are not supported)'));
    return true;
}

$id = $msg['id'] ?? null;
$params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

if (!array_key_exists('id', $msg)) {
    // notification (e.g. notifications/initialized)
    sendJson(202);
    return true;
}

switch ($msg['method']) {
    case 'initialize':
        $version = in_array($params['protocolVersion'] ?? '', PROTOCOL_VERSIONS, true)
            ? $params['protocolVersion'] : PROTOCOL_VERSIONS[0];
        sendJson(200, rpcResult($id, [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => 'tine-dev-devctl', 'version' => '1.0.0'],
            'instructions' => 'Controls the tine-dev docker stack: switch branches, (re)start containers, run'
                . ' commands in the tine web container and the e2e test runner. There is no other docker access.',
        ]));
        return true;
    case 'ping':
        sendJson(200, rpcResult($id, new stdClass()));
        return true;
    case 'tools/list':
        sendJson(200, rpcResult($id, ['tools' => tools()]));
        return true;
    case 'tools/call':
        break;
    default:
        sendJson(200, rpcError($id, -32601, "method not found: {$msg['method']}"));
        return true;
}

// tools/call: SSE stream, keepalive comments while the operation runs, finish the operation even if the client
// is gone (e.g. half done change_branch)
ignore_user_abort(true);
set_time_limit(0);
while (ob_get_level() > 0) {
    ob_end_flush();
}
http_response_code(200);
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
echo ": started\n\n";
flush();
// clients abort tool calls without response or progress (Claude Code: 300s): send progress notifications if the
// client asked for them (progressToken), an SSE comment otherwise
$progressToken = $params['_meta']['progressToken'] ?? null;
$keepalive = function (string $message = '') use ($progressToken) {
    static $progress = 0;
    if ($progressToken === null) {
        echo ": keepalive\n\n";
    } else {
        $notification = ['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => [
            'progressToken' => $progressToken,
            'progress' => ++$progress,
            'message' => $message !== '' ? $message : 'running',
        ]];
        echo "event: message\ndata: "
            . json_encode($notification, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
            . "\n\n";
    }
    flush();
};

try {
    $text = callTool((string)($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : [],
        $keepalive);
    $isError = !str_starts_with($text, 'exit code: 0' . "\n");
    $response = rpcResult($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError]);
} catch (ToolError $e) {
    $response = rpcResult($id, ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
} catch (Throwable $e) {
    $response = rpcError($id, -32603, get_class($e) . ': ' . $e->getMessage());
}

echo "event: message\ndata: "
    . json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
flush();
return true;
