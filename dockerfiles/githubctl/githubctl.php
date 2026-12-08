<?php
/**
 * githubctl - MCP server (streamable HTTP) offering a fixed set of GitHub operations on one repository to AI coding
 * clients: issues, pull requests (read, review, merge), discussions (incl. labels, answer, close), release
 * descriptions and repository security advisories.
 *
 * The GitHub token (GITHUB_TOKEN, a fine-grained PAT) stays in this container, clients authenticate with the shared
 * MCP token (GITHUBCTL_TOKEN = MCP_AUTH_TOKEN of tine-dev). The repository is fixed (GITHUBCTL_REPO), the tools take
 * no owner/repo. Security advisories can be created and updated as drafts only - publishing and requesting a CVE
 * is left to a person in the web UI. Of a release only the description (body) can be changed. Pinning discussions
 * is not possible via the GitHub API (only listing the pinned ones). Run by the PHP built-in server (router script),
 * see Dockerfile and compose/githubctl.yml.
 */

declare(strict_types=1);

const VERSION = '1.3.0';
const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
const MAX_OUTPUT = 20000;
// release bodies are returned in slices of this many bytes (the whole tool result, JSON encoded, is cut at MAX_OUTPUT)
const MAX_BODY = 12000;
// patches of pull request files are cut at this many bytes
const MAX_PATCH = 3000;
const REVIEW_EVENTS = ['COMMENT', 'REQUEST_CHANGES', 'APPROVE'];
const MERGE_METHODS = ['merge', 'squash', 'rebase'];
const CLOSE_REASONS = ['RESOLVED', 'OUTDATED', 'DUPLICATE'];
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
            'description' => "List issues of $repo (newest first; pull requests are skipped, so a page can have "
                . 'fewer than per_page issues - go on until a page is empty).',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'state' => ['type' => 'string', 'enum' => ['open', 'closed', 'all'], 'default' => 'open'],
                'sort' => ['type' => 'string', 'enum' => ['created', 'updated', 'comments'], 'default' => 'created'],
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
                'labels' => $strings('names of existing labels (list_labels)'),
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
                'labels' => $strings('names of existing labels (replaces all labels; add_issue_labels keeps them)'),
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
        // labels
        [
            'name' => 'list_labels',
            'description' => "List the labels of $repo (name, description, color).",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'per_page' => $int('default 100', 1, 100),
                'page' => $int('default 1'),
            ]],
        ],
        [
            'name' => 'create_label',
            'description' => "Create a label in $repo (public).",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string'],
                'color' => ['type' => 'string', 'description' => '6 hex digits without #, e.g. "1d76db"'],
                'description' => ['type' => 'string', 'description' => 'max 100 chars'],
            ], 'required' => ['name', 'color']],
        ],
        [
            'name' => 'add_issue_labels',
            'description' => "Add labels to an issue (or pull request) of $repo, keeping its other labels. Only "
                . 'existing labels (create_label first).',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('issue number'),
                'labels' => $strings('names of existing labels (list_labels)'),
            ], 'required' => ['number', 'labels']],
        ],
        // pull requests
        [
            'name' => 'list_pull_requests',
            'description' => "List pull requests of $repo (newest first).",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'state' => ['type' => 'string', 'enum' => ['open', 'closed', 'all'], 'default' => 'open'],
                'sort' => ['type' => 'string', 'enum' => ['created', 'updated'], 'default' => 'created'],
                'per_page' => $int('default 30', 1, 100),
                'page' => $int('default 1'),
            ]],
        ],
        [
            'name' => 'get_pull_request',
            'description' => "Get a pull request of $repo: description, head / base, mergeability, the GitHub Actions "
                . 'runs (checks) and commit statuses (statuses, e.g. license/cla) of the head commit, reviews, review '
                . 'comments (at lines) and comments. mergeable null: GitHub is still computing it, get again.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('pull request number'),
                'comments_page' => $int('page of the comments and review comments (100 per page), default 1'),
            ], 'required' => ['number']],
        ],
        [
            'name' => 'list_pull_request_files',
            'description' => "List the changed files of a pull request of $repo, with their patches (diff hunks, each "
                . 'cut at ' . MAX_PATCH . ' bytes: patch_truncated). Without patches for an overview of many files.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('pull request number'),
                'with_patch' => ['type' => 'boolean', 'default' => true],
                'per_page' => $int('default 5 with patches, 100 without', 1, 100),
                'page' => $int('default 1'),
            ], 'required' => ['number']],
        ],
        [
            'name' => 'create_pull_request_review',
            'description' => "Review a pull request of $repo (public): event COMMENT, REQUEST_CHANGES or APPROVE, a "
                . 'summary (body) and optional comments at lines of the diff.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('pull request number'),
                'event' => ['type' => 'string', 'enum' => REVIEW_EVENTS],
                'body' => ['type' => 'string', 'description' => 'markdown, required for COMMENT and REQUEST_CHANGES'],
                'commit_id' => ['type' => 'string', 'description' => 'sha of the reviewed head commit (default: the '
                    . 'current head)'],
                'comments' => [
                    'type' => 'array',
                    'description' => 'comments at lines of the diff',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'path' => ['type' => 'string', 'description' => 'path of the file'],
                            'line' => $int('line in the new file (side RIGHT) or the old file (side LEFT), part '
                                . 'of the diff'),
                            'side' => ['type' => 'string', 'enum' => ['RIGHT', 'LEFT'], 'default' => 'RIGHT'],
                            'start_line' => $int('first line of a comment on several lines (same side)'),
                            'body' => ['type' => 'string', 'description' => 'markdown'],
                        ],
                        'required' => ['path', 'line', 'body'],
                    ],
                ],
            ], 'required' => ['number', 'event']],
        ],
        [
            'name' => 'reply_to_review_comment',
            'description' => "Reply to a review comment (thread at a line) of a pull request of $repo (public).",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('pull request number'),
                'comment_id' => $int('id of the first review comment of the thread'),
                'body' => ['type' => 'string', 'description' => 'markdown'],
            ], 'required' => ['number', 'comment_id', 'body']],
        ],
        [
            'name' => 'update_pull_request',
            'description' => "Update a pull request of $repo: title, body, state (closed: close without merging, "
                . 'open: reopen). Labels / assignees: update_issue with the number of the pull request.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('pull request number'),
                'title' => ['type' => 'string'],
                'body' => ['type' => 'string', 'description' => 'markdown'],
                'state' => ['type' => 'string', 'enum' => ['open', 'closed']],
            ], 'required' => ['number']],
        ],
        [
            'name' => 'merge_pull_request',
            'description' => "Merge a pull request of $repo into its base branch. sha = the reviewed head commit: "
                . 'GitHub refuses the merge if the head has changed since.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('pull request number'),
                'sha' => ['type' => 'string', 'description' => 'sha of the reviewed head commit (40 hex chars)'],
                'merge_method' => ['type' => 'string', 'enum' => MERGE_METHODS, 'default' => 'merge'],
                'commit_title' => ['type' => 'string', 'description' => 'title of the merge / squash commit'],
                'commit_message' => ['type' => 'string', 'description' => 'message of the merge / squash commit'],
            ], 'required' => ['number', 'sha']],
        ],
        // ci (GitHub Actions)
        [
            'name' => 'list_ci_runs',
            'description' => "List the GitHub Actions runs (CI) of $repo, newest first: of a commit (head_sha) or "
                . 'of a branch (default main).',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'head_sha' => ['type' => 'string', 'description' => 'full commit sha'],
                'branch' => ['type' => 'string', 'description' => 'branch, default main (without head_sha)'],
                'event' => ['type' => 'string', 'description' => 'e.g. push, pull_request'],
                'per_page' => $int('default 10', 1, 100),
            ]],
        ],
        [
            'name' => 'get_ci_run',
            'description' => "Get a GitHub Actions run of $repo with its jobs and their failed steps.",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'run_id' => $int('id of the run (list_ci_runs)'),
            ], 'required' => ['run_id']],
        ],
        [
            'name' => 'get_ci_job_log',
            'description' => "Get the end of the log of a GitHub Actions job of $repo (timestamps removed), or only "
                . 'its lines containing a text.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'job_id' => $int('id of the job (get_ci_run)'),
                'tail' => $int('number of lines from the end, default 150', 1, 2000),
                'contains' => ['type' => 'string', 'description' => 'only lines containing this text (case '
                    . 'insensitive), e.g. "fail"'],
            ], 'required' => ['job_id']],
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
        [
            'name' => 'mark_discussion_answer',
            'description' => "Mark a comment of a discussion of $repo as its answer (only in categories with answers, "
                . 'e.g. Q&A).',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'comment_id' => ['type' => 'string', 'description' => 'id of the comment (get_discussion)'],
            ], 'required' => ['comment_id']],
        ],
        [
            'name' => 'close_discussion',
            'description' => "Close a discussion of $repo.",
            'inputSchema' => ['type' => 'object', 'properties' => [
                'number' => $int('discussion number'),
                'reason' => ['type' => 'string', 'enum' => CLOSE_REASONS, 'default' => 'RESOLVED'],
            ], 'required' => ['number']],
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
            $issues = rest('GET', "$repo/issues", null,
                pick($args, ['state', 'sort', 'labels', 'since', 'per_page', 'page'])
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
            $body = pick($args, ['title', 'body', 'labels', 'assignees']);
            if (isset($body['labels'])) {
                $body['labels'] = existingLabels($body['labels']);
            }
            return issueSummary(rest('POST', "$repo/issues", $body));
        case 'update_issue':
            $number = num($args);
            $body = pick($args, ['title', 'body', 'state', 'state_reason', 'labels', 'assignees']);
            if (!$body) {
                throw new ToolError('nothing to update');
            }
            if (isset($body['labels'])) {
                $body['labels'] = existingLabels($body['labels']);
            }
            return issueSummary(rest('PATCH', "$repo/issues/$number", $body));
        case 'add_issue_comment':
            $number = num($args);
            return comment(rest('POST', "$repo/issues/$number/comments", ['body' => required($args['body'] ?? '', 'body')]));

        // ------------------------------------------------------------------------------------------- labels
        case 'list_labels':
            return array_map('label', rest('GET', "$repo/labels", null,
                ['per_page' => $args['per_page'] ?? 100, 'page' => $args['page'] ?? 1]));
        case 'create_label':
            $color = strtolower(ltrim((string)($args['color'] ?? ''), '#'));
            if (!preg_match('/^[0-9a-f]{6}$/', $color)) {
                throw new ToolError('color: 6 hex digits required, e.g. "1d76db"');
            }
            return label(rest('POST', "$repo/labels", [
                'name' => trim(required($args['name'] ?? '', 'name')),
                'color' => $color,
            ] + pick($args, ['description'])));
        case 'add_issue_labels':
            $number = num($args);
            $labels = existingLabels($args['labels'] ?? null);
            if (!$labels) {
                throw new ToolError('labels: at least one label required');
            }
            $result = rest('POST', "$repo/issues/$number/labels", ['labels' => $labels]);
            return ['number' => $number, 'labels' => array_column($result, 'name')];

        // ------------------------------------------------------------------------------------ pull requests
        case 'list_pull_requests':
            $pulls = rest('GET', "$repo/pulls", null, pick($args, ['state', 'sort', 'per_page', 'page'])
                + ['state' => 'open', 'sort' => 'created', 'direction' => 'desc', 'per_page' => 30]);
            return array_map('pullSummary', $pulls);
        case 'get_pull_request':
            $number = num($args);
            $page = $args['comments_page'] ?? 1;
            $pull = rest('GET', "$repo/pulls/$number");
            return pullSummary($pull) + [
                'mergeable' => $pull['mergeable'] ?? null,
            ] + pick($pull, ['mergeable_state', 'merge_commit_sha', 'maintainer_can_modify', 'commits', 'additions',
                    'deletions', 'changed_files']) + [
                'merged_by' => $pull['merged_by']['login'] ?? null,
                'body' => $pull['body'] ?? '',
                'checks' => checks((string)($pull['head']['sha'] ?? '')),
                'statuses' => statuses((string)($pull['head']['sha'] ?? '')),
                'reviews' => array_map(fn($r) => [
                    'id' => $r['id'] ?? null,
                    'author' => $r['user']['login'] ?? null,
                    'author_association' => $r['author_association'] ?? null,
                    'state' => $r['state'] ?? null,
                    'commit_id' => $r['commit_id'] ?? null,
                    'submitted_at' => $r['submitted_at'] ?? null,
                    'body' => $r['body'] ?? '',
                ], rest('GET', "$repo/pulls/$number/reviews", null, ['per_page' => 100])),
                'review_comments' => array_map('reviewComment',
                    rest('GET', "$repo/pulls/$number/comments", null, ['per_page' => 100, 'page' => $page])),
                'comments_list' => array_map('comment',
                    rest('GET', "$repo/issues/$number/comments", null, ['per_page' => 100, 'page' => $page])),
            ];
        case 'list_pull_request_files':
            $number = num($args);
            $withPatch = ($args['with_patch'] ?? true) !== false;
            $files = rest('GET', "$repo/pulls/$number/files", null,
                ['per_page' => $args['per_page'] ?? ($withPatch ? 5 : 100), 'page' => $args['page'] ?? 1]);
            return array_map(function (array $f) use ($withPatch) {
                $file = pick($f, ['filename', 'previous_filename', 'status', 'additions', 'deletions']);
                if ($withPatch) {
                    $patch = (string)($f['patch'] ?? '');
                    $file['patch'] = mb_strcut($patch, 0, MAX_PATCH);
                    $file['patch_truncated'] = strlen($patch) > MAX_PATCH;
                }
                return $file;
            }, $files);
        case 'create_pull_request_review':
            $number = num($args);
            $event = oneOf($args['event'] ?? null, REVIEW_EVENTS, 'event');
            $review = ['event' => $event];
            if (is_string($args['body'] ?? null) && trim($args['body']) !== '') {
                $review['body'] = $args['body'];
            } elseif ($event !== 'APPROVE') {
                throw new ToolError('body: required for COMMENT and REQUEST_CHANGES');
            }
            if (($args['commit_id'] ?? '') !== '') {
                $review['commit_id'] = sha($args['commit_id'], 'commit_id');
            }
            if (isset($args['comments'])) {
                if (!is_array($args['comments'])) {
                    throw new ToolError('comments: list of objects required');
                }
                $review['comments'] = array_map('reviewCommentInput', array_values($args['comments']));
            }
            $result = rest('POST', "$repo/pulls/$number/reviews", $review);
            return pick($result, ['id', 'state', 'commit_id', 'submitted_at', 'html_url']);
        case 'reply_to_review_comment':
            $number = num($args);
            $commentId = positive($args['comment_id'] ?? null, 'comment_id');
            return reviewComment(rest('POST', "$repo/pulls/$number/comments/$commentId/replies",
                ['body' => required($args['body'] ?? '', 'body')]));
        case 'update_pull_request':
            $number = num($args);
            $body = pick($args, ['title', 'body', 'state']);
            if (isset($body['state'])) {
                oneOf($body['state'], ['open', 'closed'], 'state');
            }
            if (!$body) {
                throw new ToolError('nothing to update');
            }
            return pullSummary(rest('PATCH', "$repo/pulls/$number", $body));
        case 'merge_pull_request':
            $number = num($args);
            $merge = [
                'sha' => sha($args['sha'] ?? null, 'sha'),
                'merge_method' => oneOf($args['merge_method'] ?? 'merge', MERGE_METHODS, 'merge_method'),
            ] + pick($args, ['commit_title', 'commit_message']);
            return pick(rest('PUT', "$repo/pulls/$number/merge", $merge), ['merged', 'sha', 'message']);

        // --------------------------------------------------------------------------------------------- ci
        case 'list_ci_runs':
            $query = ['per_page' => $args['per_page'] ?? 10] + pick($args, ['event']);
            if (($args['head_sha'] ?? '') !== '') {
                $query['head_sha'] = sha($args['head_sha'], 'head_sha');
            } else {
                $query['branch'] = ($args['branch'] ?? '') !== '' ? (string)$args['branch'] : 'main';
            }
            return array_map('ciRun', rest('GET', "$repo/actions/runs", null, $query)['workflow_runs'] ?? []);
        case 'get_ci_run':
            $runId = positive($args['run_id'] ?? null, 'run_id');
            $jobs = rest('GET', "$repo/actions/runs/$runId/jobs", null, ['per_page' => 100]);
            return ciRun(rest('GET', "$repo/actions/runs/$runId")) + [
                'jobs' => array_map(fn($j) => pick($j, ['id', 'name', 'status', 'conclusion', 'started_at',
                        'completed_at', 'html_url']) + [
                    'failed_steps' => array_column(array_filter($j['steps'] ?? [],
                        fn($s) => in_array($s['conclusion'] ?? null, ['failure', 'timed_out', 'cancelled'], true)),
                        'name'),
                ], $jobs['jobs'] ?? []),
            ];
        case 'get_ci_job_log':
            return jobLog(positive($args['job_id'] ?? null, 'job_id'),
                min(2000, positive($args['tail'] ?? 150, 'tail')), (string)($args['contains'] ?? ''));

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
                            author { login } authorAssociation category { name } comments { totalCount }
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
                        author { login } authorAssociation category { name isAnswerable }
                        labels(first: 10) { nodes { name } }
                        comments(first: 50, after: $after) {
                            totalCount
                            pageInfo { hasNextPage endCursor }
                            nodes { id url body createdAt isAnswer author { login } authorAssociation
                                replies(first: 50) { totalCount
                                    nodes { id url body createdAt author { login } authorAssociation } } }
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
            $input = ['discussionId' => discussionId(num($args)), 'body' => required($args['body'] ?? '', 'body')];
            if (($args['reply_to'] ?? '') !== '') {
                $input['replyToId'] = (string)$args['reply_to'];
            }
            $data = graphql('mutation($input: AddDiscussionCommentInput!) {
                addDiscussionComment(input: $input) { comment { id url createdAt } }
            }', ['input' => $input]);
            return $data['addDiscussionComment']['comment'];
        case 'mark_discussion_answer':
            $data = graphql('mutation($input: MarkDiscussionCommentAsAnswerInput!) {
                markDiscussionCommentAsAnswer(input: $input) { discussion { number title url isAnswered } }
            }', ['input' => ['id' => required($args['comment_id'] ?? '', 'comment_id')]]);
            return $data['markDiscussionCommentAsAnswer']['discussion'];
        case 'close_discussion':
            $reason = oneOf($args['reason'] ?? 'RESOLVED', CLOSE_REASONS, 'reason');
            $data = graphql('mutation($input: CloseDiscussionInput!) {
                closeDiscussion(input: $input) { discussion { number title url closed closedAt } }
            }', ['input' => ['discussionId' => discussionId(num($args)), 'reason' => $reason]]);
            return $data['closeDiscussion']['discussion'];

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
    return positive($args['number'] ?? null, 'number');
}

function positive($value, string $field): int
{
    if (!is_int($value) && !(is_string($value) && ctype_digit($value)) || (int)$value < 1) {
        throw new ToolError("$field: positive integer required");
    }
    return (int)$value;
}

function oneOf($value, array $allowed, string $field): string
{
    if (!in_array($value, $allowed, true)) {
        throw new ToolError("$field: one of " . implode(', ', $allowed) . ' required');
    }
    return $value;
}

function sha($value, string $field): string
{
    if (!is_string($value) || !preg_match('/^[0-9a-f]{40}$/', $value)) {
        throw new ToolError("$field: full commit sha (40 hex chars) required");
    }
    return $value;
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
        'author_association' => $issue['author_association'] ?? null,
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
        'author_association' => $comment['author_association'] ?? null,
        'created_at' => $comment['created_at'] ?? null,
        'updated_at' => $comment['updated_at'] ?? null,
        'url' => $comment['html_url'] ?? null,
        'body' => $comment['body'] ?? '',
    ];
}

function pullSummary(array $pull): array
{
    return [
        'number' => $pull['number'] ?? null,
        'title' => $pull['title'] ?? null,
        'state' => $pull['state'] ?? null,
        'draft' => $pull['draft'] ?? false,
        'merged' => ($pull['merged_at'] ?? null) !== null,
        'author' => $pull['user']['login'] ?? null,
        'author_association' => $pull['author_association'] ?? null,
        'base' => $pull['base']['ref'] ?? null,
        'head' => [
            'repo' => $pull['head']['repo']['full_name'] ?? null,
            'ref' => $pull['head']['ref'] ?? null,
            'sha' => $pull['head']['sha'] ?? null,
        ],
        'labels' => array_map(fn($l) => $l['name'] ?? null, $pull['labels'] ?? []),
        'assignees' => logins($pull['assignees'] ?? []),
        'requested_reviewers' => logins($pull['requested_reviewers'] ?? []),
        'created_at' => $pull['created_at'] ?? null,
        'updated_at' => $pull['updated_at'] ?? null,
        'closed_at' => $pull['closed_at'] ?? null,
        'merged_at' => $pull['merged_at'] ?? null,
        'url' => $pull['html_url'] ?? null,
    ];
}

function reviewComment(array $comment): array
{
    return comment($comment) + [
        'in_reply_to_id' => $comment['in_reply_to_id'] ?? null,
        'path' => $comment['path'] ?? null,
        'line' => $comment['line'] ?? null,
        'original_line' => $comment['original_line'] ?? null,
        'side' => $comment['side'] ?? null,
        'commit_id' => $comment['commit_id'] ?? null,
    ];
}

function reviewCommentInput($c): array
{
    if (!is_array($c)) {
        throw new ToolError('comments: list of objects required');
    }
    $side = oneOf($c['side'] ?? 'RIGHT', ['RIGHT', 'LEFT'], 'comments.side');
    $comment = [
        'path' => required($c['path'] ?? '', 'comments.path'),
        'line' => positive($c['line'] ?? null, 'comments.line'),
        'side' => $side,
        'body' => required($c['body'] ?? '', 'comments.body'),
    ];
    if (isset($c['start_line'])) {
        $comment['start_line'] = positive($c['start_line'], 'comments.start_line');
        $comment['start_side'] = $side;
    }
    return $comment;
}

/**
 * the GitHub Actions runs of a commit - an error (e.g. a missing permission) doesn't fail get_pull_request
 */
function checks(string $sha): array
{
    if ($sha === '') {
        return [];
    }
    try {
        $runs = rest('GET', repoPath() . '/actions/runs', null, ['head_sha' => $sha, 'per_page' => 30]);
    } catch (ToolError $e) {
        return ['error' => $e->getMessage() . ' - the token needs Actions: Read for the checks'];
    }
    return array_map('ciRun', $runs['workflow_runs'] ?? []);
}

/**
 * the commit statuses of a commit (e.g. license/cla of the CLA assistant) - an error doesn't fail get_pull_request
 */
function statuses(string $sha): array
{
    if ($sha === '') {
        return [];
    }
    try {
        $status = rest('GET', repoPath() . "/commits/$sha/status");
    } catch (ToolError $e) {
        return ['error' => $e->getMessage() . ' - the token needs Commit statuses: Read for the statuses'];
    }
    return array_map(fn($s) => pick($s, ['context', 'state', 'description', 'target_url', 'updated_at']),
        $status['statuses'] ?? []);
}

function ciRun(array $run): array
{
    return pick($run, ['id', 'name', 'event', 'status', 'conclusion', 'head_branch', 'head_sha', 'run_attempt',
            'created_at', 'updated_at', 'html_url']) + [
        'commit' => strtok((string)($run['head_commit']['message'] ?? ''), "\n") ?: null,
    ];
}

/**
 * the end of a job log (or its lines containing $contains): the API redirects to a signed download url, which is
 * fetched without the token
 */
function jobLog(int $jobId, int $tail, string $contains): array
{
    $location = '';
    request('GET', API . repoPath() . "/actions/jobs/$jobId/logs", null, $location);
    if ($location === '') {
        throw new ToolError('GitHub: no log download url (log expired or job not finished?)');
    }
    $ch = curl_init($location);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['User-Agent: tine-dev-githubctl'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $log = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($log === false || $status >= 400) {
        throw new ToolError("downloading the log failed: HTTP $status $error");
    }
    // timestamps, ANSI colors
    $lines = preg_replace(['/^\x{FEFF}?\d{4}-\d\d-\d\dT[\d:.]+Z ?/mu', '/\e\[[\d;]*m/'], '', explode("\n", (string)$log));
    $total = count($lines);
    if ($contains !== '') {
        $lines = array_values(array_filter($lines, fn($l) => stripos($l, $contains) !== false));
    }
    $text = implode("\n", array_slice($lines, -$tail));
    if (strlen($text) > MAX_BODY) {
        $text = '...' . substr($text, -MAX_BODY);
    }
    return ['job_id' => $jobId, 'lines' => $total, 'matching_lines' => count($lines), 'log' => $text];
}

function label(array $label): array
{
    return pick($label, ['name', 'description', 'color']);
}

/**
 * Setting labels via the REST API of issues can create unknown labels on the fly - here only existing labels are
 * accepted (a typo must not create a public label), new ones via create_label.
 *
 * @return string[]
 */
function existingLabels($names): array
{
    $names = stringList($names ?? [], 'labels');
    foreach ($names as $labelName) {
        try {
            rest('GET', repoPath() . '/labels/' . rawurlencode($labelName));
        } catch (ToolError $e) {
            if (str_contains($e->getMessage(), 'HTTP 404')) {
                throw new ToolError("unknown label: $labelName (list_labels; a new one: create_label) - nothing "
                    . 'was changed');
            }
            throw $e;
        }
    }
    return $names;
}

function discussionId(int $number): string
{
    $data = graphqlRepo('query($owner: String!, $name: String!, $number: Int!) {
        repository(owner: $owner, name: $name) { discussion(number: $number) { id } }
    }', ['number' => $number]);
    $id = $data['repository']['discussion']['id'] ?? null;
    if (!$id) {
        throw new ToolError('discussion not found');
    }
    return $id;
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
 * Redirects are not followed: $location gets the url of a redirect (e.g. a log download), else ''.
 *
 * @return array decoded response
 */
function request(string $method, string $url, ?array $body, ?string &$location = null): array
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
    $location = $status >= 300 && $status < 400 ? (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL) : '';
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
                'instructions' => "GitHub issues, pull requests, discussions, release descriptions and repository"
                    . " security advisories of $owner/$name (only this repository). Issues, pull requests, reviews,"
                    . ' comments, discussions and releases are public. Pinning discussions is not possible via the API'
                    . ' (a maintainer does it in the web UI).'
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
