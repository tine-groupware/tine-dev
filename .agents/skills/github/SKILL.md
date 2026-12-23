---
name: github
description: >-
  Work with GitHub issues, pull requests, discussions, releases and repository security advisories of the tine repo
  in the tine-dev AI coding setup (MCP server github / githubctl). Use when the user wants to fetch, list, search,
  create or update GitHub issues, comment on them, read, review or merge pull requests, read, create, answer or close
  GitHub discussions (labels, pinned ones), read or change a release description, or create / update (draft)
  security advisories / GHSA. Triage of new issues / PRs / discussions: skill `community`. Release day: skill
  `release`. New podcast episode: skill `podcast`.
license: AGPL-3.0
metadata:
  author: tine-dev with Claude Code
  version: "1.3"
---

# GitHub

## Tooling

The MCP server **github** (githubctl) works on one repository only (the tine repo on GitHub, set up by the user) -
the tools take no owner / repo. The client has no GitHub token and no `gh` CLI; the token stays in githubctl.

* issues: `list_issues` (`sort`, `since`), `search_issues` (GitHub search syntax, the repo is added), `get_issue`
  (with comments), `create_issue`, `update_issue`, `add_issue_comment`. They work on pull request numbers too
  (comments, labels, assignees).
* labels: `list_labels`, `create_label` (name, color, description), `add_issue_labels` (adds, keeps the others -
  `update_issue` `labels` replaces all). Only existing labels are accepted ("unknown label" - nothing was
  changed); a new label only with `create_label` after the user's OK. Labelling issues by app / area: skill
  `community`.
* pull requests: `list_pull_requests`, `get_pull_request` (head / base, mergeability, `checks` = GitHub Actions runs
  and `statuses` = commit statuses, e.g. the CLA `license/cla`, of the head commit, reviews, review comments,
  comments), `list_pull_request_files` (patches, cut when long),
  `create_pull_request_review` (`COMMENT` / `REQUEST_CHANGES` / `APPROVE`, comments at lines),
  `reply_to_review_comment`, `update_pull_request` (title, body, close / reopen), `merge_pull_request` (`sha` =
  the reviewed head - GitHub refuses if it changed). Triage, review, merge and backports: skill `community`.
* CI (GitHub Actions): `list_ci_runs` (of a commit `head_sha`, or of a branch, default `main`), `get_ci_run` (jobs
  and their failed steps), `get_ci_job_log` (end of a job log, `contains` filters lines). Re-running: web UI.
* discussions: `list_discussion_categories`, `list_discussions`, `get_discussion` (with labels, comments and
  replies), `create_discussion` (optional `labels`: existing labels of the repo), `add_discussion_comment`
  (`reply_to` = id of a top level comment), `mark_discussion_answer` (categories with answers, e.g. Q&A),
  `close_discussion` (`RESOLVED`, `OUTDATED`, `DUPLICATE`), `list_pinned_discussions`. Pinning / unpinning has no
  GitHub API - the user does it in the web UI.
* `author_association` / `authorAssociation` of issues, pull requests, reviews, comments and discussions: `OWNER`,
  `MEMBER`, `COLLABORATOR` - only a hint who is a maintainer (skill `community`: the team list in memory decides).
* releases: `get_release` (by tag; a long body comes in slices: `body_offset` = `next_body_offset`),
  `update_release` (the description only; with `keep_from` the existing body from that line on is kept, e.g.
  `"# Changelog"`, so the generated changelog is never sent back and forth). Release day: skill `release`.
* security advisories (from report files: skill `security-advisories`): `list_security_advisories`,
  `get_security_advisory`, `create_security_advisory`,
  `update_security_advisory`

## Rules

* **Issues, pull requests, reviews, comments, discussions and releases are public.** Before creating or changing
  anything, show the user the text (title, body, labels, state) and get their OK. Don't close issues / pull requests
  / discussions, change labels / assignees, approve or merge unless asked.
* **Security advisories are private drafts** until a maintainer publishes them. githubctl only creates and updates
  drafts (state `draft` or `closed`); publishing and requesting a CVE happens in the GitHub web UI - tell the user
  when the draft is ready, with its link.
* Never put details of an unpublished vulnerability (advisory content, exploit, affected code) into public
  issues, discussions, comments, commit messages or merge requests.
* An advisory description usually covers: impact, affected versions, patches (fixed versions), workarounds,
  references. Ask the user for the affected / patched version ranges and the severity (or CVSS vector) if they are
  not clear from the fix. Package: as the user says (e.g. ecosystem `composer` or `other`).
* GitHub issue references (`#123`) in tine commit messages / merge requests: only if the user wants them.

## Errors

* "GITHUB_TOKEN is not set" or HTTP 401: the user has to create / renew the token (README of tine-dev, "AI coding
  clients" → GitHub) and run `eval "$(./console docker:composestring) up -d githubctl"` in tine-dev on the host.
  Never ask for the token in the chat.
* HTTP 403 / 404: the token lacks a permission (Issues, Pull requests, Discussions, Repository security advisories:
  Read and write; releases and merging: Contents: Read and write; `checks`: Actions: Read; `statuses`: Commit
  statuses: Read) or, for advisories, the user lacks the admin / security manager role. Tell the user, don't retry.
* Merge refused: HTTP 405 (not mergeable: conflicts, required review / check missing), HTTP 409 (the head changed
  since the review - review the new commits), a PR that changes `.github/workflows` needs the token permission
  Workflows: Read and write (the user merges it in the web UI otherwise).
* "unknown label": the label doesn't exist in the repository - the user creates it (nothing was created).
* "discussions are not enabled": discussions are switched off for the repository.
