---
name: coding
description: >-
  Work on the tine code in the tine-dev AI coding setup: switch branches (always up to date with origin), apply the
  branch to the stack (change_branch, install/reinstall, demodata), develop a fix or feature on an own branch, test,
  commit and push. Use when the user asks to switch/check out a branch, set up a branch with demo data, or to fix a
  bug / implement something in the tine code.
license: AGPL-3.0
metadata:
  author: Cornelius Weiss with Claude Code
  version: "1.7"
---

# Coding in the tine-dev AI coding setup

The client has no docker access and no git credentials. The stack and git remotes are reached via devctl
(`fetch`, `push`, `change_branch`, `tine_console`, `exec`, ...), gitlab via gitlab-mcp - see the skill
`mergerequests` for working on merge requests. The checkout is `/workspace/tine20`; its `.git/config` and hooks
are read-only: run git with `-c safe.directory=*` if needed, `checkout --no-track`, no `git submodule update`
(`change_branch` does it).

`origin` in the commands of these skills stands for the remote devctl `fetch` uses. The user can set another one
(`DEVCTL_GIT_REMOTE` in `.env` of tine-dev): if `git branch -r` lists the fetched branches under another name (e.g.
`devctl/<branch>`), use that one everywhere - `origin/<branch>` is not updated by `fetch` then.

Compose commands the user runs on the host (e.g. recreating a service after a token change): always as
`eval "$(./console docker:composestring) <args>"` in tine-dev (e.g. `... up -d gitlab-mcp devctl`), never as plain
`docker compose <args>` - that reads only `docker-compose.yml`, without the compose files of the profile (the
services of `aicoding` and the other modules) and the env of `./console` (images, dataset, host paths).

**tine-dev mounted writable into the client** (`/workspace/tine-dev`, for work on tine-dev itself): devctl refuses
the tools that run `./console` (`change_branch`, `up`, `tine_console`, `data_list`, ...) and `fetch` / `push`, with an
error naming the mount - the client could change what they run on the host. Don't work around it (e.g. via `exec`):
the user activates changes of tine-dev after reviewing them - show the diff and the commands to run. `exec`, `ps`,
`logs` and the `gitlab_*` tools keep working.

## Switch to a branch

Always in this order, each step finished before the next:

1. **Bring it up to date:** devctl `fetch` with `branch` = the branch. Never work on a stale local branch.
2. **Check out:**
   * local branch exists: `git checkout <branch>`, then `git merge --ff-only origin/<branch>`. If that fails (the
     local branch has own commits or diverged), stop and ask the user - never reset or rebase it on your own.
   * no local branch: `git checkout --no-track -b <branch> origin/<branch>`
   * uncommitted changes in the checkout: ask the user first (they are the user's work), don't stash or discard
   * the user works in the same checkout and stack: check `git status -sb` / `git log -1` before code work - don't
     assume the branch of an earlier session is still checked out. Switching away from a branch the user is working
     on (or `change_branch`): only after asking.
3. **Apply the branch to the stack:** devctl `change_branch` (pull of the images, submodules, composer, npm, webpack,
   cache, dataset). Takes minutes - wait for the result. Without it the stack runs the new code against the
   database of the previous branch: login hangs, tests fail for no reason.
4. **Database:** the line `Dataset: <prefix> [(reinstall ...)]` of `change_branch` tells how the db is
   handled:
   * `reinstall` (profile `ai` does it on every change): the dataset was dropped and installed again (with demo data
     if the line says so) - all data of before is gone, nothing to do
   * without: the dataset (of the branch, or the one selected with `data_use`) is used as it is. `tine_console`
     `install` if it was never installed (errors about missing tables / setup); `change_branch` `reinstall: true` if
     it was installed with another code state (e.g. after big changes) - it drops the data of that dataset: fine for
     major branches and MR branches, ask first on the user's own working branches and on a dataset the user selected
5. **Demo data** (if asked for, or for manual tests / e2e tests): `change_branch` `demodata: true` (includes the
   reinstall, same rule as above) or `tine_console` `demodata` on the existing dataset.

Datasets: `data_list` shows them (the active one, installed or not). `data_use` (select a dataset by name, e.g. of a
customer), `data_drop` and `cleanup` change or delete the user's data irreversibly - only when the user asked for it,
with the names from `data_list`.
6. Tell the user what was done and which branch the checkout and the stack are on now.

## Read the logs

The logs of the web container are mounted read-only at `/workspace/logs` (compose/aicoding.yml). Both files are
emptied when the web container is (re)started (devctl `up`, `change_branch`):

* `tine20.jsonl` - the tine log on DEBUG, one JSON object per line: `message`, `priority` (3 ERR, 4 WARN,
  5 NOTICE, 6 INFO, 7 DEBUG), `priorityName`, `user`, `request_id` (6 chars, one per request), `transaction_id`,
  `timestamp`, `logruntime`. Exceptions with their traces are in `message`.
* `php_errors.log` - PHP errors of web requests (php-fpm), complete. In docker logs nginx cuts them after ~1 KB
  (e.g. the stack trace of a fatal error). PHP errors of CLI commands (`tine_console`) are in their output.

Find the error, then read its whole request, e.g. with php (no jq in the client):

```bash
# errors and warnings of the last runs
php -r '$f = fopen("/workspace/logs/tine20.jsonl", "r"); while (($l = fgets($f)) !== false) { $e = json_decode($l, true);
  if ($e && $e["priority"] <= 4) echo $e["timestamp"], " ", $e["request_id"], " ", $e["priorityName"], " ", substr($e["message"], 0, 300), "\n"; }'
# everything of one request
grep '"request_id":"e30324"' /workspace/logs/tine20.jsonl | php -r 'while (($l = fgets(STDIN)) !== false) echo json_decode($l, true)["message"], "\n";'
tail -50 /workspace/logs/php_errors.log
```

The file grows fast on DEBUG (a `tine_console install` writes ~20 MB): filter, don't `cat` it. The devctl tool
`logs` (docker logs) is for the other containers (webpack, db, e2etests) and the nginx access log of web.

## Fix a bug / implement something

The project conventions - target branch, which tests to run locally, commit, merge request, failed pipeline - are
in the skill `contributing` of the tine repo (`.agents/skills/contributing`, AGENTS.md). The repo skills come from
the checked out branch: if it doesn't have them yet, read them from the newest branch
(`git show origin/main:.agents/skills/contributing/SKILL.md`). Here only the steps with the tools of this setup:

1. Determine the target branch (skill `contributing`), switch to it (above).
2. Create an own branch on top of it: `git checkout --no-track -b pu/<you>/<topic> <target branch>`.
3. Reproduce, and turn it into a failing test before changing the code (skill `contributing`, "Test first"); then find
   the cause, fix, verify - see the sections below. A new library (composer, npm, ...): only with a
   permissive license or LGPL, see "New libraries" below.
4. Tests: PHPUnit via `tine_console` `test`, e2e via `exec` in `e2etests` (skills `phpunit`, `e2etests` of the tine
   repo) - targeted, see skill `contributing`, "Which tests to run".
5. Commit - only when the user asks for it. The client has no git identity and `.git/config` is read-only: pass the
   user's name / e-mail (ask once, keep them in memory) with every commit, best via a shell function - a string
   variable breaks on the space in the name:
   ```bash
   G() { git -c safe.directory='*' -c user.name='<name>' -c user.email=<email> -c core.hooksPath=/dev/null "$@"; }
   G add <files> && G commit -F - <<'EOF'
   ...
   EOF
   ```
   A failed commit ("Author identity unknown") leaves the files staged - check `git status` before retrying, so
   the next commit doesn't take more than intended. If tine-dev is mounted writable into the client (a local,
   uncommitted change of its compose file, e.g. `compose/aicoding-claude-code.yml`): never commit it.
6. Push: devctl `push` (only own branches `pu/<you>/...`). Merge request: skill `mergerequests`. Authentication
   errors of `fetch` / `push` or gitlab-mcp: skill `mergerequests`, "Missing or insufficient gitlab tokens".

   **Force push** (`force: true` = force with lease) of an own branch is part of the workflow and needs no extra OK:
   corrections of own commits not merged yet go into these commits (amend / fixup, skill `contributing`, "Commit"),
   and a failed pipeline starts with a rebase onto the target branch ("Failed pipeline" there) - both rewrite what
   was pushed. The user's request to work on the branch (review findings, a failed pipeline, a rebase, the rework
   of a board task) is the OK to force push it. Say in the chat which branch and why before the push (e.g. "amend:
   test case added", "rebased onto 2026.11"). Not covered: dropping commits or changes the request doesn't ask
   for - ask first.

## New libraries (composer, npm, ...)

Every new dependency - and every package it pulls in - needs a permissive license (or LGPL). This also applies to a
library copied into the repo (e.g. `tine20/library`) and to a major update that changes the license.

* **Allowed:** MIT, BSD (2-/3-clause), Apache-2.0, ISC, 0BSD, Zlib, Unlicense, CC0 and similar, and LGPL (any
  version). A choice of licenses (`MIT OR GPL-3.0`) is fine if one of them is allowed.
* **Not allowed:** strong copyleft (GPL, AGPL - any version, also "or later"), commercial / proprietary licenses,
  and licenses that restrict the use (non-commercial, BUSL, SSPL, Elastic, Commons Clause).
* **Anything else** (MPL, EPL, a custom license, no license at all): ask the user before adding it.

Check before adding, and the packages it pulls in after adding:

* composer (`exec` in web, workdir `/usr/share/tine20`): `composer show --all <vendor/package>` (line `license`),
  after adding `composer licenses` for the packages that are new in `git diff composer.lock`.
* npm (in the client, `tine20/Tinebase/js`): `npm view <package> license dependencies`, after installing the
  package and its dependencies from `node_modules`:
  ```bash
  node -e 'const fs = require("fs"), path = require("path"), seen = new Set();
    const find = (n, dir) => { for (let d = dir; ; d = path.dirname(d)) { const f = path.join(d, "node_modules", n, "package.json");
      if (fs.existsSync(f)) return f; if (d === path.dirname(d)) return null; } };
    const walk = (n, dir) => { const f = find(n, dir); if (!f || seen.has(f)) return; seen.add(f); const p = JSON.parse(fs.readFileSync(f));
      console.log(n + "@" + p.version, p.license || JSON.stringify(p.licenses) || "NONE");
      Object.keys(p.dependencies || {}).forEach(d => walk(d, path.dirname(f))); };
    process.argv.slice(1).forEach(n => walk(n, process.cwd()));' <package>
  ```

Name the new packages and their licenses in the merge request description.

**composer: `execute composer:` in the commit message.** The CI merges each major branch into the next one
(`merge_helper.sh MergeUpwards`). `composer.json` is merged, `composer.lock` is not: on a conflict there
`scripts/git/repairMerge.php` takes the lock file of the target branch and runs the composer commands of the commit
messages since the last merge. So every commit that changes `composer.lock` (new library, update, removal) needs:

```
feature(Filemanager): add zip export

execute composer:
composer update maennchen/zipstream-php
```

* `composer update`, not `composer require`: `composer.json` comes with the merge, only the lock file is built again
  (a `require` in the message had to be fixed with an `update` right away: 3fe3dd4e8aa, a59ac5645e6). In the own
  branch `composer require` is fine - only the message needs `update`.
* Name every package whose entry in `composer.lock` changed (`git diff composer.lock`): the new one and those
  updated with it - not only the one in `composer.json`.
* Only package names: the script drops options (`-W`, ...) of `composer update` and adds the platform options itself.
* `execute composer:` at the start of a line, the `composer ...` line(s) directly below it: an empty line or other
  text ends the block.

## Reproduce a bug

Reproduce before fixing - and say in the end whether a finding was reproduced or only derived from the code.

* **UI bugs: headless by default** - a temporary puppeteer script in `tests/e2etests` (e.g. `tmp-<topic>.cjs`,
  never commit it, delete it when done), run via devctl `exec` in `e2etests`. Its Chrome runs in the container,
  doesn't take the focus on the user's desktop, and works the same when the stack runs on a remote host:
  ```js
  const puppeteer = require('puppeteer'); require('dotenv').config();
  const browser = await puppeteer.launch({headless: true, defaultViewport: {width: 1920, height: 1080},
      args: ['--lang=de-DE,de', '--no-sandbox', '--disable-dev-shm-usage', '--disable-popup-blocking', '--ignore-certificate-errors']});
  const page = await browser.newPage();
  await page.setExtraHTTPHeaders({'Accept-Language': 'de'});
  await page.goto(process.env.TEST_URL, {waitUntil: 'networkidle2'});
  // login (below), the steps, measure, page.screenshot(...)
  await browser.close();
  ```
  Every run starts a new browser (logged out, no dialogs open): do the whole flow - login, setup, actions,
  measurements, screenshots - in one run.
* **The user's Chrome** (skill `browser`, `puppeteer.connect({browserURL: 'http://172.24.200.1:9222'})`) only when
  the user wants to watch, asks for it, or the bug depends on their browser / OS (fonts, HiDPI, real focus /
  keyboard, file chooser, clipboard, a bug that doesn't show up headless). Don't call `bringToFront()`, and expect
  popups to open windows on their desktop. The session and open dialogs survive between runs there.
* In both:
  * the main tab: the page with `TEST_URL` that has no opener (`!p.target().opener()`) - popups (edit dialogs)
    have the same URL
  * login page (`input[name=username]` exists, e.g. after a reinstall): empty the fields via
    `el.value = ''; el.dispatchEvent(new Event('input', {bubbles: true}))` (triple click doesn't select on macOS),
    type user / password from `tests/e2etests/.env`, click the button "Anmelden"
  * popups: `browser.once('targetcreated', t => t.page())` before the action that opens them
* **No HMR:** after a change wait for "compiled successfully" in devctl `logs` of `webpack`, then really reload
  the page (`page.reload()` - a `goto` that only changes the hash is no navigation). Check that the new code is
  loaded (e.g. `String(Some.Class.prototype.method).includes('…')`).
* **Test data via the json API** in the page (`Tine.<App>.save<Model>(…)`), unique names, delete it afterwards.
  The api functions exist only after the registry is loaded: `waitForFunction(() => typeof Tine.<App>?.<fn> === 'function')`.
  Pitfalls seen: calendar events need an attendee (the default filter shows only events of the current user);
  custom fields need grants (`account_type: 'anyone'`) and are visible only after `tine_console clearcache` and a
  reload with `Tine.Tinebase.common.reload({clearCache: true})`.
* **Measure instead of only looking:** read bounding boxes / computed styles / classes in `page.evaluate` (e.g. "the
  title is below its event") and take a screenshot (`page.screenshot`, then Read the png) to look at it.
* **Server bugs:** the logs (above), `exec` in web, PHPUnit.

## Find the cause

* Which change introduced it: `git log -S'<code>'` / `git log -L'/<function>/,+20:<file>'` on the target branch,
  and only the commits of the feature branch / time range in question. Say which commit (and since when / which
  release) in the MR.
* Read the code around the change, not only the line: callers, how values are compared / normalized (e.g. a
  check that suddenly needs `^…$`), css of the elements involved.
* Narrow it down with the reproduction: one variable at a time (with / without the tag, one / four tags, ...).

## Verify the fix

* The reproduction fails before and passes after the fix (keep the "before" numbers / screenshot). Screenshots for
  the merge request: save them in `/workspace/gitlab-files` (e.g. `page.screenshot({path: ...})` of the e2e script,
  copied there), devctl `gitlab_upload` returns the markdown for the description / a note.
* All places that use the changed code: other views / dialogs / apps (`git grep` the class / function), edge cases
  (empty values, many values, narrow / long content, other users / grants), and that nothing else moved (e.g.
  elements without the feature look as before).
* Tests of the repo for the area (e2e / PHPUnit), with a connected browser and headless where it matters - targeted,
  see below.

## Which tests to run

Skill `contributing` of the tine repo, "Which tests to run" (targeted - the CI runs the full suites). With the tools
here: a failing test checked against the target branch via `git stash` / one `tine_console test` / `git stash pop`;
after pushing read the pipeline result if the user asks (skill `mergerequests`). Clean up: temporary scripts,
screenshots, test data.
