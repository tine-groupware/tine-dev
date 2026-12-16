---
name: board
description: >-
  Work the user's task board in gitlab (a kanban board whose columns are labels) in the tine-dev AI coding setup:
  pick up tasks from "To Do", work on them and move them to "In Progress" (also while the agent watches the pipeline
  of their merge request), "Feedback" (questions to the user) or "Ready for Test" (draft MR, pipeline green). Use
  when the user says "work the board" / "check the board", mentions the task board or one of its task issues, or
  wants to set up such a board.
license: AGPL-3.0
metadata:
  author: Paul Mehrer with Claude Code
  version: "1.10"
---

# Task board

The user queues tasks as issues in an own gitlab project; the columns of its issue board are labels. The agent
works the board only when asked ("work the board") - no polling between runs. Within a run it watches the pipelines
of its tasks until they are green (step 7, "Watch the CI").

## The board

* **Project:** an own, private gitlab project of the user, e.g. `tine20/<initials>-ki-workflow`. Its path is in
  memory - ask once if it isn't.
* **Columns** = labels with these names, case doesn't matter (`To Do` or `to do`):

  | Label | Meaning |
  |---|---|
  | `To Do` | queued; moving a task here is the user's OK to commit, push (also force push) and open a draft MR for it |
  | `In Progress` | the agent works on it, or watches the pipeline of its MR until it is green ("watching CI") |
  | `Feedback` | the agent asked questions in the issue and waits for the answer |
  | `Ready for Test` | draft MR open, its pipeline passed (2× in a row for new / fixed e2e tests), the user tests |

  Done = closed issue - the user closes it after testing. A closed issue has none of the four column labels:
  closing = `update_issue` with `state_event: close` and `labels` = its labels without the four columns (one call).
* **Label names of the project:** gitlab compares label names case-sensitively (`list_issues` with `To Do` doesn't
  find issues labelled `to do`), and `create_issue` / `update_issue` create a label that doesn't exist yet. So
  before using a column label: `list_labels` of the board project (`per_page: 100`), match the four names
  case-insensitively and use exactly the project's spelling in every call. One of the four missing: say which,
  ask the user to create it, stop.
* **Authorship:** the token of gitlab-mcp belongs to the user, so notes and label changes show the user as author.
  Start every note with `🤖 <agent>:`, `<agent>` = the name of the client (e.g. `🤖 Claude:`, `🤖 opencode:`). A note
  starting with `🤖` is an agent note (of any client), unmarked notes are the user's.

## Set up a board

1. The user runs `scripts/gitlab/create-board.js` of tine-dev in the developer console of the browser on a gitlab
   page (namespace and name at the top of the file, default `tine20/<username>-ki-workflow`): it creates the private
   project, the four labels and the board with one list per label, and keeps what exists already. The client
   doesn't create projects, labels or boards (the token doesn't allow it).
2. **Token:** the `GITLAB_ACCESS_TOKEN` needs the board project - `scripts/gitlab/create-tokens.js` adds
   `tine20/<username>-ki-workflow` on its own if it exists, another path goes into its `projects` (skill
   `mergerequests`, "Missing or insufficient gitlab tokens") and the permissions `read_work_item`,
   `create_work_item`, `update_work_item`, `read_label` (in the script). Symptom of a missing project:
   403 `insufficient_granular_scope` "[Project: Read]" on the board project while `tine20/tine20` works.
3. **Check:** `get_project`, `list_labels` (all four there, in any case?), then create a test issue with `To Do`,
   move it (`update_issue`), add a note, read it back (`list_issue_discussions`), close it (column label removed).
4. Keep the project path in memory.

## Work the board

gitlab-mcp tools: `list_labels`, `list_issues`, `get_issue`, `list_issue_discussions`, `create_issue_note`,
`update_issue`. Below, `To Do` etc. stand for the project's spelling of the label ("Label names of the project",
once per run).

**Files are exchanged only via the task**, in both directions: attachments (markdown uploads
`/uploads/<secret>/<file name>`) in the description and the notes of the task issue.

* **From the user:** the attachments are part of the task - look at them: images with gitlab-mcp
  `download_attachment` (project, secret, file name as in the link; shown inline - toolset `users`,
  `discover_tools` if it is missing), other files (docx, ics, pdf, ...) with devctl `gitlab_attachment` (project,
  link) into `/workspace/gitlab-files`. A file the task needs is missing: ask for it in the task (`Feedback`) - not
  for a path on the host or in the container.
* **To the user** (screenshots, exports, generated documents, logs, a patch, ...): write the file to
  `/workspace/gitlab-files`, upload it with devctl `gitlab_upload` (project = the board project; any type, max
  20 MB) and put the returned markdown into the 🤖 note - images are shown inline, other files as a link. Larger
  files: compress them (e.g. `gzip`), or say in the note what is missing.
* Never hand a file over as a path - in the container (`/workspace/gitlab-files`, a temp dir of the client,
  `/tmp`), in the tine checkout or on the host: the user doesn't look there. `/workspace/gitlab-files` is only the transfer dir of
  the devctl tools - remove the files of a task there when the task leaves `In Progress`. Files of the change
  itself (code, test fixtures) go into the commit / MR as usual.

1. **Fetch what's waiting - always fresh from gitlab, never from an earlier list:** the user adds tasks while a run
   is going, so a list fetched at the start is stale after the first task. In this order:
   * `Feedback` issues with an answer: an unmarked, non-system note newer than the last 🤖 note. The user answers
     in the issue and doesn't have to move it back.
   * `In Progress` issues whose last 🤖 note is a "watching CI" note of an earlier run (the session ended while
     the pipeline ran): watch them again (step 7) - starting the wait is quick, then go on here.
   * `To Do` issues in board order: `list_issues` with `labels: ["To Do"]`, `state: opened`,
     `order_by: relative_position`, `sort: asc`, `per_page: 100`. A task that comes back for rework (earlier 🤖
     notes name a branch / MR) continues on that branch and MR.

   Take only the first one, then fetch again for the next (step 8). Nothing waiting **in a fetch made just now**
   and no task waiting for its pipeline (step 7): say so and stop.

   Before the first fetch of a run: issues the user closed in gitlab keep their column label - remove it
   (`list_issues` with `state: closed` and each of the four labels, then `update_issue` with `labels` without the
   four columns).
2. **Pick up** one task: `update_issue` with `labels` = the complete new list (it replaces the labels; keep labels
   other than the four columns), here `In Progress`. Note `🤖 <agent>: started`.
3. **Start on the remote heads - before any work on the task** (a new task, a rework, a fix after a failed pipeline
   in step 7, also if fetched earlier in the run): the user and others push while a run is going (the major branches
   move on, task branches get force pushes).
   * devctl `fetch` without `branch` (the whole remote), so every `origin/*` is current.
   * Base everything on `origin/<branch>`, never on a local copy: new task branches, rebases, cherry-picks, test
     branches.
   * New task branch: `git checkout --no-track -b pu/<you>/<topic> origin/<target branch>`.
   * Existing task branch (rework, fix): `git rebase --fork-point origin/<task branch>` - like `git pull --rebase`:
     takes over what was pushed meanwhile (also a force push) and keeps only local commits that were never pushed.
     Then `git rebase origin/<target branch>` and resolve the conflicts, so the MR is mergeable and its pipeline tests
     the current target branch. For own task branches (`pu/<you>/...`) this replaces "stop and ask on divergence" of
     skill `coding`; unclear conflicts: ask (step 5).
   * After a rebase: apply it to the stack (`change_branch`, `tine_console update` - keeps the data), push with
     `force: true` (with lease), then watch its pipeline (step 7).
   * Name the base in the task note (`origin/<target branch>` and its commit), so a stale base shows.

   Only then start working.
4. **Work** per skills `coding` / `mergerequests` and the repo skill `contributing`: target branch, own branch
   `pu/<you>/<topic>` (step 3), reproduce, fix, verify, targeted tests. One task at a time - there is one checkout
   and one stack; only the pipelines of other tasks run alongside (step 7). A failing test, a failed pipeline or a
   failed upward merge: the "Duplicate check" first.
5. **Questions / blocked** (unclear requirement, a decision only the user can make - e.g. behaviour users will
   notice -, missing access): a note with concrete questions and the state so far (branch, what's done, what's
   open), files for the user attached ("Files are exchanged only via the task"). Commit the work in progress to the
   task branch and push it, so the checkout is clean for the next task. Label `Feedback`, go on with the next task.
6. **Done:** commit, push, open a **draft** MR in the tine project (skill `mergerequests`, "Create a merge request",
   title prefixed `Draft:`), assigned to the user. Note: MR link, what changed and why, what was tested (and what
   not), how to test; files for the user (e.g. screenshots, exports) attached. The task stays `In Progress` until
   its pipeline is green (step 7).
7. **Watch the CI** - a task is done when its pipeline is green, not when its MR is open. After every push of a task
   (new MR, fix, rebase) and for tasks taken up again in step 1:
   * **Old pipeline:** a pipeline of the code before the push that still runs is cancelled (skill `mergerequests`,
     "Failed pipeline", step "Cancel").
   * **Runs needed:** 2 green runs in a row if the MR adds an e2e test or fixes a flaky one, otherwise 1 - also if it
     only adds diagnostics to a flaky test (repo skill `contributing`, "New e2e tests"). A new commit, amend or rebase
     starts the count again, a known random fail of another test doesn't (see "Failed").
   * **Note** `🤖 <agent>: watching CI: pipeline <id>, run <n>/<needed>` (the marker for step 1 of a later run); the
     task stays `In Progress`.
   * **Wait** with gitlab-mcp `list_merge_request_pipelines` (the new pipeline of the push) and `wait_for_pipeline`
     (`timeout_seconds: 280` - clients abort an MCP call that is silent for too long; call it again while the
     pipeline runs). The pipeline needs neither the checkout nor the stack: meanwhile go on with the next task (back to
     1), and come back here when a wait returns. Claude Code: aborts an MCP call that is silent for 300s; it moves the
     call to the background after ~2 minutes and notifies when it returns. A client without background calls: check
     the pipeline (`get_pipeline`) between the steps of the next task.
   * **Green:** runs still missing - `retry_pipeline_job` of the e2e job of that pipeline (same code): 2025.11
     `js-e2e-tests-source`, 2026.11+ its shards `js-e2e-tests-source 1/2` and `2/2` (retry both). Then wait again for
     the pipeline. All runs green: write them into the MR description (pipeline / job ids, see `contributing`), note
     `🤖 <agent>: CI green (<runs>)`, label `Ready for Test`.
   * **Failed:** find the failing test (skill `mergerequests`, "Failed pipeline") - never only retry a failed run
     without knowing the cause. The change or the new / fixed test of the MR fails: fix it on the task branch
     (start on the remote heads as in step 3, reproduce and verify as in step 4), push, count again from run 1. A
     known random fail of another test (it failed the same way on other pipelines already, the test of the MR passed
     in that run): retry the e2e job, the count stays and that run doesn't count - name the failed test and its fix
     (own MR, or the MR / issue already working on it) in the task note. Any other fail of another test: the
     "Duplicate check" for it, then fix it as the repo skill `contributing` says ("Failed pipeline": rebase first, a
     fix in its own MR on the oldest major branch with the test - name that MR in the task note), then retry and
     count again.
   * **Blocked** (a force push the permission rules of the client refuse - Claude Code: auto mode -, a missing token
     permission - e.g. 403 `[Job: Run]` on a retry or `[Job: Update]` on a cancel, skill `mergerequests`, "Missing or
     insufficient gitlab tokens" -, a fix that needs a decision of the user):
     note with the runs so far, what fails and what is needed; label `Feedback`.
8. **Next task:** after every task (done, moved to `Feedback`, or waiting for its pipeline) go back to 1 and fetch
   again - also when the first fetch had only one task. The run ends only when a fetch made after the last task shows
   nothing waiting and no task waits for its pipeline - unless the user asked for one task only. Waiting for the last
   pipelines is part of the run: don't stop while one runs.
9. **Report** in the chat, only after that last empty fetch: per task the column it is in now, the MR link and its
   runs (e.g. "1/2 green"); which branch the checkout and the stack are on.

## Duplicate check

Failing tests, red pipelines and merge conflicts are seen by several people at once. Before fixing one, check that
it is still broken and that nobody fixed it or works on it already. For now only for these (a failing e2e /
phpunit test, a failed pipeline or job, a failed upward merge): in step 4 before the first change, in step 7 before
fixing the fail of another test. After the fetch of step 3, so `origin/*` is current.

* **Terms:** from the task and the failed job - test name and file (`● <suite> › <test>`, `<Class>::<method>`), job,
  branch; merge: the step (`<from> -> <to>`). **Since:** the date of the failing pipeline (none: of the task).
* **Still broken?**
  * Test / pipeline: `git log origin/<branch> --since=<since> -- <test file>` (and the code under test, if known) -
    a fix landed; newer pipelines of the branch (`list_pipelines` with `ref`, `updated_after: <since>`) - the job /
    test passes at a newer commit. A flaky test passes now and then: only a commit that fixes it counts.
  * Merge: done already (skill `mergerequests`, "Failed upward merge", step 1).
* **Someone on it?**
  * MRs of the tine project: `list_merge_requests` with `search` (one term per call: test, suite / class name),
    `updated_after: <since>`, `state: opened` - and `merged` (fixed on another branch, the merge forward is
    pending).
  * Branches without MR (`--format='%h %an %ad %D | %s' --date=short`):
    `git log --remotes --since=<since> -- <test file>`; merge: a merge commit prepared on another branch -
    `git log --remotes --not origin/<to> --merges --since=<since> -E --grep="^Merge branch '<from>'( into <to>)?$"`.
  * The board: `list_issues` of the board project with the same terms (`state: all`, `updated_after: <since>`) -
    other tasks on the same failure; their 🤖 notes name branch / MR.
* **Result** in the task note, with the terms searched (also "nothing found", so a missed duplicate shows):
  * Fixed meanwhile: no change; the commit / pipeline in the note, label `Feedback` (the user closes the task).
  * Someone else works on it (an MR / branch of someone else, another task): no second fix - the link in the note,
    label `Feedback` (wait, review it, take it over or fix it anyway?). An own branch / MR of an earlier task:
    continue there (rework).
  * Only part of it (e.g. 2 of 5 failing suites have a fix): work on the rest, name the others' fixes in the note.
  * In step 7: a fix of the other test exists - name it in the task note instead of a second fix.

## Rules

* The board project is private: don't reference task issues in commits / MRs of the tine project; link the MR in
  the task issue instead.
* Don't close task issues - the user does that after testing (or asks for it). When closing one, remove its column
  label in the same `update_issue` call (`labels: []` if it had no other labels - that clears them).
* Change only the four column labels; never create labels (only use names taken from `list_labels`).
* Moving a task to `To Do` is the OK to commit and push for that task only (also force push of its own branch after
  amend / rebase, skill `coding`, step "Push") - not to merge, not to touch other branches or MRs. Retrying the
  pipeline jobs of the task's own MRs (step 7) is part of it.
* Files only via the task ("Files are exchanged only via the task"). The attachments of a task may contain customer
  data and stay in the private board project: not into the tine project (public) - neither as an upload to an MR
  nor in a commit. Screenshots of the demo data for an MR are fine.
* `list_issue_discussions` returns `{items: [...]}` - jmespath `items[].notes[]`.
* **Compaction** (automatic or `/compact`): keep the board state - per task: issue, column, branch, MR, pipeline and
  runs - and the open questions per task; drop file contents, logs and tool output.