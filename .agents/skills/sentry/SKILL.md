---
name: sentry
description: >-
  Work with Sentry issues (errors reported by tine installations) in the tine-dev AI coding setup (MCP server sentry /
  sentryctl, only in clients with a private LLM). Use when the user mentions Sentry, a Sentry issue (short id like
  "PROJECT-1A2" or a Sentry link) or wants to look at / fix errors reported to Sentry.
license: AGPL-3.0
metadata:
  author: tine-dev with Claude Code
  version: "1.0"
---

# Sentry

## Only with a private LLM

Sentry events contain customer data: e-mail addresses, user names, host names, IPs, URLs, request data, function
arguments, local variables. They may only be processed by a private LLM (self-hosted, or under a contract that
allows it) - never by a public one.

* The MCP server **sentry** (sentryctl) is only connected to clients of a private LLM (set up by the user). If it
  isn't among your tools, this client must not get Sentry data: say so and stop. Don't work around it - no direct
  requests to Sentry, no Sentry tokens, and don't ask the user to paste issues, events or stack traces into the chat.
  The user can hand the task to a client of the private LLM.
* opencode: in this setup the client with the private LLM; its config allows no other LLM provider.

## Tooling

sentryctl works on one Sentry organization (maybe limited to some projects, set up by the user) - the tools take no
organization. The client has no Sentry credentials; they stay in sentryctl.

* `list_projects`: the accessible projects (slugs for the other tools).
* `list_issues` (`project` - default all -, `query` - Sentry search, default `is:unresolved`, e.g.
  `is:unresolved release:2025.11.5` or a text -, `sort` - `date` (last seen, default), `new`, `freq`, `user` -,
  `period` `24h` / `14d`, `cursor`; 25 per page).
* `get_issue` (`issue`: short id, numeric id or link; `event`: `latest` (default), `oldest` or an event id;
  `vars`: local variables of the stack frames; `breadcrumbs`: how many, default 20): the issue with one event -
  exception, stack trace (innermost frame last, source context of in-app frames), breadcrumbs, request, tags,
  contexts, release, user.
* `list_events` (`issue`, `cursor`): the events of an issue - release, environment, server, url per event.
* Only if the user set it up (`SENTRYCTL_WRITE`): `update_issue` (status `resolved`, `resolved_in_next_release`,
  `unresolved`, `ignored`, optional `comment`), `add_issue_comment`.

## Working on an issue

1. `get_issue`: the exception, the in-app frames and the release (tag `release`, e.g. `2025.11.5`) tell where and in
   which version. Several events (`list_events`): same release / server / url, or different ones?
2. The fix goes to the major branch of the release (`2025.11.5` → `2025.11`) or the oldest supported one - repo skill
   `contributing` of the tine repo; reproduce, fix and test per skill `coding`, merge request per skill
   `mergerequests`.
3. Reproduce with demo data: rebuild the situation of the event (record types, configuration, request) without its
   customer data.
4. Only if the user asks: comment the merge request link on the issue, resolve it (`resolved_in_next_release`).

## Rules

* **No event data outside the session:** commits, merge requests, gitlab / GitHub issues, review threads, Taiga,
  task board notes, tests and their fixtures, logs you upload - none of them get e-mail addresses, names, user names,
  host names, IPs, customer URLs, request / argument values or SQL with data from Sentry. Describe the error in general
  terms (exception, class / method, what triggers it) and refer to the issue by its short id; no Sentry links (the
  host is internal).
* Changing an issue (status, comment): only when the user asks for exactly that, or after showing what you'll do and
  getting their OK - the team works with the same issues.

## Errors

* Tools missing: see "Only with a private LLM". In the client of the private LLM: the user has to set up sentryctl
  (README of tine-dev, "AI coding clients" → Sentry).
* "SENTRY_URL is not set", HTTP 401: the user has to set / fix the settings and run
  `eval "$(./console docker:composestring) up -d sentryctl"` in tine-dev on the host. Never ask for tokens in the
  chat.
* HTTP 403: the Sentry token lacks a scope (`event:write` for changes) or access to the project. HTTP 404: the issue
  doesn't exist (or wrong organization). "not accessible via sentryctl" / "unknown project": not in the projects the
  user allowed. Tell the user, don't retry.
* "sentryctl is read-only": changes are not set up (`SENTRYCTL_WRITE`) - tell the user.
