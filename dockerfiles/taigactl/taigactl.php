<?php
/**
 * taigactl - MCP server (streamable HTTP) offering a fixed set of Taiga operations on one project to AI coding
 * clients: read, create and update user stories, comment on them.
 *
 * The project is fixed by its URL (TAIGA_URL, e.g. https://taiga.example.org/project/my-project), the tools take no
 * project. The Taiga credentials (TAIGA_USERNAME / TAIGA_PASSWORD, or TAIGA_TOKEN) stay in this container, clients
 * authenticate with the shared MCP token (TAIGACTL_TOKEN = MCP_AUTH_TOKEN of tine-dev). Deleting is not offered.
 * Access control: only user stories with the access tag (TAIGA_ACCESS_TAG, default "public-ai") are listed, read,
 * changed or commented; created stories get the tag, updates can't remove it. A person grants access by adding the
 * tag in Taiga.
 * Run by the PHP built-in server (router script), see Dockerfile and compose/taigactl.yml.
 */

declare(strict_types=1);

const VERSION = '1.1.0';
const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
const MAX_OUTPUT = 20000;
const DEFAULT_ACCESS_TAG = 'public-ai';

class ToolError extends Exception
{
}

// ------------------------------------------------------------------------------------------------------ config

/**
 * @return array{web: string, api: string, slug: string} web base url, api base url, project slug
 */
function config(): array
{
    static $config = null;
    if ($config === null) {
        $url = trim((string)getenv('TAIGA_URL'));
        if ($url === '') {
            throw new ToolError('TAIGA_URL is not set in taigactl (.env of tine-dev, see README "AI coding clients")');
        }
        if (!preg_match('~^(https?://[^/?#]+(?:/[^?#]*?)?)/project/([A-Za-z0-9_-]+)~', $url, $m)) {
            throw new ToolError("invalid TAIGA_URL: $url (expected https://<host>/project/<project slug>)");
        }
        $api = rtrim(trim((string)getenv('TAIGA_API_URL')), '/');
        $config = ['web' => $m[1], 'api' => $api !== '' ? $api : $m[1] . '/api/v1', 'slug' => $m[2]];
    }
    return $config;
}

/**
 * the tag a user story needs to be accessible via taigactl (lower case - Taiga stores tags in lower case)
 */
function accessTag(): string
{
    $tag = mb_strtolower(trim((string)getenv('TAIGA_ACCESS_TAG')));
    return $tag !== '' ? $tag : DEFAULT_ACCESS_TAG;
}

/**
 * @return string[] tag names of a Taiga user story (tags are [name, color] pairs or names)
 */
function storyTags(array $story): array
{
    return array_values(array_filter(array_map(fn($t) => is_array($t) ? ($t[0] ?? null) : $t,
        is_array($story['tags'] ?? null) ? $story['tags'] : []), 'is_string'));
}

function hasAccessTag(array $story): bool
{
    foreach (storyTags($story) as $tag) {
        if (mb_strtolower(trim($tag)) === accessTag()) {
            return true;
        }
    }
    return false;
}

/**
 * the user story, or a ToolError if it lacks the access tag
 */
function assertAccess(array $story): array
{
    if (!hasAccessTag($story)) {
        throw new ToolError('user story #' . ($story['ref'] ?? '?') . ' is not accessible via taigactl: only user '
            . 'stories tagged "' . accessTag() . '" are. A person has to add the tag in Taiga to grant access.');
    }
    return $story;
}

/**
 * the tags plus the access tag (once)
 */
function withAccessTag(array $tags): array
{
    $tags = array_values(array_filter(array_map(fn($t) => trim((string)$t), $tags), fn($t) => $t !== ''));
    foreach ($tags as $tag) {
        if (mb_strtolower($tag) === accessTag()) {
            return $tags;
        }
    }
    $tags[] = accessTag();
    return $tags;
}

/**
 * the project with its statuses, members and milestones (sprints), loaded once per request
 */
function project(): array
{
    static $project = null;
    if ($project === null) {
        $project = api('GET', '/projects/by_slug', null, ['slug' => config()['slug']]);
    }
    return $project;
}

function projectId(): int
{
    return (int)project()['id'];
}

// ------------------------------------------------------------------------------------------------------- tools

function tools(): array
{
    $project = config()['slug'];
    $tag = accessTag();
    $int = fn(string $description, int $min = 1, ?int $max = null) => array_filter([
        'type' => 'integer', 'minimum' => $min, 'maximum' => $max, 'description' => $description,
    ], fn($v) => $v !== null);
    $strings = fn(string $description) => ['type' => 'array', 'items' => ['type' => 'string'],
        'description' => $description];
    $storyFields = [
        'subject' => ['type' => 'string', 'description' => 'title'],
        'description' => ['type' => 'string', 'description' => 'markdown'],
        'status' => ['type' => 'string', 'description' => 'status name, see get_project'],
        'assigned_to' => ['type' => 'string',
            'description' => 'username (or full name) of a project member, see get_project; "" unassigns'],
        'milestone' => ['type' => 'string', 'description' => 'sprint name, see get_project; "" moves to the backlog'],
        'tags' => $strings('tag names'),
    ];

    return [
        [
            'name' => 'get_project',
            'description' => "Get the Taiga project $project: user story statuses, members (usernames), "
                . 'open sprints (milestones) and tags - the values the other tools take.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'closed_sprints' => ['type' => 'boolean', 'description' => 'include closed sprints, default false'],
            ]],
        ],
        [
            'name' => 'list_user_stories',
            'description' => "List user stories of $project tagged \"$tag\" (backlog order; other stories are not "
                . 'accessible). Without description - use get_user_story for that.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'q' => ['type' => 'string', 'description' => 'text search (subject, ref)'],
                'status' => ['type' => 'string', 'description' => 'status name'],
                'closed' => ['type' => 'boolean', 'description' => 'only closed (true) or only open (false) stories'],
                'assigned_to' => ['type' => 'string', 'description' => 'username of a project member'],
                'milestone' => ['type' => 'string', 'description' => 'sprint name; "" = only stories in the backlog'],
                'tags' => $strings("stories with all of these tags (\"$tag\" is always added)"),
                'page' => $int('default 1 (30 per page)'),
            ]],
        ],
        [
            'name' => 'get_user_story',
            'description' => "Get a user story of $project tagged \"$tag\" by its ref (#number) with description "
                . 'and comments.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'ref' => $int('user story ref (the #number in Taiga)'),
            ], 'required' => ['ref']],
        ],
        [
            'name' => 'create_user_story',
            'description' => "Create a user story in $project (gets the tag \"$tag\").",
            'inputSchema' => ['type' => 'object', 'properties' => $storyFields, 'required' => ['subject']],
        ],
        [
            'name' => 'update_user_story',
            'description' => "Update a user story of $project tagged \"$tag\" (given fields only; tags replace the "
                . "existing ones, \"$tag\" is kept). Optionally adds a comment in the same change.",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'ref' => $int('user story ref (the #number in Taiga)'),
            ] + $storyFields + [
                'comment' => ['type' => 'string', 'description' => 'comment (markdown) to add'],
            ], 'required' => ['ref']],
        ],
        [
            'name' => 'add_user_story_comment',
            'description' => "Comment on a user story of $project tagged \"$tag\".",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'ref' => $int('user story ref (the #number in Taiga)'),
                'comment' => ['type' => 'string', 'description' => 'markdown'],
            ], 'required' => ['ref', 'comment']],
        ],
    ];
}

/**
 * @return mixed tool result (JSON encoded for the client)
 */
function callTool(string $name, array $args)
{
    switch ($name) {
        case 'get_project':
            $project = project();
            return [
                'id' => $project['id'] ?? null,
                'name' => $project['name'] ?? null,
                'slug' => $project['slug'] ?? null,
                'url' => config()['web'] . '/project/' . ($project['slug'] ?? config()['slug']),
                'statuses' => array_map(fn($s) => ['name' => $s['name'] ?? null, 'is_closed' => $s['is_closed'] ?? null],
                    sortByOrder($project['us_statuses'] ?? [])),
                'members' => array_map(fn($m) => [
                    'username' => $m['username'] ?? null,
                    'full_name' => $m['full_name_display'] ?? ($m['full_name'] ?? null),
                    'role' => $m['role_name'] ?? null,
                ], array_values(array_filter($project['members'] ?? [], fn($m) => $m['is_active'] ?? true))),
                'sprints' => array_map(fn($m) => pick($m, ['name', 'closed', 'estimated_start', 'estimated_finish']),
                    array_values(array_filter(milestones(),
                        fn($m) => !empty($args['closed_sprints']) || !($m['closed'] ?? false)))),
                'tags' => array_keys($project['tags_colors'] ?? []),
            ];
        case 'list_user_stories':
            $query = ['project' => projectId(), 'page' => $args['page'] ?? 1];
            if (($args['q'] ?? '') !== '') {
                $query['q'] = (string)$args['q'];
            }
            if (($args['status'] ?? '') !== '') {
                $query['status'] = status((string)$args['status']);
            }
            if (isset($args['closed'])) {
                $query['status__is_closed'] = (bool)$args['closed'];
            }
            if (($args['assigned_to'] ?? '') !== '') {
                $query['assigned_to'] = member((string)$args['assigned_to']);
            }
            if (isset($args['milestone'])) {
                if ($args['milestone'] === '') {
                    $query['milestone__isnull'] = true;
                } else {
                    $query['milestone'] = milestone((string)$args['milestone']);
                }
            }
            // Taiga's tags filter matches stories with ANY of the tags: only the access tag goes to Taiga, the
            // result is checked again, further tags are filtered here (all of them) on the unpaginated list
            $query['tags'] = accessTag();
            $tags = array_map('mb_strtolower', array_diff(withAccessTag((array)($args['tags'] ?? [])), [accessTag()]));
            if (!$tags) {
                $response = request('GET', '/userstories', null, $query);
                return [
                    'total_count' => isset($response['headers']['x-pagination-count'])
                        ? (int)$response['headers']['x-pagination-count'] : null,
                    'has_next_page' => isset($response['headers']['x-pagination-next']),
                    'items' => array_map('story', array_values(array_filter($response['data'], 'hasAccessTag'))),
                ];
            }
            unset($query['page']);
            $all = request('GET', '/userstories', null, $query, ['x-disable-pagination: True'])['data'];
            $matches = array_values(array_filter($all, fn($s) => hasAccessTag($s)
                && !array_diff($tags, array_map(fn($t) => mb_strtolower(trim($t)), storyTags($s)))));
            $page = max(1, (int)($args['page'] ?? 1));
            return [
                'total_count' => count($matches),
                'has_next_page' => count($matches) > $page * 30,
                'items' => array_map('story', array_slice($matches, ($page - 1) * 30, 30)),
            ];
        case 'get_user_story':
            $story = storyByRef($args);
            return story($story) + [
                'description' => $story['description'] ?? '',
                'comments' => comments((int)$story['id']),
            ];
        case 'create_user_story':
            $body = storyBody($args);
            if (trim((string)($body['subject'] ?? '')) === '') {
                throw new ToolError('subject: required');
            }
            $body['tags'] = withAccessTag($body['tags'] ?? []);
            return story(api('POST', '/userstories', ['project' => projectId()] + $body));
        case 'update_user_story':
            $story = storyByRef($args);
            $body = storyBody($args);
            if (isset($body['tags'])) {
                $body['tags'] = withAccessTag($body['tags']);
            }
            if (isset($args['comment']) && trim((string)$args['comment']) !== '') {
                $body['comment'] = (string)$args['comment'];
            }
            if (!$body) {
                throw new ToolError('nothing to update');
            }
            return story(patchStory($story, $body));
        case 'add_user_story_comment':
            $comment = trim((string)($args['comment'] ?? ''));
            if ($comment === '') {
                throw new ToolError('comment: required');
            }
            $story = storyByRef($args);
            patchStory($story, ['comment' => (string)$args['comment']]);
            return ['ref' => $story['ref'], 'url' => storyUrl($story), 'comments' => comments((int)$story['id'])];
    }
    throw new ToolError("unknown tool: $name");
}

// ----------------------------------------------------------------------------------------------------- helpers

function pick(array $data, array $keys): array
{
    return array_filter(array_intersect_key($data, array_flip($keys)), fn($v) => $v !== null);
}

function sortByOrder(array $items): array
{
    usort($items, fn($a, $b) => ($a['order'] ?? 0) <=> ($b['order'] ?? 0));
    return $items;
}

function ref(array $args): int
{
    $ref = $args['ref'] ?? null;
    if (is_string($ref)) {
        $ref = ltrim($ref, '#');
    }
    if (!is_int($ref) && !(is_string($ref) && ctype_digit($ref))) {
        throw new ToolError('ref: positive integer required');
    }
    return (int)$ref;
}

/**
 * the user story of the ref - only if it has the access tag
 */
function storyByRef(array $args): array
{
    return assertAccess(api('GET', '/userstories/by_ref', null, ['ref' => ref($args), 'project' => projectId()]));
}

/**
 * PATCH with the current version (Taiga's optimistic locking), retried once on a version conflict
 */
function patchStory(array $story, array $body): array
{
    try {
        return api('PATCH', '/userstories/' . (int)$story['id'], $body + ['version' => $story['version']]);
    } catch (ToolError $e) {
        if ($e->getCode() !== 400 || stripos($e->getMessage(), 'version') === false) {
            throw $e;
        }
        // a person may have removed the tag meanwhile
        $current = assertAccess(api('GET', '/userstories/' . (int)$story['id']));
        return api('PATCH', '/userstories/' . (int)$story['id'], $body + ['version' => $current['version']]);
    }
}

/**
 * subject, description, status, assigned_to, milestone, tags of the tool arguments as Taiga fields (ids)
 */
function storyBody(array $args): array
{
    $body = pick($args, ['subject', 'description']);
    if (($args['status'] ?? '') !== '') {
        $body['status'] = status((string)$args['status']);
    }
    if (isset($args['assigned_to'])) {
        $body['assigned_to'] = $args['assigned_to'] === '' ? null : member((string)$args['assigned_to']);
    }
    if (isset($args['milestone'])) {
        $body['milestone'] = $args['milestone'] === '' ? null : milestone((string)$args['milestone']);
    }
    if (isset($args['tags'])) {
        $body['tags'] = array_values(array_map('strval', (array)$args['tags']));
    }
    return $body;
}

function story(array $s): array
{
    return [
        'ref' => $s['ref'] ?? null,
        'subject' => $s['subject'] ?? null,
        'status' => $s['status_extra_info']['name'] ?? null,
        'is_closed' => $s['is_closed'] ?? null,
        'assigned_to' => $s['assigned_to_extra_info']['username'] ?? null,
        'sprint' => $s['milestone_name'] ?? null,
        'tags' => storyTags($s),
        'points' => $s['total_points'] ?? null,
        'owner' => $s['owner_extra_info']['username'] ?? null,
        'created' => $s['created_date'] ?? null,
        'modified' => $s['modified_date'] ?? null,
        'url' => storyUrl($s),
    ];
}

function storyUrl(array $s): string
{
    return config()['web'] . '/project/' . (project()['slug'] ?? config()['slug']) . '/us/' . ($s['ref'] ?? '');
}

function comments(int $storyId): array
{
    $history = api('GET', "/history/userstory/$storyId", null, ['type' => 'comment']);
    $comments = array_filter($history, fn($h) => trim((string)($h['comment'] ?? '')) !== ''
        && empty($h['delete_comment_date']));
    usort($comments, fn($a, $b) => strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? '')));
    return array_map(fn($h) => [
        'author' => $h['user']['username'] ?? ($h['user']['name'] ?? null),
        'created' => $h['created_at'] ?? null,
        'comment' => $h['comment'],
    ], $comments);
}

function milestones(): array
{
    static $milestones = null;
    if ($milestones === null) {
        // the project only lists the milestones in some Taiga versions
        $milestones = project()['milestones'] ?? api('GET', '/milestones', null, ['project' => projectId()]);
    }
    return $milestones;
}

/**
 * id of a named item (case-insensitive), or a ToolError listing the existing names
 */
function lookup(array $items, string $value, array $fields, string $what): int
{
    foreach ($fields as $field) {
        foreach ($items as $item) {
            if (isset($item[$field]) && strcasecmp((string)$item[$field], $value) === 0) {
                return (int)$item['id'];
            }
        }
    }
    throw new ToolError("unknown $what: $value (existing: "
        . implode(', ', array_map(fn($i) => (string)($i[$fields[0]] ?? '?'), $items)) . ')');
}

function status(string $name): int
{
    return lookup(project()['us_statuses'] ?? [], $name, ['name', 'slug'], 'status');
}

function member(string $user): int
{
    // members: id = user id (memberships of the project detail)
    return lookup(project()['members'] ?? [], $user, ['username', 'full_name_display', 'full_name'], 'member');
}

function milestone(string $name): int
{
    return lookup(milestones(), $name, ['name', 'slug'], 'sprint');
}

// ---------------------------------------------------------------------------------------------------- taiga api

function tokenFile(): string
{
    return sys_get_temp_dir() . '/taigactl-' . hash('sha256', config()['api'] . "\0" . getenv('TAIGA_USERNAME'));
}

/**
 * auth token: TAIGA_TOKEN, or a login with TAIGA_USERNAME / TAIGA_PASSWORD (cached in the container)
 */
function authToken(bool $renew = false): string
{
    $token = trim((string)getenv('TAIGA_TOKEN'));
    if ($token !== '') {
        return $token;
    }
    $username = (string)getenv('TAIGA_USERNAME');
    $password = (string)getenv('TAIGA_PASSWORD');
    if ($username === '' || $password === '') {
        throw new ToolError('TAIGA_USERNAME / TAIGA_PASSWORD (or TAIGA_TOKEN) are not set in taigactl (.env of '
            . 'tine-dev, see README "AI coding clients")');
    }
    $file = tokenFile();
    if (!$renew && is_readable($file) && ($cached = trim((string)file_get_contents($file))) !== '') {
        return $cached;
    }
    $result = send('POST', config()['api'] . '/auth', ['type' => 'normal', 'username' => $username,
        'password' => $password], null);
    if ($result['status'] >= 400 || !is_string($result['data']['auth_token'] ?? null)) {
        throw new ToolError("Taiga login failed: HTTP {$result['status']} " . errorMessage($result['data'])
            . ' (TAIGA_USERNAME / TAIGA_PASSWORD wrong?)');
    }
    $token = $result['data']['auth_token'];
    $old = umask(0077);
    file_put_contents($file, $token, LOCK_EX);
    umask($old);
    return $token;
}

/**
 * @return array{status: int, headers: array<string, string>, data: mixed}
 */
function send(string $method, string $url, ?array $body, ?string $token, array $extraHeaders = []): array
{
    $ch = curl_init($url);
    $headers = array_merge(['Accept: application/json', 'User-Agent: tine-dev-taigactl'], $extraHeaders);
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    $responseHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$responseHeaders) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($response === false) {
        throw new ToolError("Taiga request failed: $error");
    }
    return [
        'status' => $status,
        'headers' => $responseHeaders,
        'data' => $response === '' ? [] : json_decode((string)$response, true),
    ];
}

function errorMessage($data): string
{
    if (!is_array($data)) {
        return '';
    }
    if (isset($data['_error_message'])) {
        return (string)$data['_error_message'];
    }
    return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
}

/**
 * @return array{headers: array<string, string>, data: array}
 */
function request(string $method, string $path, ?array $body = null, array $query = [], array $headers = []): array
{
    $query = array_map(fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $query);
    $url = config()['api'] . $path . ($query ? '?' . http_build_query($query) : '');
    $result = send($method, $url, $body, authToken(), $headers);
    if ($result['status'] === 401 && trim((string)getenv('TAIGA_TOKEN')) === '') {
        // cached token expired
        $result = send($method, $url, $body, authToken(true), $headers);
    }
    if ($result['status'] >= 400) {
        throw new ToolError("Taiga: HTTP {$result['status']} " . errorMessage($result['data'])
            . (in_array($result['status'], [401, 403, 404], true)
                ? ' (no access to the project, or it / the user story doesn\'t exist?)' : ''), $result['status']);
    }
    if (!is_array($result['data'])) {
        throw new ToolError("Taiga: invalid response (HTTP {$result['status']})");
    }
    return ['headers' => $result['headers'], 'data' => $result['data']];
}

function api(string $method, string $path, ?array $body = null, array $query = []): array
{
    return request($method, $path, $body, $query)['data'];
}

// ---------------------------------------------------------------------------------------------------------- http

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

function textResult($id, string $text, bool $isError): array
{
    if (strlen($text) > MAX_OUTPUT) {
        $text = mb_strcut($text, 0, MAX_OUTPUT) . "\n... (truncated, use paging)";
    }
    return rpcResult($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError]);
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/mcp') {
    sendJson(404, ['error' => 'not found']);
    return true;
}

$token = (string)getenv('TAIGACTL_TOKEN');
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

try {
    switch ($msg['method']) {
        case 'initialize':
            $version = in_array($params['protocolVersion'] ?? '', PROTOCOL_VERSIONS, true)
                ? $params['protocolVersion'] : PROTOCOL_VERSIONS[0];
            sendJson(200, rpcResult($id, [
                'protocolVersion' => $version,
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'tine-dev-taigactl', 'version' => VERSION],
                'instructions' => 'Taiga user stories of the project ' . config()['slug'] . ' (only this project) '
                    . 'tagged "' . accessTag() . '" (only these): list, read, create, update, comment. Statuses, '
                    . 'members and sprints by name, see get_project.',
            ]));
            return true;
        case 'ping':
            sendJson(200, rpcResult($id, new stdClass()));
            return true;
        case 'tools/list':
            sendJson(200, rpcResult($id, ['tools' => tools()]));
            return true;
        case 'tools/call':
            $result = callTool((string)($params['name'] ?? ''),
                is_array($params['arguments'] ?? null) ? $params['arguments'] : []);
            sendJson(200, textResult($id, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), false));
            return true;
        default:
            sendJson(200, rpcError($id, -32601, "method not found: {$msg['method']}"));
            return true;
    }
} catch (ToolError $e) {
    sendJson(200, textResult($id, $e->getMessage(), true));
} catch (Throwable $e) {
    sendJson(200, rpcError($id, -32603, get_class($e) . ': ' . $e->getMessage()));
}
return true;
