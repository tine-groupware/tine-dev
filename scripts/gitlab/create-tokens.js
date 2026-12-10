// Creates the two gitlab tokens of the AI coding setup (README "Settings and tokens") as fine-grained personal
// access tokens of the logged in user, limited to the projects below.
//
// Usage: log in to gitlab in the browser, open the developer console on any gitlab page, paste this file, Enter.
// It prints the lines for the .env of tine-dev. The tokens are shown only once - copy them right away.
// Needs gitlab >= 18.7 (GraphQL mutation personalAccessTokenCreate, status "experiment" there).
// Check / revoke the tokens in gitlab: avatar -> Preferences -> Access tokens.
(async () => {
    // the projects you work on with the client
    const projects = ['tine20/tine20', 'tine20/docker'];
    // your task board project (skill board, scripts/gitlab/create-board.js) is added if it exists:
    // <boardNamespace>/<your username>-ki-workflow
    const boardNamespace = 'tine20';
    const days = 180;
    const tokens = {
        // gitlab-mcp: MRs, review threads and notes, task board issues, pipelines, job logs and artifacts, file contents;
        // devctl gitlab_artifact (job artifacts, e.g. screenshots), gitlab_attachment and gitlab_upload
        GITLAB_ACCESS_TOKEN: ['read_project', 'read_code', 'read_repository', 'read_commit',
            'read_merge_request', 'create_merge_request', 'update_merge_request',
            'read_work_item', 'create_work_item',
            'update_work_item', 'read_label', // task board (skill board): move issues between label columns
            'read_pipeline', 'read_job', 'read_job_artifact',
            // retry a job (run_job, e.g. the e2e job: random fails, the repeated runs of new e2e tests) or a whole
            // pipeline (update_pipeline, also cancel) of the same code; cancel a single job of outdated code
            // (update_job, only POST /jobs/:id/cancel - e.g. still running after a new push of the MR)
            'run_job', 'update_pipeline', 'update_job',
            // devctl gitlab_upload: files (e.g. screenshots, pdf) for MR descriptions and notes of issues / MRs;
            // devctl gitlab_attachment, gitlab-mcp download_attachment: attachments of issues / MRs / notes
            'create_markdown_upload', 'read_markdown_upload'],
        // git over https: devctl tools fetch and push (download_code: clone / fetch / git archive)
        GITLAB_GIT_TOKEN: ['read_project', 'read_code', 'download_code', 'read_repository', 'push_code', 'read_merge_request'],
    };
    // permissions at the user boundary (not limited to the projects): whoami of gitlab-mcp (GET /user)
    const userPermissions = {GITLAB_ACCESS_TOKEN: ['read_user']};

    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    if (!csrf) throw new Error('run this on a gitlab page while logged in (no csrf token found)');
    const gql = async (query, variables = {}) => {
        const res = await fetch('/api/graphql', {
            method: 'POST', credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
            body: JSON.stringify({query, variables}),
        });
        const json = await res.json();
        if (json.errors?.length) throw new Error(JSON.stringify(json.errors));
        return json.data;
    };

    // all permission names must exist in this gitlab - otherwise a typo or a renamed permission fails late
    const known = new Set((await gql('{ accessTokenPermissions { name } }')).accessTokenPermissions.map((p) => p.name));
    const unknown = [...Object.values(tokens), ...Object.values(userPermissions)].flat().filter((p) => !known.has(p));
    if (unknown.length) {
        throw new Error('unknown permissions in this gitlab: ' + unknown.join(', ') + ' - see the query'
            + ' { accessTokenPermissions { name } } for the names');
    }

    const {currentUser} = await gql('{ currentUser { username } }');
    const board = `${boardNamespace}/${currentUser.username}-ki-workflow`;
    if (!projects.includes(board) && (await gql('query($p: ID!) { project(fullPath: $p) { id } }', {p: board})).project) {
        projects.push(board);
    }

    const ids = [];
    for (const fullPath of projects) {
        const {project} = await gql('query($p: ID!) { project(fullPath: $p) { id } }', {p: fullPath});
        if (!project) throw new Error('project not found or no access: ' + fullPath);
        ids.push(project.id);
    }

    const expiresAt = new Date(Date.now() + days * 86400000).toISOString().slice(0, 10);
    const env = [];
    for (const [name, permissions] of Object.entries(tokens)) {
        const {personalAccessTokenCreate: r} = await gql(`mutation($input: PersonalAccessTokenCreateInput!) {
            personalAccessTokenCreate(input: $input) { token errors } }`, {input: {
                name: `tine-dev ${name} ${new Date().toISOString().slice(0, 10)}`,
                description: 'tine-dev AI coding setup (scripts/gitlab/create-tokens.js)',
                expiresAt,
                granularScopes: [{access: 'SELECTED_MEMBERSHIPS', resourceIds: ids, permissions},
                    ...(userPermissions[name] ? [{access: 'USER', permissions: userPermissions[name]}] : [])],
            }});
        if (r.errors?.length || !r.token) throw new Error(name + ': ' + JSON.stringify(r.errors));
        env.push(`${name}=${r.token}`);
    }
    console.log(`# tine-dev .env - tokens valid until ${expiresAt}, projects: ${projects.join(', ')}\n` + env.join('\n'));
})().catch((e) => console.error('creating the tokens failed:', e.message));