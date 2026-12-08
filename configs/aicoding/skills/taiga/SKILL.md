---
name: taiga
description: >-
  Work with Taiga user stories of the configured Taiga project in the tine-dev AI coding setup (MCP server taiga /
  taigactl). Use when the user wants to list, search, read, create or update Taiga user stories ("US", "#12" in
  Taiga), change their status, assignee, sprint or tags, or comment on them.
license: AGPL-3.0
metadata:
  author: tine-dev with Claude Code
  version: "1.2"
---

# Taiga

## Tooling

The MCP server **taiga** (taigactl) works on one Taiga project only (set up by the user) - the tools take no
project. The client has no Taiga credentials; they stay in taigactl.

**Access:** only user stories with the access tag (`public-ai` unless the user configured another one - the tool
descriptions name it) are visible and changeable. User stories you create get the tag, and updates keep it. Other
stories don't appear in lists, and `get_user_story` etc. answer "not accessible via taigactl". Don't try to work
around this - a person grants access by adding the tag in Taiga; ask the user if you need a story without it.

* `get_project`: statuses, members (usernames), open sprints, tags - the names the other tools take. Call it
  before using a status / assignee / sprint you haven't seen yet.
* `list_user_stories` (filters: `q`, `status`, `closed`, `assigned_to`, `milestone` - `""` = backlog -, `tags`;
  30 per page), `get_user_story` (by `ref`, with description and comments)
* `create_user_story`, `update_user_story` (given fields only; `tags` replace the existing ones; `assigned_to` /
  `milestone` `""` clears them; optional `comment` in the same change), `add_user_story_comment`
* User stories are addressed by their **ref** (the `#number` in Taiga), not the internal id. Deleting is not
  possible.

## Rules

* Before creating a user story or changing one (status, assignee, sprint, tags, text), show the user what you'll
  write and get their OK - unless they asked for exactly that change.
* Updating `tags` replaces all tags: read the story first and pass the complete new list.
* The Taiga project may be visible to people outside the team: no secrets, tokens or details of unpublished
  vulnerabilities in stories or comments.
* Taiga references (`#12`) in tine commit messages / merge requests: only if the user wants them.

## Errors

* "TAIGA_URL is not set", "Taiga login failed" or HTTP 401: the user has to set / fix the Taiga settings (README of
  tine-dev, "AI coding clients" → Taiga) and run `eval "$(./console docker:composestring) up -d taigactl"` in
  tine-dev on the host. Never ask for credentials in the chat.
* HTTP 403 / 404: the Taiga user lacks access to the project, or the story doesn't exist. Tell the user, don't retry.
* "not accessible via taigactl": the story lacks the access tag. Tell the user, don't retry.
* "unknown status / member / sprint": the error lists the existing names - use one of them or ask the user.
