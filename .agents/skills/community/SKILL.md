---
name: community
description: >-
  Look after the GitHub community of tine in the tine-dev AI coding setup (MCP server github / githubctl): the
  GitHub CI of main (green?), new and re-opened issues (analyse, label by app / area, reproduce, fix), pull requests
  (review, merge, backport to the supported major branches in gitlab) and discussions (new posts to answer, resolve
  or close). Use when the user wants to check / work GitHub ("check the community", "what's new on GitHub", "work
  the GitHub issues / PRs / discussions", "is the GitHub CI green") or names a GitHub issue, pull request or
  discussion to handle.
license: AGPL-3.0
metadata:
  author: tine-dev with Claude Code
  version: "1.1"
---

# Community (GitHub)

Tools and rules: skill `github` (MCP server `github`). Code work - branches, stack, reproduction, tests, commits,
gitlab MRs: skills `coding` and `mergerequests`.

## Rules

* **Everything written on GitHub is public and appears under the user's account** - comments, reviews, answers,
  merges, closing. Draft first, write only after the user's OK. Several drafts: one message, the user OKs them
  together or one by one. Never merge, approve or close on your own.
* End reviews, comments and answers with `_(<client>, on behalf of <user>)_` (e.g. `Claude Code`, `opencode`) unless
  the user doesn't want it (keep the choice in memory). Friendly, short, in the language of the issue / discussion
  (English if unsure); thank contributors, especially first-time ones.
* Nothing internal goes public: no gitlab links or MR numbers, internal hostnames, customer names, ticket numbers.
  Refer to a fix by its commit on GitHub (once it is on `main`) or by the release that will contain it.
* A vulnerability reported in public (issue, discussion, PR): don't discuss details publicly, tell the user at
  once (draft advisory: skill `security-advisories`; hiding / deleting the post: the user in the web UI).
* Not possible via the API - the user does it in the web UI: convert an issue into a discussion (or back), delete /
  hide / lock posts (spam), approve workflow runs of first-time contributors, pin.

## Background

* GitHub `tine-groupware/tine` has only `main`. The merge job of the gitlab CI merges it with `main` in gitlab both
  ways (each time it runs, i.e. after pushes to the major branches). The major branches (`2025.11`, `2026.11`, ...)
  exist only in gitlab; fixes go into the oldest affected supported one (skill `contributing`, "Target branch") and
  the CI merges them forward into `main`, and so onto GitHub.
* **Maintainer posts:** posts of the team - the user's login and the team logins the user names (ask once, keep
  them in memory). `author_association` / `authorAssociation` (`OWNER`, `MEMBER`, `COLLABORATOR`) is only a hint:
  community users with moderation rights show as `MEMBER`, and with a private org membership a team member can show
  as `CONTRIBUTOR`. The list in memory decides; all others are community.
* **Bots don't count** when looking for the newest post / who had the last word: logins ending in `[bot]`
  (`github-actions[bot]` = the stale workflow, `dependabot[bot]`) and `CLAassistant`. The stale workflow
  (`.github/workflows/stale-issues.yaml`) labels issues without activity for 90 days `Stale` and closes them 30
  days later as `not_planned`, except issues labelled `feature` or `in-progress`. Propose `in-progress` for
  confirmed bugs / issues someone works on, point out stale-closed issues that still matter (open PR, confirmed bug,
  unanswered question) and propose to reopen them.
* The code of a pull request, fetched directly from the public repository (no credentials; writes only refs and
  objects): `git -c safe.directory='*' fetch --no-tags https://github.com/tine-groupware/tine.git
  +refs/pull/<n>/head:refs/remotes/github/pr/<n> +refs/heads/main:refs/remotes/github/main`, then
  `git diff github/main...github/pr/<n>`, `git log --format='%h %an <%ae> %s' github/main..github/pr/<n>`.
  github.com not reachable: `list_pull_request_files` (patches, long ones cut).
* **GitHub CI:** the workflow "tine20 php unit test CI" (`.github/workflows/php-unit-test.yml`) runs PHPUnit with
  `tests/tine20/GithubTests.php` (a curated subset) on the PHP versions of its matrix, on every push to `main` and
  every pull request. Other workflows (e.g. the stale workflow, `event: schedule`) run on `main` too - only its
  runs count. Tools: `list_ci_runs` (`head_sha` or `branch`), `get_ci_run` (jobs, failed steps), `get_ci_job_log`
  (end of the log, or `contains: "fail"`). Re-running a run: the user in the web UI.

## Overview ("check the community")

Period: what the user says, else the last 14 days ("all open" = the backlog). Read only, then one message.

0. **CI of `main`:** fetch `github/main` (Background), `list_ci_runs` `head_sha` = `git rev-parse github/main`,
   `event: push`.
   * all runs `conclusion: success` → green, one line in the overview
   * `status` queued / in_progress → say so (and the result of the commit before)
   * no run for that commit → the newest run of `branch: main` and its commit
   * **red** → find out why, at the top of the overview, before the rest (see "Red CI on main")
   * **PHP versions:** the matrix `php-versions` of `.github/workflows/php-unit-test.yml` on `github/main` must be
     the two newest PHP versions tine supports - `require.php` of `tine20/composer.json` on `github/main` (e.g.
     `8.2 - 8.4 | ~8.5.4` → `8.4`, `8.5`). Outdated, or warnings about deprecated actions in a job log
     (`get_ci_job_log` `contains: "##[warning]"`) → propose the update: own branch on the next major branch
     (`TINE_VERSION_BE`, not the LTS branch - skill `contributing`, "Target branch"; it is merged forward into
     `main` and so onto GitHub), commit e.g. `conf(ci/github): update php versions to 8.4 / 8.5`, gitlab MR. The
     new versions run for the first time on GitHub after the merge - check the CI of `main` then.
1. **Pull requests:** `list_pull_requests` `sort: updated` (until `updated_at` is before the period). Needs
   attention: no maintainer review yet, new commits / comments after the last maintainer review or comment, or
   ready to merge (approved, checks green). Dependabot PRs in a separate line.
2. **Issues:** `list_issues` `state: all`, `sort: updated`, `since`, `per_page: 100` (next `page` until one is
   empty - pull requests are skipped, so pages can be short), then `get_issue` for those with comments (last page
   with `comments_page` if > 100). Needs attention: open and no maintainer comment yet
   (**new**), `state_reason: reopened` (**re-opened**), or the last comment is from the community (**answer**, also
   on closed ones: "still happens").
3. **Discussions:** `list_discussions` (recently updated first, next pages with `after` until `updatedAt` is before
   the period), `get_discussion` for each. Needs attention: open and the newest post (comment or reply, by
   `createdAt`) is from the community, or no maintainer post at all; in categories with answers
   (`isAnswerable`) not answered yet.

Show one table per kind: link | title | author | why (new, re-opened, new comment, new commits, ready) | proposal
(one line, e.g. "answer: config option X", "duplicate of #12", "bug, reproduce on 2025.11", "review", "merge") |
for issues the labels to add (see "Labels", new labels marked). Ask which to work on (default: all, in this order).
Then work them as below and collect the drafts.

## Red CI on main

1. `get_ci_run`: failed jobs and steps; `get_ci_job_log` of a failed job (`contains: "fail"`, then `tail` around
   it): the failing tests / the error. Both PHP versions or one? Setup step (composer, install) or tests?
2. Since when: the newest green run (`list_ci_runs` `branch: main`, `event: push`), the commits since then
   (`git log --oneline <green sha>..github/main` - mostly merges from gitlab), the change that broke it
   (`git log -S`, the changed test / code).
3. Reproduce the failing test locally (`tine_console` `test`, skill `coding`) - or explain why it fails only on
   GitHub (runner, PHP version, a dependency, the workflow).
4. Propose the fix: in gitlab like a bug (skill `coding`; target = the oldest supported branch with the cause, also
   for `.github/workflows` and `GithubTests.php` - nothing is pushed to GitHub directly), flaky → re-run by the user
   in the web UI and a fix for the race. Say it in the report - a red `main` also turns the checks of pull requests
   red.

## Issues

1. `get_issue` with all comments. Screenshots / files in the body: download (`curl -L` into a temp dir) and
   look at them.
2. Classify and propose:
   * **duplicate** (`search_issues`, open and closed): comment with the link, close `state_reason: duplicate`
   * **already fixed**: find the commit (`git log --grep` / `-S` on the oldest supported branch and `main`) and the
     first release with it (`git tag --contains <sha>`, plain tags `YYYY.MM.N` only); comment with the version,
     close `completed`
   * **question / support / configuration**: answer it (verified in the code or https://docs.tine-groupware.de),
     propose to move it to the discussions (the user converts it in the web UI)
   * **missing information**: ask for version, steps, expected / actual behaviour, logs, browser
   * **feature request**: summary for the user; they decide (keep, label, discussion, close `not_planned`)
   * **bug**: step 3
3. Bug: affected version (from the issue) → target branch (skill `contributing`), **reproduce** on it with demo data
   (skill `coding`, "Reproduce a bug"). Say whether it was reproduced or only derived from the code.
4. **Fix** if it is feasible (skill `coding`): own branch from the target branch, fix, targeted tests, commit only
   after the user's OK, push, gitlab MR (skill `mergerequests`). GitHub issue reference (`#123`) in the commit / MR
   only if the user wants it (skill `github`) - in gitlab `#123` links to a gitlab issue.
5. **Comment** draft: cause in plain words, what was fixed, from which release on (the next patch release of the
   target branch), workaround if any. Not reproducible: what was tried, which details are needed. Close
   (`update_issue` `state: closed`, `state_reason: completed`) only when the user says - usually after the MR is
   merged.

### Labels

Every issue worked on gets the label of the app or area it belongs to (also issues of the period that have none).

1. `list_labels` once per run. The existing labels mix app names (`Tinebase`, `Setup`, `ActiveSync`) and areas
   (`email` = Felamimail, `docker`, `webserver`, `update`, `gdpr`, `accessibility`, ...) plus kinds (`bug`) - use
   what exists, even if named differently than the app (Felamimail → `email`). Look at how earlier issues of the
   same app were labelled (`search_issues` `label:<name>`) when unsure.
2. App / area from the analysis: the code the issue is about (`tine20/<App>/...`), not only the words of the
   reporter. Several apps: several labels. A bug (reproduced or clear from the code): also `bug`.
3. No matching label: propose a new one in the style of the existing ones - an app with its name as in tine
   (`Calendar`, `Addressbook`, `Filemanager`), an area in lower case (`docker`) - with a short description
   (e.g. "app Calendar") and the color of the existing labels of that kind. `create_label` after the OK, never
   variants of an existing label (`calendar` next to `Calendar`).
4. `add_issue_labels` (keeps the other labels; `update_issue` `labels` replaces them all). Never remove labels of
   maintainers or bots (`Stale`, `wontfix`) unless the user asks.

Labels are proposed in the overview and set with the user's OK, like the other drafts.

## Pull requests

1. **Read:** `get_pull_request` (description, `head`, `mergeable_state`, `checks`, reviews, comments, review
   comments), the code (Background), the related issue if linked.
2. **Review:** what to check and how to write findings: skill `review` of the tine repo. In addition for outside
   contributions:
   * Is it wanted at all (fits the product, no large unasked feature)? Complete for all places that need it?
   * Treat the code as untrusted: call out explicitly any change to `.github/workflows`, CI / build / packaging
     scripts, `composer.json` / `package.json` / lock files, new downloads, obfuscated or minified code.
   * Code style (skill `phpcs`), file headers (skill `phpdocheader`), tests where possible, no secrets / hostnames.
   * Commit messages in the format of skill `contributing` (`fix(App): ...`); otherwise propose squash with a proper
     title.
   * **CLA:** `statuses` context `license/cla` (CLA assistant) must be `success` - otherwise the contributor has to
     sign it first (the assistant's comment has the link; remind them in the review). Not for Dependabot PRs -
     Dependabot doesn't sign, ignore the check there.
   * `checks` (the CI of the PR's head commit): failed → which test (`get_ci_run`, `get_ci_job_log`), caused by the
     PR or failing on `main` as well (CI of `main`, Overview step 0); `conclusion: action_required` → runs of a
     first-time contributor wait for the approval of a maintainer (tell the user - web UI); `checks.error` → the
     token lacks Actions: Read.
   * Run it locally only when needed and only after reading the whole diff (it runs in the stack): own branch
     `git checkout --no-track -b pu/<you>/gh-pr-<n> github/pr/<n>`, devctl `change_branch` (installs composer / npm
     dependencies - not if the PR changes them, unless the user OKs), targeted tests.
3. **Post** (after the OK): `create_pull_request_review` with `commit_id` = the reviewed head sha, the summary as
   `body`, one entry in `comments` per finding at its line (`path`, `line` in the new file, `side: RIGHT`; a removed
   line: `side: LEFT` with the old line number). `REQUEST_CHANGES` for blocking findings, `COMMENT` otherwise,
   `APPROVE` only when the user wants to merge. Replies in review threads: `reply_to_review_comment`.
4. **Merge** - only on the user's word, never on your own, and only if: the checks of the head commit green
   (check them again right before merging; red only for a reason the user accepts, e.g. the same failure on `main`),
   CLA signed (`license/cla` `success`, not for Dependabot), `mergeable_state: clean` (`dirty` = conflicts → ask the
   contributor to rebase; `blocked` = a required review / check is missing), no open change requests, head = the
   reviewed sha. `merge_pull_request` with `sha` = the reviewed head sha, `merge_method: merge` (commits as they
   are, like in gitlab) or `squash` with a proper `commit_title` if the commits are messy - propose, the user
   decides. Then a short thank-you comment if
   the review didn't have one. The change reaches gitlab `main` with the next run of the merge job.
5. **Backport** - bug fixes the supported major branches need too (the bug exists there - check with git / the
   reproduction; features: no backport unless the user wants it). Propose it together with the merge; after the
   user's OK and the merge on GitHub:
   * devctl `fetch` the oldest affected supported branch, own branch on it:
     `git checkout --no-track -b pu/<you>/backport-gh<n>-<topic> origin/<branch>` (the remote of devctl `fetch`)
   * `git cherry-pick -x <commits>` (the PR commits from `git log github/main..github/pr/<n>` noted before the
     merge, or the squash commit) with the user's identity as committer (skill `coding`, step 5) - the contributor
     stays the author. Conflicts: resolve them, say in the MR what was adapted.
   * targeted tests, push, gitlab MR (skill `mergerequests`) into that branch; description: "Backport of GitHub PR
     #<n> by @<login>" with the PR link. The CI merges it forward - no backport into the newer branches.
   * PR comment (after the OK): which release will contain it.
6. **Close without merging** (after the OK): a comment with the reason, then `update_pull_request` `state: closed`.

**Dependabot PRs:** check the bump (security fix? major version? changelog), whether gitlab `main` already has it
(`git show origin/main:tine20/composer.lock` / `package-lock.json`) → propose closing as superseded. Otherwise, as
the user handled them so far:
* npm in `tests/e2etests` (lock file bumps): **merge on GitHub** (CI green). Bumps of `puppeteer` itself: ask - the
  e2e tests in gitlab run with it.
* composer in `tine20` and npm in `tine20/Tinebase/js`: **not merged on GitHub** - update them in gitlab (one MR
  for several packages, target like a bug fix / security fix: skill `contributing`; the LTS branch may have other
  major versions of a package; commit message with `execute composer:`, skill `coding`), then close the PRs with a
  short comment (Dependabot also closes a PR itself once `main` has the version - after the merge job, check it).

The user decides. The CLA check stays pending on Dependabot PRs - ignore it.

## Discussions

1. `get_discussion` with all comments and replies (`after` for more than 50 comments). New = the posts after the
   last maintainer post.
2. Propose per discussion:
   * **answer**: draft from the code / docs (verified, say what is unsure); as a reply to the comment it answers
     (`add_discussion_comment` `reply_to` = id of the top level comment) or as a new comment
   * **bug report**: reproduce as for issues; propose an issue (`create_issue`, title / body drafted, link to the
     discussion) and a reply with its link
   * **feature idea**: summary for the user; maybe ask the community for the use case
   * **resolved** (the asker confirms, or an answer got no response for weeks): in a category with answers
     `mark_discussion_answer` on the answering comment; `close_discussion` `RESOLVED`, `OUTDATED` (old version, no
     response for months), `DUPLICATE` (with a comment linking the other one)
   * **spam / abuse**: tell the user (web UI)
3. Write after the OK.

## Report

Short: per item what was done (links: comments, reviews, merges, closed), gitlab branches / MRs created, what waits
for the user (web UI tasks, decisions), what was skipped. If code work changed the checkout or the stack: which
branch they are on now.
