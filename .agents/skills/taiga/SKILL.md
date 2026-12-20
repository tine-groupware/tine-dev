---
name: taiga
description: >-
  Work with Taiga user stories of the configured Taiga projects in the tine-dev AI coding setup (MCP server taiga /
  taigactl, one or several instances). Use when the user wants to list, search, read, create or update Taiga user
  stories ("US", "#12" in Taiga), change their status, assignee, sprint or tags, or comment on them.
license: AGPL-3.0
metadata:
  author: tine-dev with Claude Code
  version: "1.4"
---

# Taiga

## Tooling

The MCP server **taiga** (taigactl) works on the Taiga projects the user set up - each project is an **instance**,
possibly on different Taiga servers (of other organizations). The tools take no project. The client has no Taiga
credentials; they stay in taigactl - usually an agent token of taiga-auth, so changes and comments show up in Taiga
as the twin of the user ("<name> (Agent)").

**Instances:** with one instance the tools have plain names (`get_user_story`, ...). With several, every tool is
prefixed with its instance (`intern_get_user_story`, `customer_add_user_story_comment`, ...) and its description names
the project and host; the instructions of the server list the instances. Below, the plain names stand for both.

* Refs (`#12`) are per instance - each project counts its own. When the user names a story without the instance and
  there are several, ask (or find it by subject in each) - never guess.
* Use the tools of the instance the story belongs to - also for comments about it. Never copy content from one
  instance to another (e.g. internal details into the project of a customer) unless the user asks for it.

**Access - AI levels:** the client has an AI level (`public`, `contracted` or `private` - the protection level of its
models; the tool descriptions and `get_project` name it). You read only the user stories a person released for this
level or a lower one, by a tag in Taiga: `public-ai` (all levels), `contracted-ai` (contracted and private),
`private-ai` (private); a private client reads all stories of a project with the project tag `private-ai`. Other
stories don't appear in lists, and `get_user_story` answers "not readable for this client". Don't try to work around
this - a person releases a story by adding the tag in Taiga; ask the user if you need a story without it.

* Writing works without reading: `update_user_story` and `add_user_story_comment` work on every user story of the
  project, also one you can't read (the answer leaves out its content, and its tags can't be replaced). Do that only
  when the user asked for exactly this change (e.g. "comment the MR link on #12", "set #12 to done").
* Level tags (`public-ai`, `contracted-ai`, `private-ai`) only people set or remove: user stories you create get the
  tag of your level, updates keep the level tags, and taigactl refuses them in the tags you send.
* Stories have `ai_level`, the lowest level they are released for. Never copy content of a story into one with a
  lower `ai_level` (or into a new one, which gets your level) - a weaker model would read it there.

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
  write and get their OK - unless they asked for exactly that change. With several instances, name the instance.
* Updating `tags` replaces all tags: read the story first and pass the complete new list.
* The Taiga projects may be visible to people outside the team: no secrets, tokens or details of unpublished
  vulnerabilities in stories or comments.
* Taiga references (`#12`) in tine commit messages / merge requests: only if the user wants them.

## Errors

* "no Taiga project configured", "TAIGA_INSTANCES: ...", "TAIGA_TOKEN: ...", "Taiga login failed" or HTTP 401 (the
  token is expired, revoked or invalid): the user has to set / fix the Taiga settings - usually a new agent token
  (README of tine-dev, "AI coding clients" → Taiga) - and run `eval "$(./console docker:composestring) up -d
  taigactl"` in tine-dev on the host. Never ask for tokens or credentials in the chat.
* HTTP 403 "Token scope 'read' ...": the token is read only - changes need a token with "read and write". Tell the
  user, don't retry.
* HTTP 403 / 404 otherwise: the Taiga user (with a token: the twin "<name> (Agent)") lacks access to the project, or
  the story doesn't exist. Tell the user, don't retry.
* "not readable for this client": the story lacks a tag of your AI level (or a lower one). Tell the user, don't retry.
* "tags: ... release user stories for AI models": you sent a level tag - leave it out, only people set them.
* "unknown status / member / sprint": the error lists the existing names - use one of them or ask the user.
* "unknown tool: get_user_story (the tools are prefixed ...)": several instances are configured - use the prefixed
  tools.
