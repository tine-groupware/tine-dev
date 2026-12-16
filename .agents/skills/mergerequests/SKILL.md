---
name: mergerequests
description: >-
  Create merge requests (assigned to the user), review merge requests, work on them (fixes, follow-ups) and answer
  review threads in the tine-dev AI coding setup (gitlab-mcp + devctl). Use when the user mentions a merge request /
  MR (e.g. "MR 9568", "!9568"), asks to create / open an MR, for a review, review comments, or code changes / tests
  on the code of a merge request. Also for a failed upward merge (CI job "merge", "fix the merge of job ...").
license: AGPL-3.0
metadata:
  author: Cornelius Weiss with Claude Code
  version: "1.8"
---

# Merge requests

## Tooling

In the tine-dev AI coding setup the client has no docker access and no git credentials. It uses two MCP servers:

* **gitlab-mcp**: read MRs, diffs, discussions, pipelines and job logs; create threads and replies, resolve threads,
  open MRs. `project_id` = the URL-encoded path of the project in gitlab (from `git remote get-url origin`, e.g.
  `group%2Fproject`). If gitlab is reachable only from an internal network / VPN, a 403 "Request forbidden by
  administrative rules" means: not reachable, tell the user, don't retry.
  A 403 `insufficient_granular_scope` names the permission the token of gitlab-mcp lacks (e.g. `[Pipeline: Read]`
  for the jobs of a pipeline). A plain MR comment (`create_merge_request_note`) needs `[Work Item: Create]` -
  without it, post the same text as a thread (`create_merge_request_thread`).
  Attachments (`/uploads/<secret>/<file name>` in descriptions / notes): images inline with `download_attachment`
  (toolset `users`), other files with devctl `gitlab_attachment`.
* **devctl**: `fetch`, `push`, `change_branch`, `tine_console`, `exec` (web, e2etests), `up`, `restart_webpack`,
  `ps`, `logs`, `data_list` (datasets; `data_use`, `data_drop`, `cleanup` only when the user asks, see skill `coding`),
  `gitlab_artifact` (a file of job artifacts, e.g. a screenshot), `gitlab_attachment` (an attachment of an issue / MR,
  e.g. a docx), `gitlab_upload` (a file - image, pdf, log, ... - for an MR description / note or an issue).

### Missing or insufficient gitlab tokens

The user creates the tokens, the client never sees or handles them. When gitlab-mcp answers 401 (no / invalid /
expired token) or 403 `insufficient_granular_scope`, or devctl `fetch` / `push` fail with an authentication error
(`GITLAB_GIT_TOKEN`), don't retry. Tell the user what failed and give them the token script to copy:

1. The script is `scripts/gitlab/create-tokens.js` of tine-dev (the client doesn't see it): projects and permissions
   are at the top. If a permission is missing that the script doesn't request yet, name it (the permission names:
   GraphQL query `accessTokenPermissions`, e.g. `create_work_item`) - the user adds it there (and in tine-dev for
   everyone).
2. Instructions: log in to gitlab in the browser, open the developer console on any gitlab page, paste the script,
   Enter. It creates `GITLAB_ACCESS_TOKEN` and `GITLAB_GIT_TOKEN` and prints the lines for the `.env` of tine-dev.
3. Then: put them into `.env` of tine-dev and recreate in tine-dev on the host:
   `eval "$(./console docker:composestring) up -d gitlab-mcp devctl"` (devctl uses both tokens: git, `gitlab_artifact`
   / `gitlab_upload`; `./console docker:up` skips both services). New tokens don't replace old ones - revoke those in
   gitlab (avatar → Preferences → Access tokens).

Never ask the user to paste a token into the chat.

The checkout is `/workspace/tine20`. Its `.git/config` and hooks are read-only for the client, so:

* run git with `-c safe.directory=*` if git complains about the ownership
* `git checkout --no-track -b ...` - tracking would write the config
* no `git submodule update` (writes `.git/modules`) - devctl `change_branch` updates the submodules. Never commit
  the submodule pointer by accident.

## Just a review (no code changes, no tests)

Read everything via gitlab-mcp, no checkout needed:

1. `get_merge_request` (title, description, `diff_refs`, target branch), `list_merge_request_changed_files`,
   `get_merge_request_file_diff` for the files, `mr_discussions` (existing threads).
2. Read the code around the changes (local checkout of the target branch, or `get_file_contents` with `ref`).
3. Write the review (see "Reviews").

## Code changes or tests on an MR

Like switching a branch in skill `coding` (keep the local branch up to date with origin, stop on divergence),
with the MR specifics:

1. **Get the branch:** devctl `fetch` with `branch` = source branch of the MR. It is then available as
   `origin/<branch>`.
2. **Check out:**
   * own MR (`pu/<you>/...`): `git checkout --no-track -b <branch> origin/<branch>` (or, if the branch exists
     locally, check it out and `git merge --ff-only origin/<branch>`)
   * MR of someone else: never commit to their branch - create an own branch on top of it:
     `git checkout --no-track -b pu/<you>/<topic> origin/<their branch>`
3. **Apply the branch to the stack:** devctl `change_branch` (pull of the images, composer, npm, webpack, cache,
   dataset). Takes minutes. Without it the stack runs the new code against the database of the previous branch:
   login hangs, tests fail for no reason.
4. **Database:** the line `Dataset: ...` of `change_branch` says whether it reinstalled (profile `ai`: on every
   change). Otherwise `change_branch` with `reinstall: true` (or `tine_console` `install` for a dataset never
   installed before); `demodata: true` if tests need demo data (includes the reinstall). Reinstall drops the data
   of that dataset - fine for MR branches, ask before doing it on the user's own working branch.
5. **Run tests:** PHPUnit via `tine_console` `test` (e.g. `args: ["Admin_Controller_SchedulerTaskTest"]`), e2e tests
   via `exec` in `e2etests` (`npm test src/test/...`), see the skills `phpunit` and `e2etests` of the tine repo. Only the
   tests the change needs, the full suites run in the CI (skill `contributing`, "Which tests to run"). For a quick check of
   a JS fix a small puppeteer script in `tests/e2etests` run via `exec` works too (e.g. on the login page, which loads
   ExtJS without login) - never commit it.
6. **Commit:** as in skill `contributing` - only when the user asks.
7. **Push:** devctl `push` (only own branches `pu/<you>/...`, `force: true` = force with lease after amend/rebase -
   no extra OK needed, see skill `coding`, step "Push").
8. **MR:** see "Create a merge request" below. For a fix on top of someone else's MR: target branch = their
   source branch, and link it in the review thread of the original MR.
9. **Afterwards:** tell the user which branch the checkout and the stack are on now; offer to switch back
   (checkout + `change_branch`).

## Create a merge request

Conventions (title, description, assignee, `.agents` changes): skill `contributing` of the tine repo, "Merge
request" (read it from `origin/main` if the checkout doesn't have it). For every new MR, only after the user asked:

1. **Push first** (devctl `push`), then gitlab-mcp `create_merge_request`: `target_branch`, `title`,
   `remove_source_branch: true`, `squash: false` (the gitlab project preselects squash, the commits are merged as
   they are - see skill `contributing`), labels if needed (e.g. `allow-failure-prevent-dot-agents-changes`). Labels
   count from the next pipeline on: after adding one later, a retry is not enough - push the branch rebased onto the
   current target branch.
2. **Description** as in skill `contributing`, ending with a line naming the client, e.g.
   "🤖 Generated with [Claude Code](https://claude.com/claude-code)" or "🤖 Generated with opencode".
3. **Assign it to the user:** the gitlab token belongs to the user, so the user is the author of the MR - pass
   `assignee_ids: [<user's gitlab id>]` (known from a former MR) or set it afterwards with `update_merge_request`
   (`author.id` of the `create_merge_request` result). Reviewers only when the user names them.
4. Tell the user the MR link (and later the pipeline result if asked).

## Failed pipeline

The procedure (rebase first, random fails are fixed - in the same MR if it isn't a draft and targets the oldest
major branch with the test, otherwise in an own MR) is in skill `contributing`, "Failed pipeline".
With the tools here:

1. **Rebase:** devctl `fetch` of the source and the target branch, `git rebase origin/<target branch>`, devctl
   `push` with `force: true`. A rebase that stops on a file the MR changes although `git status` shows no local
   changes: `git update-index --refresh`, then `git rebase --continue` (stale index stat on the mount).
2. **Failing test:** `list_pipeline_jobs` (`scope: failed`), `get_pipeline_job_output` (`offset` counts from the end
   of the log - the e2e summary is in the last ~120 lines) or `get_pipeline_test_report` (with `jmespath`, e.g.
   `test_suites[].test_cases[?status=='failed'].name`). Artifacts (e.g. screenshots of failed e2e tests): devctl
   `gitlab_artifact` (project, job id, path in the artifacts - from the job log) saves the file in
   `/workspace/gitlab-files`, then Read it (gitlab-mcp returns binary artifacts as text - not usable). Screenshots of
   failed e2e tests: `tests/e2etests/screenshots/Error/<test name>` + page index + `.png` (tine `setupTests.js`), the
   test name with every run of non-alphanumeric chars as `_`, from the `●` lines of the log (`● Crew scheduling ›
   save changes` -> `Crew_scheduling_save_changes1.png`, index 1: the first tab is empty and skipped).
3. **Other pipelines** of the target branch / other MRs: `list_pipelines`, `list_merge_request_pipelines`.
4. **Reproduce** the race with a temporary e2e test / puppeteer script via `exec` in `e2etests` (never commit it,
   always `afterAll(() => lib.closeBrowser())` - otherwise jest doesn't exit and `exec` hangs until its timeout;
   run it with `timeout 300 npm test ... > /tmp/x.log 2>&1` and grep the log).
5. **Retry** (a random fail the user wants retriggered, the repeated runs of a new e2e test - skill `contributing`):
   `retry_pipeline_job` with the id of the failed / passed job (e.g. `js-e2e-tests-source`), `retry_pipeline` for
   all failed jobs of a pipeline. Both run the same code again - after a new commit or a rebase the push starts a new
   pipeline anyway. A 403 `[Job: Run]` / `[Pipeline: Update]`: the token is older than these permissions of the token
   script (see "Missing or insufficient gitlab tokens").
6. **Cancel** - only pipelines and jobs of own MRs whose code is outdated (a new push started a new pipeline of the
   MR): `cancel_pipeline` for the old pipeline, `cancel_pipeline_job` for a single job of it that still runs.
   GitLab cancels the old pipeline on its own if its running jobs are `interruptible` - check its status first.
   Never pipelines or jobs of major branches, tags, schedules or MRs of others, never merge, release, build or deploy
   jobs, never the pipeline of the current code (a flaky run is fixed, not cancelled). A 403 `[Job: Update]`: the
   token is older than this permission (see "Missing or insufficient gitlab tokens").

## Failed upward merge (CI job "merge")

The job `merge` (stage `merge1`, pipelines of the major branches) merges each major branch into the next one
(`merge_merge_upwards`: LTS → BE → (beta →) `main`, `ci/gitlab-ci/merge_jobs.yml`) and fails on a conflict. "Fix
the merge, I push": the client builds the merge commit, the user pushes it (devctl pushes only `pu/<you>/...`).
Never check out a major branch for it - the checkout of the user stays as it is.

1. **Which merge:** `get_pipeline_job_output` with `pattern: "\*\*\* merge|CONFLICT|failed!"`, `regex: true`:
   the step (`*** merge 2026.11 -> main`) and the conflicting files. devctl `fetch`, then check that it is still
   open: `git merge-base --is-ancestor origin/<from> origin/<to>` (a later job or push may have done it). Several
   failed merge jobs are mostly the same step: resolve it once, against the current heads.
2. **Merge in memory**, from the root of the checkout, with the drivers of the CI (setup.xml isn't in the local
   config):
   `git -c merge.setupxml.driver='./scripts/git/merge-setupxml-files %A %O %B' merge-tree --write-tree --name-only
   origin/<to> origin/<from>` - the tree id (with conflict markers) and the conflicting files.
3. **Code:** resolve a copy (`git show <tree>:<path>`), keep what both sides wanted - check renamed / removed
   symbols in the merged tree (`git grep <pattern> <tree>`), `node --check` / `php -l`.
4. **`.po` / `.pot` - never as text:** the branches sort the messages differently, a text merge duplicates msgids.
   The CI uses `scripts/git/merge-po-files` (gettext); the client has no gettext, so locally every po file changed on
   both sides "conflicts". Run the driver in the web container - gettext comes from the same Dockerfile
   (`ci/dockerimage/Dockerfile`, stage `base`) as the image of the merge job:
   * `git show` the merge base, `origin/<to>` and `origin/<from>` version of each file into
     `tine20/.pomerge-tmp/<name>.base|.local|.remote` (web sees `tine20/` read-only at `/usr/share/tine20`)
   * `exec` in web: copy them to `/tmp/pom`, per file `cp X.local X.out && sh
     /usr/share/scripts/git/merge-po-files X.out X.base X.remote` - without `LC_ALL`, like the CI - and copy the
     `.out` files to `/var/log/tine20/pomerge/` (= `/workspace/logs/pomerge/`, read-only in the client)
   * exit 1: messages with `#-#-#` markers (msgcat) - resolve them by hand
   * check: no duplicate msgids, nothing lost that the merged code uses (`git grep -F '<msgid>' <tree>`)
   * remove `tine20/.pomerge-tmp`, `/tmp/pom` and `/var/log/tine20/pomerge` afterwards
5. **`composer.lock`** is not merged (`-merge`): on a conflict the CI rebuilds it with `scripts/git/repairMerge.php`
   (see skill `coding`, "execute composer:"). Among other conflicts: tell the user.
6. **Commit without checkout** (temporary index; mode from `git ls-tree origin/<to> <path>`):
   ```sh
   export GIT_INDEX_FILE=<temp dir>/merge-index
   git read-tree <tree>
   git update-index --cacheinfo <mode>,$(git hash-object -w <resolved file>),<path>   # each resolved file
   tree=$(git write-tree); unset GIT_INDEX_FILE
   git commit-tree $tree -p origin/<to> -p origin/<from> -F <message>
   ```
   Message like the CI's (`Merge branch '2025.11' into 2026.11`, into `main`: `Merge branch '2026.11'`), plus the
   conflicts and how they were resolved; git identity of the user. Check: no markers
   (`git diff origin/<to> <commit> | grep '^+\(<<<<<<<\|>>>>>>>\)\|#-#-#'`), both heads are ancestors. Then
   `git update-ref refs/heads/<to> <commit> <old>` if the local `<to>` is an ancestor of `origin/<to>`.
7. **Hand over:** the commit and the conflicts; the user runs `git push origin <to>`, the next merge job continues
   with the next step.

## Reviews

The guidelines (what to check, how to write findings, English, marking agent posts, answering threads): skill
`review` of the tine repo. With the tools here:

* Findings at a line: `create_merge_request_thread` with `position` (`base_sha`, `head_sha`, `start_sha` from
  `diff_refs`, `position_type: text`, `new_path` / `old_path`, `new_line` of the changed line).
* Summary: `create_merge_request_thread` without position (or `create_merge_request_note`, see "Tooling").
* Answer / resolve threads: `create_merge_request_discussion_note`, `resolve_merge_request_thread`.
* Reproduce cheaply: `exec`, a small puppeteer script.

## Pitfalls

* New devctl tools appear in the client only after a reconnect of the MCP server or a restart of the client
  (Claude Code: `/mcp`).
* Never test with fake credentials against the real gitlab (failed logins can get the IP blocked); use a local
  fake remote.
* `exec` / `change_branch` / `tine_console` can run for minutes - wait for the result, don't start them twice.
* Server errors (page errors, broken JSON responses): read `/workspace/logs` (tine log as JSON, complete PHP
  errors), see "Read the logs" in skill `coding`.
