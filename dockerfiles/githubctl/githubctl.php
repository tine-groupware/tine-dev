<?php
/**
 * githubctl - MCP server (streamable HTTP) offering a fixed set of GitHub operations on one repository to AI coding
 * clients: issues, discussions (incl. labels), release descriptions and repository security advisories.
 *
 * The GitHub token (GITHUB_TOKEN, a fine-grained PAT) stays in this container, clients authenticate with the shared
 * MCP token (GITHUBCTL_TOKEN = MCP_AUTH_TOKEN of tine-dev). The repository is fixed (GITHUBCTL_REPO), the tools take
 * no owner/repo. Security advisories can be created and updated as drafts only - publishing and requesting a CVE
 * is left to a person in the web UI. Of a release only the description (body) can be changed. Pinning discussions
 * is not possible via the GitHub API (only listing the pinned ones). Run by the PHP built-in server (router script),
 * see Dockerfile and compose/githubctl.yml.
 */

declare(strict_types=1);

const VERSION = '1.1.0';
const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
const MAX_OUTPUT = 20000;
// release bodies are returned in slices of this many bytes (the whole tool result, JSON encoded, is cut at MAX_OUTPUT)
const MAX_BODY = 12000;
const API = 'https://api.github.com';
const API_VERSION = '2022-11-28';
const ECOSYSTEMS = ['rubygems', 'npm', 'pip', 'maven', 'nuget', 'composer', 'go', 'rust', 'erlang', 'actions', 'pub',
    'other', 'swift'];
const SEVERITIES = ['critical', 'high', 'medium', 'low'];

class ToolError extends Exception
{
}

function repo(): array
{
    $repo = (string)(getenv('GITHUBCTL_REPO') ?: 'tine-groupware/tine');
    if (!preg_match('~^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)$~', $repo, $m)) {
        throw new ToolError("invalid GITHUBCTL_REPO: $repo");
    }
    return [$m[1], $m[2]];
}

function repoPath(): string
{
    [$owner, $name] = repo();
    return '/repos/' . rawurlencode($owner) . '/' . rawurlencode($name);
}

// ------------------------------------------------------------------------------------------------------- tools

function tools(): array
{
    [$owner, $name] = repo();
    $repo = "$owner/$name";
    $none = ['type' => 'object', 'properties' => new stdClass()];
    $int = fn(string $description, int $min = 1, ?int $max = null) => array_filter([
        'type' => 'integer', 'minimum' => $min, 'maximum' => $max, 'description' => $description,
    ], fn($v) => $v !== null);
    $strings = fn(string $description) => ['type' => 'array', 'items' => ['type' => 'string'],
        'description' => $description];
    $advisoryFields = [
        'summary' => ['type' => 'string', 'description' => 'short summary (title), max 1024 chars'],
        'description' => ['type' => 'string', 'description' => 'detailed description (markdown): impact, '
            . 'affected versions, patches, workarounds, references'],
        'severity' => ['type' => 'string', 'enum' => SEVERITIES,
            'description' => 'severity - either this or cvss_vector_string'],
        'cvss_vector_string' => ['type' => 'string',
            'description' => 'CVSS vector (e.g. CVSS:3.1/AV:N/AC:L/...) - either this or severity'],
        'cwe_ids' => $strings('CWE ids, e.g. ["CWE-79"]'),
        'vulnerabilities' => [
            'type' => 'array',
            'description' => 'affected packages',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'package' => [
                        'type' => 'object',
                        'properties' => [
                            'ecosystem' => ['type' => 'string', 'enum' => ECOSYSTEMS],
                            'name' => ['type' => 'string'],
                        ],
                        'required' => ['ecosystem'],
                    ],
                    'vulnerable_version_range' => ['type' => 'string', 'description' => 'e.g. "< 2025.11.5"'],
                    'patched_versions' => ['type' => 'string', 'description' => 'e.g. "2025.11.5"'],
                    'vulnerable_functions' => $strings('affected functions'),
                ],
                'required' => ['package'],
            ],
        ],
        'credits' => [
            'type' => 'array',
            'description' => 'credited GitHub users',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'login' => ['type' => 'string'],
                    'type' => ['type' => 'string', 'enum' => ['analyst', 'finder', 'reporter', 'coordinator',
                        'remediation_developer', 'remediation_reviewer', 'remediation_verifier', 'tool', 'sponsor',
                        'other']],
                ],
                'required' => ['login', 'type'],
            ],
        ],
    ];

    return [
        // issues
        [
            'name' => 'list_issues',
            'description' => "List issues of $repo (newest first; pull requests are skipped).",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'state' => ['type' => 'string', 'enum' => ['open', 'closed', 'all'], 'default' => 'open'],
                'labels' => ['type' => 'string', 'description' => 'comma separated label names'],
                'since' => ['type' => 'string', 'description' => 'only issues updated at or after (ISO 8601)'],
                'per_page' => $int('default 30', 1, 100),
                'page' => $int('default 1'),
            ]],
        ],
        [
            'name' => 'search_issues',
            'description' => "Search issues and pull requests of $repo with the GitHub search syntax (repo:$repo is "
                . 'added), e.g. "is:issue is:open label:bug login".',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'q' => ['type' => 'string'],
                'per_page' => $int('default 30', 1, 100),
                'page' => $int('default 1'),
            ], 'required' => ['q']],
        ],
        [
            'name' => 'get_issue',
            'description' => "Get an issue of $repo with its comments.",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('issue number'),
                'comments_page' => $int('page of the comments (100 per page), default 1'),
            ], 'required' => ['number']],
        ],
        [
            'name' => 'create_issue',
            'description' => "Create an issue in $repo (public).",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'title' => ['type' => 'string'],
                'body' => ['type' => 'string', 'description' => 'markdown'],
                'labels' => $strings('label names'),
                'assignees' => $strings('GitHub logins'),
            ], 'required' => ['title']],
        ],
        [
            'name' => 'update_issue',
            'description' => "Update an issue of $repo: title, body, state, labels, assignees (given fields only; "
                . 'labels / assignees replace the existing ones).',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('issue number'),
                'title' => ['type' => 'string'],
                'body' => ['type' => 'string', 'description' => 'markdown'],
                'state' => ['type' => 'string', 'enum' => ['open', 'closed']],
                'state_reason' => ['type' => 'string', 'enum' => ['completed', 'not_planned', 'duplicate', 'reopened']],
                'labels' => $strings('label names (replaces all labels)'),
                'assignees' => $strings('GitHub logins (replaces all assignees)'),
            ], 'required' => ['number']],
        ],
        [
            'name' => 'add_issue_comment',
            'description' => "Comment on an issue (or pull request) of $repo (public).",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('issue number'),
                'body' => ['type' => 'string', 'description' => 'markdown'],
            ], 'required' => ['number', 'body']],
        ],
        // discussions
        [
            'name' => 'list_discussion_categories',
            'description' => "List the discussion categories of $repo.",
            'inputSchema' => $none,
        ],
        [
            'name' => 'list_discussions',
            'description' => "List discussions of $repo (recently updated first).",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'category' => ['type' => 'string', 'description' => 'category name or slug'],
                'first' => $int('number of discussions, default 25', 1, 100),
                'after' => ['type' => 'string', 'description' => 'cursor (endCursor of the previous page)'],
            ]],
        ],
        [
            'name' => 'get_discussion',
            'description' => "Get a discussion of $repo with its comments and replies.",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('discussion number'),
                'after' => ['type' => 'string', 'description' => 'comments cursor (endCursor of the previous page)'],
            ], 'required' => ['number']],
        ],
        [
            'name' => 'list_pinned_discussions',
            'description' => "List the pinned discussions of $repo. Pinning / unpinning is not possible via the "
                . 'GitHub API - a maintainer does it in the web UI.',
            'inputSchema' => $none,
        ],
        [
            'name' => 'create_discussion',
            'description' => "Create a discussion in $repo (public), optionally with labels.",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'category' => ['type' => 'string', 'description' => 'category name or slug, see list_discussion_categories'],
                'title' => ['type' => 'string'],
                'body' => ['type' => 'string', 'description' => 'markdown'],
                'labels' => $strings('names of existing labels of the repository (e.g. "release"), checked before '
                    . 'the discussion is created'),
            ], 'required' => ['category', 'title', 'body']],
        ],
        [
            'name' => 'add_discussion_comment',
            'description' => "Comment on a discussion of $repo, or reply to a comment of it (public).",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('discussion number'),
                'body' => ['type' => 'string', 'description' => 'markdown'],
                'reply_to' => ['type' => 'string', 'description' => 'id of the (top level) comment to reply to'],
            ], 'required' => ['number', 'body']],
        ],
        // releases
        [
            'name' => 'get_release',
            'description' => "Get a published release of $repo by its tag, incl. its description (body, markdown). "
                . 'A long body comes in slices: if next_body_offset is not null, call again with body_offset = '
                . 'next_body_offset for the rest.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'tag' => ['type' => 'string', 'description' => 'tag name, e.g. "2026.11.2"'],
                'body_offset' => $int('offset of the body slice, default 0', 0),
            ], 'required' => ['tag']],
        ],
        [
            'name' => 'update_release',
            'description' => "Change the description (body, markdown) of a published release of $repo (public) - "
                . 'nothing else of the release. With keep_from the existing body from the first line starting with '
                . 'keep_from on is kept and appended to body (e.g. keep_from "# Changelog": body replaces only the '
                . 'text above the generated changelog). Without keep_from body replaces the whole description.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'tag' => ['type' => 'string', 'description' => 'tag name, e.g. "2026.11.2"'],
                'body' => ['type' => 'string', 'description' => 'markdown: the new description, or with keep_from '
                    . 'the new text above the kept part'],
                'keep_from' => ['type' => 'string', 'description' => 'start of the line from which the existing '
                    . 'body is kept, e.g. "# Changelog" (error if no line starts with it)'],
            ], 'required' => ['tag', 'body']],
        ],
        // security advisories
        [
            'name' => 'list_security_advisories',
            'description' => "List the repository security advisories of $repo (incl. drafts).",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'state' => ['type' => 'string', 'enum' => ['triage', 'draft', 'published', 'closed']],
                'per_page' => $int('default 30', 1, 100),
            ]],
        ],
        [
            'name' => 'get_security_advisory',
            'description' => "Get a repository security advisory of $repo.",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'ghsa_id' => ['type' => 'string', 'description' => 'GHSA-xxxx-xxxx-xxxx'],
            ], 'required' => ['ghsa_id']],
        ],
        [
            'name' => 'create_security_advisory',
            'description' => "Create a repository security advisory in $repo as draft (private until published). "
                . 'Publishing and requesting a CVE is not possible with this tool - a maintainer does that in the '
                . 'GitHub web UI.',
            'inputSchema' => ['type' => 'object', 'properties' => $advisoryFields,
                'required' => ['summary', 'description', 'vulnerabilities']],
        ],
        [
            'name' => 'update_security_advisory',
            'description' => "Update a repository security advisory of $repo (given fields only). state: only draft "
                . 'or closed - publishing is left to a maintainer in the GitHub web UI.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'ghsa_id' => ['type' => 'string', 'description' => 'GHSA-xxxx-xxxx-xxxx'],
                'state' => ['type' => 'string', 'enum' => ['draft', 'closed']],
                'collaborating_users' => $strings('GitHub logins with access to the advisory and its private fork '
                    . '(replaces the existing list - include the current ones to keep them)'),
            ] + $advisoryFields, 'required' => ['ghsa_id']],
        ],
    ];
}

/**
 * @return mixed tool result (JSON encoded for the client)
 */
function callTool(string $name, array $args)
{
    $repo = repoPath();
    switch ($name) {
        // ------------------------------------------------------------------------------------------- issues
        case 'list_issues':
            $issues = rest('GET', "$repo/issues", null, pick($args, ['state', 'labels', 'since', 'per_page', 'page'])
                + ['state' => 'open', 'per_page' => 30]);
            return array_values(array_map('issueSummary',
                array_filter($issues, fn($i) => !isset($i['pull_request']))));
        case 'search_issues':
            [$owner, $repoName] = repo();
            $result = rest('GET', '/search/issues', null, [
                'q' => trim(required(($args['q'] ?? ''), 'q') . " repo:$owner/$repoName"),
                'per_page' => $args['per_page'] ?? 30,
                'page' => $args['page'] ?? 1,
            ]);
            return [
                'total_count' => $result['total_count'] ?? 0,
                'items' => array_map('issueSummary', $result['items'] ?? []),
            ];
        case 'get_issue':
            $number = num($args);
            $issue = rest('GET', "$repo/issues/$number");
            $comments = rest('GET', "$repo/issues/$number/comments", null,
                ['per_page' => 100, 'page' => $args['comments_page'] ?? 1]);
            return issueSummary($issue) + [
                'body' => $issue['body'] ?? '',
                'comments_list' => array_map('comment', $comments),
            ];
        case 'create_issue':
            $issue = rest('POST', "$repo/issues", pick($args, ['title', 'body', 'labels', 'assignees']));
            return issueSummary($issue);
        case 'update_issue':
            $number = num($args);
            $body = pick($args, ['title', 'body', 'state', 'state_reason', 'labels', 'assignees']);
            if (!$body) {
                throw new ToolError('nothing to update');
            }
            return issueSummary(rest('PATCH', "$repo/issues/$number", $body));
        case 'add_issue_comment':
            $number = num($args);
            return comment(rest('POST', "$repo/issues/$number/comments", ['body' => required($args['body'] ?? '', 'body')]));

        // -------------------------------------------------------------------------------------- discussions
        case 'list_discussion_categories':
            return categories()['categories'];
        case 'list_discussions':
            $vars = ['first' => $args['first'] ?? 25, 'after' => $args['after'] ?? null, 'category' => null];
            if (($args['category'] ?? '') !== '') {
                $vars['category'] = category((string)$args['category'])['id'];
            }
            $data = graphqlRepo('query($owner: String!, $name: String!, $first: Int!, $after: String, $category: ID) {
                repository(owner: $owner, name: $name) {
                    discussions(first: $first, after: $after, categoryId: $category,
                            orderBy: {field: UPDATED_AT, direction: DESC}) {
                        totalCount
                        pageInfo { hasNextPage endCursor }
                        nodes { number title url createdAt updatedAt closed isAnswered
                            author { login } category { name } comments { totalCount }
                            labels(first: 10) { nodes { name } } }
                    }
                }
            }', $vars);
            $discussions = $data['repository']['discussions'];
            $discussions['nodes'] = array_map('flattenLabels', $discussions['nodes'] ?? []);
            return $discussions;
        case 'get_discussion':
            $data = graphqlRepo('query($owner: String!, $name: String!, $number: Int!, $after: String) {
                repository(owner: $owner, name: $name) {
                    discussion(number: $number) {
                        id number title url body createdAt updatedAt closed isAnswered
                        author { login } category { name } labels(first: 10) { nodes { name } }
                        comments(first: 50, after: $after) {
                            totalCount
                            pageInfo { hasNextPage endCursor }
                            nodes { id url body createdAt isAnswer author { login }
                                replies(first: 50) { totalCount nodes { id url body createdAt author { login } } } }
                        }
                    }
                }
            }', ['number' => num($args), 'after' => $args['after'] ?? null]);
            if (!($data['repository']['discussion'] ?? null)) {
                throw new ToolError('discussion not found');
            }
            return flattenLabels($data['repository']['discussion']);
        case 'list_pinned_discussions':
            $data = graphqlRepo('query($owner: String!, $name: String!) {
                repository(owner: $owner, name: $name) {
                    pinnedDiscussions(first: 10) {
                        nodes { pinnedBy { login }
                            discussion { number title url createdAt category { name }
                                labels(first: 10) { nodes { name } } } }
                    }
                }
            }');
            return array_map(
                fn($p) => flattenLabels($p['discussion'] ?? []) + ['pinned_by' => $p['pinnedBy']['login'] ?? null],
                $data['repository']['pinnedDiscussions']['nodes'] ?? []);
        case 'create_discussion':
            $title = required($args['title'] ?? '', 'title');
            $body = required($args['body'] ?? '', 'body');
            $labels = stringList($args['labels'] ?? [], 'labels');
            $category = category(required($args['category'] ?? '', 'category'));
            // resolve the labels first: an unknown label must not leave a discussion without its labels behind
            $labelIds = labelIds($labels);
            $data = graphql('mutation($input: CreateDiscussionInput!) {
                createDiscussion(input: $input) { discussion { id number title url } }
            }', ['input' => [
                'repositoryId' => categories()['repositoryId'],
                'categoryId' => $category['id'],
                'title' => $title,
                'body' => $body,
            ]]);
            $discussion = $data['createDiscussion']['discussion'];
            $result = pick($discussion, ['number', 'title', 'url']) + ['labels' => []];
            if ($labelIds) {
                try {
                    $data = graphql('mutation($input: AddLabelsToLabelableInput!) {
                        addLabelsToLabelable(input: $input) {
                            labelable { ... on Discussion { labels(first: 10) { nodes { name } } } }
                        }
                    }', ['input' => ['labelableId' => $discussion['id'], 'labelIds' => $labelIds]]);
                } catch (ToolError $e) {
                    throw new ToolError("discussion #{$discussion['number']} was created ({$discussion['url']}), "
                        . 'but adding the labels failed: ' . $e->getMessage());
                }
                $result['labels'] = array_column($data['addLabelsToLabelable']['labelable']['labels']['nodes'] ?? [],
                    'name');
            }
            return $result;
        case 'add_discussion_comment':
            $data = graphqlRepo('query($owner: String!, $name: String!, $number: Int!) {
                repository(owner: $owner, name: $name) { discussion(number: $number) { id } }
            }', ['number' => num($args)]);
            $id = $data['repository']['discussion']['id'] ?? null;
            if (!$id) {
                throw new ToolError('discussion not found');
            }
            $input = ['discussionId' => $id, 'body' => required($args['body'] ?? '', 'body')];
            if (($args['reply_to'] ?? '') !== '') {
                $input['replyToId'] = (string)$args['reply_to'];
            }
            $data = graphql('mutation($input: AddDiscussionCommentInput!) {
                addDiscussionComment(input: $input) { comment { id url createdAt } }
            }', ['input' => $input]);
            return $data['addDiscussionComment']['comment'];

        // ----------------------------------------------------------------------------------------- releases
        case 'get_release':
            $offset = $args['body_offset'] ?? 0;
            $offset = is_string($offset) && ctype_digit($offset) ? (int)$offset : $offset;
            if (!is_int($offset) || $offset < 0) {
                throw new ToolError('body_offset: integer >= 0 required');
            }
            return release(releaseByTag($args), $offset);
        case 'update_release':
            $body = required($args['body'] ?? '', 'body');
            $release = releaseByTag($args);
            if (($args['keep_from'] ?? '') !== '') {
                $body = rtrim($body) . keptPart((string)($release['body'] ?? ''), (string)$args['keep_from']);
            }
            return release(rest('PATCH', "$repo/releases/" . (int)$release['id'], ['body' => $body]));

        // ------------------------------------------------------------------------------ security advisories
        case 'list_security_advisories':
            $advisories = rest('GET', "$repo/security-advisories", null,
                pick($args, ['state', 'per_page']) + ['per_page' => 30]);
            return array_map(fn($a) => pick($a, ['ghsa_id', 'cve_id', 'summary', 'severity', 'state',
                'created_at', 'updated_at', 'published_at', 'closed_at', 'html_url']), $advisories);
        case 'get_security_advisory':
            return advisory(rest('GET', "$repo/security-advisories/" . ghsa($args)));
        case 'create_security_advisory':
            $body = advisoryBody($args);
            $body['start_private_fork'] = false;
            return advisory(rest('POST', "$repo/security-advisories", $body));
        case 'update_security_advisory':
            $ghsa = ghsa($args);
            $body = advisoryBody($args);
            if (isset($args['state'])) {
                if (!in_array($args['state'], ['draft', 'closed'], true)) {
                    throw new ToolError('state: only draft or closed - publishing is done by a maintainer in the web UI');
                }
                $body['state'] = $args['state'];
            }
            // only on update: the create endpoint of GitHub doesn't take collaborators
            if (isset($args['collaborating_users'])) {
                $body['collaborating_users'] = array_values((array)$args['collaborating_users']);
            }
            if (!$body) {
                throw new ToolError('nothing to update');
            }
            return advisory(rest('PATCH', "$repo/security-advisories/$ghsa", $body));
    }
    throw new ToolError("unknown tool: $name");
}

// ----------------------------------------------------------------------------------------------------- helpers

function pick(array $data, array $keys): array
{
    return array_filter(array_intersect_key($data, array_flip($keys)), fn($v) => $v !== null);
}

function num(array $args): int
{
    $number = $args['number'] ?? null;
    if (!is_int($number) && !(is_string($number) && ctype_digit($number))) {
        throw new ToolError('number: positive integer required');
    }
    return (int)$number;
}

function required($value, string $field): string
{
    if (!is_string($value) || trim($value) === '') {
        throw new ToolError("$field: required");
    }
    return $value;
}

function ghsa(array $args): string
{
    $ghsa = (string)($args['ghsa_id'] ?? '');
    if (!preg_match('/^GHSA(-[23456789cfghjmpqrvwx]{4}){3}$/', $ghsa)) {
        throw new ToolError('ghsa_id: GHSA-xxxx-xxxx-xxxx required');
    }
    return $ghsa;
}

function logins(array $users): array
{
    return array_map(fn($u) => $u['login'] ?? null, $users);
}

function issueSummary(array $issue): array
{
    return [
        'number' => $issue['number'] ?? null,
        'title' => $issue['title'] ?? null,
        'state' => $issue['state'] ?? null,
        'state_reason' => $issue['state_reason'] ?? null,
        'is_pull_request' => isset($issue['pull_request']),
        'author' => $issue['user']['login'] ?? null,
        'labels' => array_map(fn($l) => is_array($l) ? ($l['name'] ?? null) : $l, $issue['labels'] ?? []),
        'assignees' => logins($issue['assignees'] ?? []),
        'comments' => $issue['comments'] ?? 0,
        'created_at' => $issue['created_at'] ?? null,
        'updated_at' => $issue['updated_at'] ?? null,
        'closed_at' => $issue['closed_at'] ?? null,
        'url' => $issue['html_url'] ?? null,
    ];
}

function comment(array $comment): array
{
    return [
        'id' => $comment['id'] ?? null,
        'author' => $comment['user']['login'] ?? null,
        'created_at' => $comment['created_at'] ?? null,
        'updated_at' => $comment['updated_at'] ?? null,
        'url' => $comment['html_url'] ?? null,
        'body' => $comment['body'] ?? '',
    ];
}

function advisoryBody(array $args): array
{
    $body = pick($args, ['summary', 'description', 'severity', 'cvss_vector_string', 'cwe_ids', 'vulnerabilities',
        'credits']);
    if (isset($body['severity'], $body['cvss_vector_string'])) {
        throw new ToolError('either severity or cvss_vector_string, not both');
    }
    return $body;
}

function advisory(array $a): array
{
    return pick($a, ['ghsa_id', 'cve_id', 'html_url', 'summary', 'description', 'severity', 'state', 'cwe_ids',
            'created_at', 'updated_at', 'published_at', 'closed_at']) + [
        'cvss' => $a['cvss']['vector_string'] ?? null,
        'cvss_score' => $a['cvss']['score'] ?? null,
        'author' => $a['author']['login'] ?? null,
        'vulnerabilities' => $a['vulnerabilities'] ?? [],
        'credits' => array_map(fn($c) => ['login' => $c['user']['login'] ?? null, 'type' => $c['type'] ?? null,
            'state' => $c['state'] ?? null], $a['credits_detailed'] ?? []),
        'collaborating_users' => logins($a['collaborating_users'] ?? []),
        'private_fork' => $a['private_fork']['html_url'] ?? null,
    ];
}

/**
 * labels { nodes { name } } (GraphQL) -> labels: [name, ...]
 */
function flattenLabels(array $node): array
{
    if (isset($node['labels']['nodes'])) {
        $node['labels'] = array_column($node['labels']['nodes'], 'name');
    }
    return $node;
}

/**
 * @return string[]
 */
function stringList($value, string $field): array
{
    if (!is_array($value)) {
        throw new ToolError("$field: list of strings required");
    }
    return array_values(array_unique(array_map(fn($v) => trim(required($v, $field)), $value)));
}

/**
 * @param string[] $names
 * @return string[] node ids of the labels of the repository
 */
function labelIds(array $names): array
{
    $ids = [];
    foreach ($names as $labelName) {
        $data = graphqlRepo('query($owner: String!, $name: String!, $label: String!) {
            repository(owner: $owner, name: $name) { label(name: $label) { id } }
        }', ['label' => $labelName]);
        $id = $data['repository']['label']['id'] ?? null;
        if (!$id) {
            throw new ToolError("unknown label: $labelName (a maintainer has to create it in the repository labels "
                . 'first) - nothing was created');
        }
        $ids[] = $id;
    }
    return $ids;
}

function releaseByTag(array $args): array
{
    $tag = required($args['tag'] ?? '', 'tag');
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]*$/', $tag)) {
        throw new ToolError('tag: invalid tag name');
    }
    try {
        return rest('GET', repoPath() . '/releases/tags/' . rawurlencode($tag));
    } catch (ToolError $e) {
        if (str_contains($e->getMessage(), 'HTTP 404')) {
            throw new ToolError("no published release with the tag $tag (or the token can't read releases: "
                . 'Contents: Read)');
        }
        throw $e;
    }
}

/**
 * the release with a slice of its body (bytes, cut at character boundaries, so that the result stays below MAX_OUTPUT)
 */
function release(array $r, int $offset = 0): array
{
    $body = (string)($r['body'] ?? '');
    $length = strlen($body);
    $slice = $offset < $length ? mb_strcut($body, $offset, MAX_BODY) : '';
    $next = $offset + strlen($slice);
    return pick($r, ['id', 'tag_name', 'name', 'html_url', 'draft', 'prerelease', 'created_at', 'published_at']) + [
        'author' => $r['author']['login'] ?? null,
        'body_length' => $length,
        'body_offset' => $offset,
        'next_body_offset' => $next < $length ? $next : null,
        'body' => $slice,
    ];
}

/**
 * the part of $body from the first line starting with $marker on
 */
function keptPart(string $body, string $marker): string
{
    $pos = str_starts_with($body, $marker) ? 0 : strpos($body, "\n" . $marker);
    if ($pos === false) {
        throw new ToolError("keep_from: no line of the release body starts with \"$marker\" - nothing was changed");
    }
    return "\n\n" . substr($body, $pos === 0 ? 0 : $pos + 1);
}

/**
 * @return array{repositoryId: string, categories: array}
 */
function categories(): array
{
    static $result = null;
    if ($result === null) {
        $data = graphqlRepo('query($owner: String!, $name: String!) {
            repository(owner: $owner, name: $name) {
                id hasDiscussionsEnabled
                discussionCategories(first: 100) { nodes { id name slug description isAnswerable } }
            }
        }');
        if (!($data['repository']['hasDiscussionsEnabled'] ?? false)) {
            throw new ToolError('discussions are not enabled in the repository');
        }
        $result = [
            'repositoryId' => $data['repository']['id'],
            'categories' => $data['repository']['discussionCategories']['nodes'],
        ];
    }
    return $result;
}

function category(string $nameOrSlug): array
{
    $categories = categories()['categories'];
    foreach ($categories as $category) {
        if (strcasecmp($category['name'], $nameOrSlug) === 0 || strcasecmp($category['slug'], $nameOrSlug) === 0) {
            return $category;
        }
    }
    throw new ToolError("unknown discussion category: $nameOrSlug (existing: "
        . implode(', ', array_column($categories, 'name')) . ')');
}

// --------------------------------------------------------------------------------------------------- github api

/**
 * @return array decoded response
 */
function request(string $method, string $url, ?array $body): array
{
    $token = (string)getenv('GITHUB_TOKEN');
    if ($token === '') {
        throw new ToolError('GITHUB_TOKEN is not set in githubctl (.env of tine-dev, see README "AI coding clients")');
    }
    $ch = curl_init($url);
    $headers = [
        'Accept: application/vnd.github+json',
        'Authorization: Bearer ' . $token,
        'X-GitHub-Api-Version: ' . API_VERSION,
        'User-Agent: tine-dev-githubctl',
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($response === false) {
        throw new ToolError("GitHub request failed: $error");
    }
    $data = $response === '' ? [] : json_decode((string)$response, true);
    if ($status >= 400) {
        $message = is_array($data) ? ($data['message'] ?? '') : '';
        $details = is_array($data) && isset($data['errors'])
            ? ' ' . json_encode($data['errors'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';
        throw new ToolError("GitHub: HTTP $status $message$details"
            . (in_array($status, [401, 403, 404], true)
                ? ' (token missing a permission, or no access to the repository?)' : ''));
    }
    if (!is_array($data)) {
        throw new ToolError("GitHub: invalid response (HTTP $status)");
    }
    return $data;
}

function rest(string $method, string $path, ?array $body = null, array $query = []): array
{
    $query = array_map(fn($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $query);
    return request($method, API . $path . ($query ? '?' . http_build_query($query) : ''), $body);
}

function graphql(string $query, array $variables = []): array
{
    $result = request('POST', API . '/graphql', ['query' => $query, 'variables' => (object)$variables]);
    if (!empty($result['errors'])) {
        throw new ToolError('GitHub: ' . implode('; ', array_map(fn($e) => $e['message'] ?? '?', $result['errors'])));
    }
    return $result['data'] ?? [];
}

/**
 * graphql() with the variables $owner and $name of the repository
 */
function graphqlRepo(string $query, array $variables = []): array
{
    [$owner, $name] = repo();
    return graphql($query, ['owner' => $owner, 'name' => $name] + $variables);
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

$token = (string)getenv('GITHUBCTL_TOKEN');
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
            [$owner, $name] = repo();
            sendJson(200, rpcResult($id, [
                'protocolVersion' => $version,
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'tine-dev-githubctl', 'version' => VERSION],
                'instructions' => "GitHub issues, discussions, release descriptions and repository security advisories"
                    . " of $owner/$name (only this repository). Issues, comments, discussions and releases are"
                    . ' public. Pinning discussions is not possible via the API (a maintainer does it in the web UI).'
                    . ' Security advisories are created and updated as drafts only, a maintainer publishes them in'
                    . ' the web UI.',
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
