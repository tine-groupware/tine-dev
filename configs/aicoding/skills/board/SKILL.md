---
name: board
description: >-
  Work the user's task board in gitlab (a kanban board whose columns are labels) in the tine-dev AI coding setup:
  pick up tasks from "To Do", work on them and move them to "In Progress", "Feedback" (questions to the user) or
  "Ready for Test" (draft MR). Use when the user says "work the board" / "check the board", mentions the task board
  or one of its task issues, or wants to set up such a board.
license: AGPL-3.0
metadata:
  author: Paul Mehrer with Claude Code
  version: "1.3"
---

# Task board

The user queues tasks as issues in an own gitlab project; the columns of its issue board are labels. Claude works
the board only when asked ("work the board") - no polling.

## The board

* **Project:** an own, private gitlab project of the user, e.g. `tine20/<initials>-ki-workflow`. Its path is in
  memory - ask once if it isn't.
* **Columns** = labels with these names, case doesn't matter (`To Do` or `to do`):

  | Label | Meaning |
  |---|---|
  | `To Do` | queued; moving a task here is the user's OK to commit, push (also force push) and open a draft MR for it |
  | `In Progress` | Claude works on it |
  | `Feedback` | Claude asked questions in the issue and waits for the answer |
  | `Ready for Test` | draft MR is open, the user tests |

  Done = closed issue - the user closes it after testing. A closed issue has none of the four column labels:
  closing = `update_issue` with `state_event: close` and `labels` = its labels without the four columns (one call).
* **Label names of the project:** gitlab compares label names case-sensitively (`list_issues` with `To Do` doesn't
  find issues labelled `to do`), and `create_issue` / `update_issue` create a label that doesn't exist yet. So
  before using a column label: `list_labels` of the board project (`per_page: 100`), match the four names
  case-insensitively and use exactly the project's spelling in every call. One of the four missing: say which,
  ask the user to create it, stop.
* **Authorship:** the token of gitlab-mcp belongs to the user, so notes and label changes show the user as author.
  Start every note with `🤖 Claude:` - unmarked notes are the user's.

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
* Never hand a file over as a path - in the container (`/workspace/gitlab-files`, the scratchpad, `/tmp`), in the
  tine checkout or on the host: the user doesn't look there. `/workspace/gitlab-files` is only the transfer dir of
  the devctl tools - remove the files of a task there when the task leaves `In Progress`. Files of the change
  itself (code, test fixtures) go into the commit / MR as usual.

1. **Fetch what's waiting - always fresh from gitlab, never from an earlier list:** the user adds tasks while a run
   is going, so a list fetched at the start is stale after the first task. In this order:
   * `Feedback` issues with an answer: an unmarked, non-system note newer than the last 🤖 note. The user answers
     in the issue and doesn't have to move it back.
   * `To Do` issues in board order: `list_issues` with `labels: ["To Do"]`, `state: opened`,
     `order_by: relative_position`, `sort: asc`, `per_page: 100`. A task that comes back for rework (earlier 🤖
     notes name a branch / MR) continues on that branch and MR.

   Take only the first one, then fetch again for the next (step 6). Nothing waiting **in a fetch made just now**:
   say so and stop.

   Before the first fetch of a run: issues the user closed in gitlab keep their column label - remove it
   (`list_issues` with `state: closed` and each of the four labels, then `update_issue` with `labels` without the
   four columns).
2. **Pick up** one task: `update_issue` with `labels` = the complete new list (it replaces the labels; keep labels
   other than the four columns), here `In Progress`. Note `🤖 Claude: started`.
3. **Work** per skills `coding` / `mergerequests` and the repo skill `contributing`: target branch, own branch
   `pu/<you>/<topic>`, reproduce, fix, verify, targeted tests. One task at a time - there is one checkout and one
   stack.
4. **Questions / blocked** (unclear requirement, a decision only the user can make - e.g. behaviour users will
   notice -, missing access): a note with concrete questions and the state so far (branch, what's done, what's
   open), files for the user attached ("Files are exchanged only via the task"). Commit the work in progress to the
   task branch and push it, so the checkout is clean for the next task. Label `Feedback`, go on with the next task.
5. **Done:** commit, push, open a **draft** MR in the tine project (skill `mergerequests`, "Create a merge request",
   title prefixed `Draft:`), assigned to the user. Note: MR link, what changed and why, what was tested (and what
   not), how to test; files for the user (e.g. screenshots, exports) attached. Label `Ready for Test`.
6. Next task (back to 1) until nothing is waiting - unless the user asked for one task only.
7. **Report** in the chat: per task the column it is in now and the MR link; which branch the checkout and the
   stack are on.

## Rules

* The board project is private: don't reference task issues in commits / MRs of the tine project; link the MR in
  the task issue instead.
* Don't close task issues - the user does that after testing (or asks for it). When closing one, remove its column
  label in the same `update_issue` call (`labels: []` if it had no other labels - that clears them).
* Change only the four column labels; never create labels (only use names taken from `list_labels`).
* Moving a task to `To Do` is the OK to commit and push for that task only (also force push of its own branch after
  amend / rebase, skill `coding`, step "Push") - not to merge, not to touch other branches or MRs.
* Files only via the task ("Files are exchanged only via the task"). The attachments of a task may contain customer
  data and stay in the private board project: not into the tine project (public) - neither as an upload to an MR
  nor in a commit. Screenshots of the demo data for an MR are fine.
* `list_issue_discussions` returns `{items: [...]}` - jmespath `items[].notes[]`.
