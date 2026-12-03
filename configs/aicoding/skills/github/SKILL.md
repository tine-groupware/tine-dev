---
name: github
description: >-
  Work with GitHub issues, discussions, releases and repository security advisories of the tine repo in the tine-dev
  AI coding setup (MCP server github / githubctl). Use when the user wants to fetch, list, search, create or update
  GitHub issues, comment on them, read or create GitHub discussions (labels, pinned ones), read or change a release
  description, or create / update (draft) security advisories / GHSA. Release day: skill `release`.
license: AGPL-3.0
metadata:
  author: tine-dev with Claude Code
  version: "1.1"
---

# GitHub

## Tooling

The MCP server **github** (githubctl) works on one repository only (the tine repo on GitHub, set up by the user) -
the tools take no owner / repo. The client has no GitHub token and no `gh` CLI; the token stays in githubctl.

* issues: `list_issues`, `search_issues` (GitHub search syntax, the repo is added), `get_issue` (with comments),
  `create_issue`, `update_issue`, `add_issue_comment`
* discussions: `list_discussion_categories`, `list_discussions`, `get_discussion` (with labels, comments and
  replies), `create_discussion` (optional `labels`: existing labels of the repo), `add_discussion_comment`
  (`reply_to` = id of a top level comment), `list_pinned_discussions`. Pinning / unpinning has no GitHub API - the
  user does it in the web UI.
* releases: `get_release` (by tag; a long body comes in slices: `body_offset` = `next_body_offset`),
  `update_release` (the description only; with `keep_from` the existing body from that line on is kept, e.g.
  `"# Changelog"`, so the generated changelog is never sent back and forth). Release day: skill `release`.
* security advisories (from report files: skill `security-advisories`): `list_security_advisories`,
  `get_security_advisory`, `create_security_advisory`,
  `update_security_advisory`

## Rules

* **Issues, comments, discussions and releases are public.** Before creating or changing anything, show the user
  the text (title, body, labels, state) and get their OK. Don't close issues or change labels / assignees unless asked.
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
  clients" → GitHub) and run `docker compose up -d githubctl` on the host. Never ask for the token in the chat.
* HTTP 403 / 404: the token lacks a permission (Issues, Discussions, Repository security advisories: Read and
  write; releases: Contents: Read and write) or, for advisories, the user lacks the admin / security manager role.
  Tell the user, don't retry.
* "unknown label": the label doesn't exist in the repository - the user creates it (nothing was created).
* "discussions are not enabled": discussions are switched off for the repository.
