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
// tools that run ./console of tine-dev, or git with the token in the checkout the symlink tine-dev/tine20 points to:
// refused while a container can change tine-dev, see assertTineDevUnchangeable()
const GUARDED_TOOLS = ['change_branch', 'data_list', 'data_use', 'data_drop', 'cleanup', 'up', 'restart_webpack',
    'tine_console', 'lang_helper', 'fetch', 'push'];
// paths of tine-dev that ./console runs (its code, the images compose builds) or reads as the definition of the stack
// (services, mounts, trustedServices, profile): a writable mount of one of them, of a path in it or of a dir above it
// lets a container change what devctl runs. tine-dev itself and its parents are always checked.
const TINE_DEV_PROTECTED = ['console', 'cli', 'vendor', 'dockerfiles', 'docker-compose.yml', 'compose', '.pullup.yml',
    'pullup.yml', 'pullup.json', '.env', 'data/state.json'];

function tools(): array
{
    $none = ['type' => 'object', 'properties' => new stdClass()];
    return [
        [
            'name' => 'change_branch',
            'description' => 'Apply the branch currently checked out in the tine repo (do the git checkout yourself'
                . ' first): pull of the images, composer install, npm install, restart of the containers, cache clear'
                . ' (./console src:changeBranch). Takes minutes. The line "Dataset: <prefix> [(reinstall ...)]" of the'
                . ' output: with reinstall the dataset was dropped and installed again (the'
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
                . 'available as <remote>/<branch>) or the whole remote.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'branch' => ['type' => 'string', 'description' => 'branch to fetch, empty: all'],
                ],
            ],
        ],
        [
            'name' => 'gitlab_artifact',
            'description' => 'Download one file of the artifacts of a gitlab job (e.g. a screenshot of a failed e2e test)'
                . ' into /workspace/gitlab-files (job<id>-<file name>), to look at it. Max ' . (GITLAB_FILES_MAX >> 20)
                . ' MB. Find the paths with get_pipeline_job_output / the job log.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'project path, e.g. tine20/tine20'],
                    'job_id' => ['type' => 'integer'],
                    'path' => ['type' => 'string', 'description' => 'path of the file in the artifacts'],
                ],
                'required' => ['project', 'job_id', 'path'],
            ],
        ],
        [
            'name' => 'gitlab_attachment',
            'description' => 'Download an attachment of an issue, merge request or note (a markdown upload, link'
                . ' /uploads/<secret>/<file name>, e.g. a docx template, an ics file, a pdf, a screenshot) into'
                . ' /workspace/gitlab-files, to look at it. Max ' . (GITLAB_FILES_MAX >> 20) . ' MB. Images can also'
                . ' be read inline with download_attachment of gitlab-mcp.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'project' => ['type' => 'string',
                        'description' => 'project path of the issue / merge request, e.g. tine20/tine20'],
                    'url' => ['type' => 'string', 'description' => 'link of the attachment as in the markdown,'
                        . ' /uploads/<secret>/<file name> (or the full url)'],
                ],
                'required' => ['project', 'url'],
            ],
        ],
        [
            'name' => 'gitlab_upload',
            'description' => 'Upload a file (any type, e.g. a screenshot, a pdf, a docx, a log, a zip; max '
                . (GITLAB_FILES_MAX >> 20) . ' MB) from /workspace/gitlab-files to a gitlab project and get its'
                . ' markdown (images are shown inline, other files as a link), e.g. for a note of a task issue or'
                . ' the description / a note of a merge request (gitlab-mcp). Write the file there first, e.g.'
                . ' page.screenshot() of an e2e script.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'project path, e.g. tine20/tine20'],
                    'file' => ['type' => 'string', 'description' => 'file name in /workspace/gitlab-files'],
                ],
                'required' => ['project', 'file'],
            ],
        ],
    ];
}

// exchange dir of gitlab_artifact / gitlab_attachment / gitlab_upload: data/gitlab-files of tine-dev,
// /workspace/gitlab-files in the clients
const GITLAB_FILES = '/gitlab-files';
const GITLAB_FILES_MAX = 20 << 20;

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
    if (in_array($name, GUARDED_TOOLS, true)) {
        assertTineDevUnchangeable();
    }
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
        case 'gitlab_artifact':
            return gitlabArtifact(gitlabProject($args['project'] ?? null), (int)($args['job_id'] ?? 0),
                (string)($args['path'] ?? ''));
        case 'gitlab_attachment':
            return gitlabAttachment(gitlabProject($args['project'] ?? null), (string)($args['url'] ?? ''));
        case 'gitlab_upload':
            return gitlabUpload(gitlabProject($args['project'] ?? null), (string)($args['file'] ?? ''));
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
function gitlabProject($project): string
{
    if (!is_string($project) || !preg_match('#^[A-Za-z0-9][A-Za-z0-9_.-]*(/[A-Za-z0-9_.-]+)+$#', $project)
        || str_contains($project, '..')) {
        throw new ToolError('project must be a project path, e.g. tine20/tine20');
    }
    return $project;
}

/**
 * request to the gitlab api with GITLAB_ACCESS_TOKEN (the token of gitlab-mcp - the client never sees it). A redirect
 * (e.g. artifacts on object storage) is followed without the token.
 *
 * @return array{0: int, 1: string} status, body (at most $max bytes)
 */
function gitlabApi(string $method, string $path, ?string $body = null, array $headers = [], int $max = 1 << 20): array
{
    $token = (string)getenv('GITLAB_ACCESS_TOKEN');
    $api = rtrim((string)getenv('GITLAB_API_URL'), '/');
    if ($token === '' || !str_starts_with($api, 'https://')) {
        throw new ToolError('GITLAB_ACCESS_TOKEN / GITLAB_API_URL (https) missing in devctl (.env of tine-dev)');
    }
    [$status, $data, $location] = httpRequest($method, "$api$path", array_merge(["PRIVATE-TOKEN: $token"], $headers),
        $body, $max);
    if (in_array($status, [301, 302, 303, 307, 308], true) && $method === 'GET' && str_starts_with($location, 'https://')) {
        [$status, $data] = httpRequest('GET', $location, [], null, $max);
    }
    return [$status, $data];
}

/**
 * @return array{0: int, 1: string, 2: string} status, body (at most $max bytes), location header
 */
function httpRequest(string $method, string $url, array $headers, ?string $body, int $max): array
{
    $context = stream_context_create(['http' => [
        'method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60,
        'header' => $headers, 'content' => $body ?? '',
    ]]);
    $stream = @fopen($url, 'r', false, $context);
    if ($stream === false) {
        throw new ToolError('gitlab not reachable: ' . (error_get_last()['message'] ?? ''));
    }
    $status = 0;
    $location = '';
    foreach (stream_get_meta_data($stream)['wrapper_data'] ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
            $status = (int)$m[1];
        } elseif (preg_match('#^Location:\s*(\S+)#i', $line, $m)) {
            $location = $m[1];
        }
    }
    $data = (string)stream_get_contents($stream, $max + 1);
    fclose($stream);
    if (strlen($data) > $max) {
        throw new ToolError('larger than ' . ($max >> 20) . ' MB');
    }
    return [$status, $data, $location];
}

function gitlabArtifact(string $project, int $jobId, string $path): string
{
    if ($jobId <= 0) {
        throw new ToolError('job_id missing');
    }
    $parts = explode('/', $path);
    if ($path === '' || strlen($path) > 500 || array_filter($parts, fn($p) => in_array($p, ['', '.', '..'], true))) {
        throw new ToolError('path must be a relative path in the artifacts, e.g. tests/e2etests/screenshots/x.png');
    }
    [$status, $data] = gitlabApi('GET', '/projects/' . rawurlencode($project) . "/jobs/$jobId/artifacts/"
        . implode('/', array_map('rawurlencode', $parts)), null, [], GITLAB_FILES_MAX);
    if ($status !== 200) {
        throw new ToolError("gitlab answered $status: " . substr($data, 0, 300));
    }
    $name = "job$jobId-" . substr(preg_replace('/[^A-Za-z0-9_.-]/', '_', end($parts)), 0, 100);
    return "exit code: 0\nsaved to /workspace/gitlab-files/" . writeGitlabFile($name, $data) . ' (' . strlen($data) . ' bytes)';
}

/**
 * an attachment (markdown upload) of an issue / MR / note via the api (gitlab >= 17.4, any role with read access)
 */
function gitlabAttachment(string $project, string $url): string
{
    // the link of the markdown /uploads/<secret>/<file name>, or a full url ending with it
    if (strlen($url) > 1000 || !preg_match('#(?:^|/)uploads/([0-9a-f]{32})/([^/?\#]+)(?:[?\#].*)?$#', $url, $m)) {
        throw new ToolError('url must be the link of the attachment: /uploads/<secret>/<file name>');
    }
    // percent-encoded as in the link (accents, spaces) or not: the bytes of the name stay as they are
    $name = rawurldecode($m[2]);
    if (in_array($name, ['.', '..'], true) || strlen($name) > 255 || preg_match('#[/\\\\\x00]#', $name)) {
        throw new ToolError("invalid file name in $url");
    }
    [$status, $data] = gitlabApi('GET', '/projects/' . rawurlencode($project) . "/uploads/{$m[1]}/"
        . rawurlencode($name), null, [], GITLAB_FILES_MAX);
    if ($status !== 200) {
        throw new ToolError("gitlab answered $status: " . substr($data, 0, 300));
    }
    $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($data);
    // the end of long names: keeps the extension
    $file = writeGitlabFile(substr(preg_replace('/[^A-Za-z0-9_.-]/', '_', $name), -100), $data);
    return "exit code: 0\nsaved to /workspace/gitlab-files/$file (" . strlen($data) . " bytes, $type)";
}

/**
 * writes into the exchange dir, which the clients can write too: flat, sanitized name, never through a symlink and
 * never over an existing file (fopen x: O_CREAT|O_EXCL) - a new name instead
 */
function writeGitlabFile(string $name, string $data): string
{
    $name = ltrim($name, '.') ?: 'file';
    for ($i = 0; $i < 100; $i++) {
        $candidate = $i === 0 ? $name : preg_replace('/(\.[^.]*)?$/', "-$i\$1", $name, 1);
        $handle = @fopen(GITLAB_FILES . "/$candidate", 'x');
        if ($handle !== false) {
            fwrite($handle, $data);
            fclose($handle);
            if ($owner = checkoutOwner()) {
                @chown(GITLAB_FILES . "/$candidate", $owner[0]);
                @chgrp(GITLAB_FILES . "/$candidate", $owner[1]);
            }
            return $candidate;
        }
    }
    throw new ToolError('can\'t write to ' . GITLAB_FILES);
}

function gitlabUpload(string $project, string $file): string
{
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/', $file)) {
        throw new ToolError('file must be the name of a file in /workspace/gitlab-files');
    }
    $path = GITLAB_FILES . "/$file";
    $notAFile = new ToolError("$file is no file in /workspace/gitlab-files");
    // The clients can write the dir: only a regular file directly in it - no symlink, it could point to secrets of
    // devctl (e.g. /proc/self/environ with the tokens). Any type of file: since the content isn't checked anymore,
    // the opened file has to be the checked one (same inode) - a symlink swapped in after lstat() is refused.
    clearstatcache();
    $stat = @lstat($path);
    if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
        throw $notAFile;
    }
    if ($stat['size'] > GITLAB_FILES_MAX) {
        throw new ToolError('larger than ' . (GITLAB_FILES_MAX >> 20) . ' MB');
    }
    $handle = @fopen($path, 'rb');
    $opened = $handle === false ? false : fstat($handle);
    if ($opened === false || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']) {
        if ($handle !== false) {
            fclose($handle);
        }
        throw $notAFile;
    }
    $data = (string)stream_get_contents($handle, GITLAB_FILES_MAX + 1);
    fclose($handle);
    if (strlen($data) > GITLAB_FILES_MAX) {
        throw new ToolError('larger than ' . (GITLAB_FILES_MAX >> 20) . ' MB');
    }
    $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($data) ?: 'application/octet-stream';
    $boundary = 'devctl' . bin2hex(random_bytes(12));
    $body = "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$file\"\r\n"
        . "Content-Type: $type\r\n\r\n$data\r\n--$boundary--\r\n";
    [$status, $answer] = gitlabApi('POST', '/projects/' . rawurlencode($project) . '/uploads', $body,
        ["Content-Type: multipart/form-data; boundary=$boundary"]);
    $json = json_decode($answer, true);
    if ($status !== 201 || !isset($json['markdown'])) {
        throw new ToolError("gitlab answered $status: " . substr($answer, 0, 300));
    }
    return "exit code: 0\nmarkdown: {$json['markdown']}\nurl: {$json['url']}";
}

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
 * Refuses while a running container (other than devctl) can change tine-dev. ./console runs with the docker socket,
 * git of fetch / push with the token in the repo the symlink tine-dev/tine20 points to: a client with tine-dev mounted
 * writable (compose/aicoding-claude-code.yml) could change the code of ./console, the compose files, pullup.yml or
 * .env - or point tine20 to a repo with a git config of its own - and so run code on the host through devctl. While
 * it can, only the user runs ./console, after reviewing the changes.
 *
 * Checked on every call, the mounts change when a container is recreated: writable bind mounts - and volumes bound to
 * a host dir - of tine-dev, of a dir above it and of TINE_DEV_PROTECTED. Read-only mounts are fine. Fails closed: if
 * docker doesn't answer, or devctl doesn't find its own mount of tine-dev in the answer (the paths docker reports
 * don't match TINE_DEV_DIR, so the mounts of others would be missed too), it refuses as well.
 */
function assertTineDevUnchangeable(): void
{
    $cantCheck = 'devctl can\'t check whether a container can change tine-dev, so it doesn\'t run ./console and git: ';
    $tineDev = normalizePath((string)getenv('TINE_DEV_DIR'));
    if ($tineDev === '/') {
        throw new ToolError($cantCheck . 'TINE_DEV_DIR is not set');
    }
    // the container id, unless compose sets a hostname
    $self = (string)gethostname();
    if (!preg_match('/^[0-9a-f]{12}$/', $self)) {
        throw new ToolError($cantCheck . "its hostname '$self' isn't its container id");
    }

    // a container may be removed between ps and inspect: once more
    for ($try = 1; ; $try++) {
        try {
            $ids = preg_split('/\s+/', dockerOutput(['ps', '-q', '--no-trunc']), -1, PREG_SPLIT_NO_EMPTY);
            $containers = json_decode(dockerOutput(['inspect', '--type', 'container', ...$ids]), true);
            break;
        } catch (ToolError $e) {
            if ($try === 2) {
                throw new ToolError($cantCheck . $e->getMessage());
            }
        }
    }
    if (!is_array($containers)) {
        throw new ToolError($cantCheck . 'unexpected answer of docker inspect');
    }

    // host dirs of the volumes bound to one (driver local, o=bind), e.g. tine20-src (the tine checkout)
    $volumes = [];
    foreach ($containers as $container) {
        foreach ($container['Mounts'] ?? [] as $mount) {
            if (($mount['Type'] ?? '') === 'volume' && !empty($mount['RW']) && ($mount['Name'] ?? '') !== '') {
                $volumes[$mount['Name']] = null;
            }
        }
    }
    if ($volumes) {
        try {
            $inspected = json_decode(dockerOutput(['volume', 'inspect', ...array_keys($volumes)]), true);
        } catch (ToolError $e) {
            throw new ToolError($cantCheck . $e->getMessage());
        }
        foreach (is_array($inspected) ? $inspected : [] as $volume) {
            $options = $volume['Options'] ?? [];
            if (array_intersect(explode(',', (string)($options['o'] ?? '')), ['bind', 'rbind'])) {
                $volumes[$volume['Name']] = (string)($options['device'] ?? '');
            }
        }
    }

    $ownMount = false;
    $found = [];
    foreach ($containers as $container) {
        $isSelf = str_starts_with((string)($container['Id'] ?? ''), $self);
        foreach ($container['Mounts'] ?? [] as $mount) {
            if (empty($mount['RW'])) {
                continue;
            }
            $source = match ($mount['Type'] ?? '') {
                'bind' => (string)($mount['Source'] ?? ''),
                'volume' => $volumes[$mount['Name'] ?? ''] ?? null,
                default => null,
            };
            if ($source === null || $source === '' || ($exposed = tineDevExposure($source, $tineDev)) === null) {
                continue;
            }
            if ($isSelf) {
                $ownMount = $ownMount || $exposed === 'tine-dev';
            } else {
                $found[] = ltrim((string)($container['Name'] ?? ''), '/') . ": $source -> "
                    . ($mount['Destination'] ?? '') . " ($exposed, writable)";
            }
        }
    }
    if (!$ownMount) {
        throw new ToolError($cantCheck . "docker reports no writable mount of TINE_DEV_DIR ($tineDev) for devctl"
            . ' itself, the paths don\'t match');
    }
    if ($found) {
        throw new ToolError("devctl doesn't run ./console and git while a container can change tine-dev (they run with"
            . " the docker socket and the token):\n- " . implode("\n- ", $found) . "\nAsk the user to review the changes"
            . ' in tine-dev, then to make the mount read-only (:ro) or comment it out and recreate the container, see'
            . ' README of tine-dev, "Working on tine-dev with a client".');
    }
}

/**
 * what a writable mount of the host path $source exposes of tine-dev ($tineDev: normalized), null: nothing ./console
 * runs or reads
 */
function tineDevExposure(string $source, string $tineDev): ?string
{
    // case-insensitive file system
    $fold = getenv('TINE_DEV_MACOS') === '1' ? 'strtolower' : fn(string $path): string => $path;
    $tineDev = $fold($tineDev);
    $candidates = [normalizePath($source)];
    // Docker Desktop may report the path in its VM
    foreach (['/host_mnt', '/run/desktop/mnt/host'] as $vmPrefix) {
        if (str_starts_with($candidates[0], "$vmPrefix/")) {
            $candidates[] = substr($candidates[0], strlen($vmPrefix));
        }
    }
    // symlinks devctl can resolve: tine-dev and the checkout are mounted at their host paths
    if (($real = realpath($source)) !== false) {
        $candidates[] = normalizePath($real);
    }
    foreach ($candidates as $path) {
        $path = $fold($path);
        if (isWithin($tineDev, $path)) {
            return $path === $tineDev ? 'tine-dev' : 'a dir above tine-dev';
        }
        foreach (TINE_DEV_PROTECTED as $protected) {
            $protectedPath = $fold("$tineDev/$protected");
            if (isWithin($protectedPath, $path) || isWithin($path, $protectedPath)) {
                return "$protected of tine-dev";
            }
        }
    }
    return null;
}

/**
 * absolute path without ., .., // and trailing /, without resolving symlinks
 */
function normalizePath(string $path): string
{
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '..') {
            array_pop($parts);
        } elseif ($part !== '' && $part !== '.') {
            $parts[] = $part;
        }
    }
    return '/' . implode('/', $parts);
}

/**
 * $path is $dir or below it (both normalized)
 */
function isWithin(string $path, string $dir): bool
{
    return $path === $dir || $dir === '/' || str_starts_with($path, "$dir/");
}

/**
 * stdout of a docker cli command (no shell)
 */
function dockerOutput(array $args): string
{
    $proc = proc_open(['docker', ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes);
    if (!is_resource($proc)) {
        throw new ToolError('failed to start docker');
    }
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        throw new ToolError("docker {$args[0]} failed ($code): " . substr(trim($err), 0, 500));
    }
    return $out;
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
