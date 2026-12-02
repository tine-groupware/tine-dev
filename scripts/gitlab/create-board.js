// Creates the task board of the AI coding setup (client skill board): a private project, the four column labels and
// an issue board with one list per label. Everything that exists already is kept - safe to run again.
//
// Usage: log in to gitlab in the browser, open the developer console on any gitlab page, paste this file, Enter.
// (A 404 in the console is the check whether the project exists.)
// Afterwards: create the tokens again with scripts/gitlab/create-tokens.js - it adds the board project
// <namespace>/<username>-ki-workflow on its own (the token of gitlab-mcp has to cover it) - and tell the client the
// project path.
(async () => {
    // group or user the project belongs to, and its name (null: <your username>-ki-workflow)
    const namespace = 'tine20';
    const name = null;
    // the columns of the board, in this order (the client skill board matches the names case-insensitively)
    const columns = [
        {name: 'To Do', color: '#6699cc'},
        {name: 'In Progress', color: '#ed9121'},
        {name: 'Feedback', color: '#dc143c'},
        {name: 'Ready for Test', color: '#009966'},
    ];

    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    if (!csrf) throw new Error('run this on a gitlab page while logged in (no csrf token found)');
    const api = async (method, path, body) => {
        const res = await fetch('/api/v4' + path, {
            method, credentials: 'same-origin',
            headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        const text = await res.text();
        if (res.status === 404 && method === 'GET') return null;
        if (!res.ok) throw new Error(`${method} ${path}: ${res.status} ${text}`);
        return text ? JSON.parse(text) : null;
    };
    const enc = encodeURIComponent;

    const user = await api('GET', '/user');
    const projectName = name ?? `${user.username}-ki-workflow`;
    const fullPath = `${namespace}/${projectName}`;
    const done = [];

    let project = await api('GET', `/projects/${enc(fullPath)}`);
    if (!project) {
        const ns = await api('GET', `/namespaces/${enc(namespace)}`);
        if (!ns) throw new Error('namespace not found or no access: ' + namespace);
        project = await api('POST', '/projects', {
            name: projectName, path: projectName, namespace_id: ns.id, visibility: 'private',
            issues_enabled: true, initialize_with_readme: false,
            description: 'Task board of the tine-dev AI coding setup (scripts/gitlab/create-board.js)',
        });
        done.push('created the project ' + fullPath);
    } else if (project.visibility !== 'private') {
        console.warn(`${fullPath} exists and is ${project.visibility} - the board project should be private`);
    }

    const labels = await api('GET', `/projects/${project.id}/labels?per_page=100&include_ancestor_groups=false`);
    const labelIds = [];
    for (const column of columns) {
        let label = labels.find((l) => l.name.toLowerCase() === column.name.toLowerCase());
        if (!label) {
            label = await api('POST', `/projects/${project.id}/labels`, column);
            done.push('created the label ' + column.name);
        }
        labelIds.push(label.id);
    }

    let [board] = await api('GET', `/projects/${project.id}/boards`) ?? [];
    if (!board) {
        try {
            board = await api('POST', `/projects/${project.id}/boards`, {name: 'Tasks'});
        } catch (e) {
            throw new Error('creating the board failed (' + e.message + ') - open Issues -> Boards of the project once,'
                + ' then run this again');
        }
        done.push('created the board');
    }
    const listed = new Set((board.lists ?? []).map((l) => l.label?.id));
    for (const [i, labelId] of labelIds.entries()) {
        if (!listed.has(labelId)) {
            await api('POST', `/projects/${project.id}/boards/${board.id}/lists`, {label_id: labelId});
            done.push('added the list ' + columns[i].name);
        }
    }

    console.log((done.length ? done.join('\n') : 'everything was there already') + `

board: ${project.web_url}/-/boards/${board.id}
next: create the tokens again with scripts/gitlab/create-tokens.js (it adds ${fullPath} on its own${name ? ' - only'
    + ' with the default name, add it to `projects` there' : ''}), put them into .env of tine-dev, recreate gitlab-mcp
and devctl, and tell the client the project path ${fullPath}`);
})().catch((e) => console.error('creating the board failed:', e.message));
