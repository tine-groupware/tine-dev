---
name: taiga
description: >-
  Work with Taiga user stories of the configured Taiga projects in the tine-dev AI coding setup (MCP server taiga /
  taigactl, one or several instances). Use when the user wants to list, search, read, create or update Taiga user
  stories ("US", "#12" in Taiga), change their status, assignee, sprint or tags, comment on them or attach files.
license: AGPL-3.0
metadata:
  author: tine-dev with Claude Code
  version: "1.5"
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
level or a lower one, by a tag in Taiga - `public-ai` (all levels), `contracted-ai` (contracted and private),
`private-ai` (private): at the story (its own tag goes first), else at its epics if one of them has a level tag (then
all need one, the strictest counts, the project doesn't), else at the project (project tags). Other stories don't
appear in lists, and `get_user_story` answers "not readable for this client". Don't try to work around this - a
person releases a story in Taiga; ask the user if you need a story you can't read. Stories have `ai_level` (the
lowest level that reads them) and `ai_level_source` (`story`, `epic`, `project`).

* **Stories you can't read:** only `add_user_story_comment`, `add_user_story_attachment` and changing / deleting your
  own comments and attachments - and only if your twin is assigned to the story and a member of the project (a person
  assigns it to hand you the story, e.g. to report back on it). The answer leaves out the content of the story. Do it
  only when the user asked for exactly this (e.g. "comment the MR link on #12"). Status, text, tags of such a story:
  not possible, tell the user.
* **No writing down:** when you write content (text, tags, a comment, an attachment) to a story a lower level reads,
  taigactl lifts it to your level first (`lifted` in the answer: from / to) - weaker models don't read it anymore. Say
  so in your answer to the user. Status, assignee or sprint alone don't lift. Only people lower a story again.
* **Twins only people assign** (`assigned_to` of a twin - `<person>-agent-<name>` - is refused, also your own):
  assigning lets an agent write to a story it can't read. Assign people only.
* Level tags (`public-ai`, `contracted-ai`, `private-ai`) only people set or remove: user stories you create get the
  tag of your level, updates keep the level tags, and taigactl refuses them in the tags you send.
* Never copy content of a story into one with a lower `ai_level` by other means (e.g. into a story of another
  instance) - a weaker model would read it there.
* User stories you create start in the inbox status of the project (`get_project`: `ai_access.inbox_status`) - a
  person moves them on; without an inbox status creating isn't possible. Writes are rate limited per story and hour,
  creates per hour and day.

* `get_project`: statuses, members (usernames), open sprints, tags - the names the other tools take - and
  `ai_access` (your level, your twin, the inbox status, whether epics count). Call it before using a status /
  assignee / sprint you haven't seen yet.
* `list_user_stories` (filters: `q`, `status`, `closed`, `assigned_to`, `milestone` - `""` = backlog -, `tags`;
  30 per page; `total_count` `null`: not counted, `has_next_page` tells if there are more), `get_user_story` (by
  `ref`, with description, comments with their `id`, and attachments)
* `create_user_story` (no status - the inbox status), `update_user_story` (readable stories; given fields only;
  `tags` replace the existing ones; `assigned_to` / `milestone` `""` clears them; optional `comment` in the same
  change)
* `add_user_story_comment` (answer: `comment_id`), `edit_user_story_comment` / `delete_user_story_comment`
  (`comment_id`; only your twin's comments)
* `add_user_story_attachment`: a file you put into `/workspace/gitlab-files` first (`file`: its name there, e.g.
  `screenshot.png`; taigactl reads that directory) or small content as `content_base64` with `name`;
  `delete_user_story_attachment` (`attachment_id`; only your twin's attachments - to replace one, delete it and add
  the new one). Remove your files from `/workspace/gitlab-files` afterwards.
* User stories are addressed by their **ref** (the `#number` in Taiga), not the internal id. Deleting user stories
  is not possible.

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
* "not readable for this client": the story isn't released for your AI level. Tell the user, don't retry.
* "... if its twin "..." is assigned to the story": writing to a story you can't read needs the assignment of your
  twin in Taiga - tell the user, a person decides.
* "taigactl can't tell which Taiga user it acts as": taiga-auth doesn't allow agent tokens `/api/v1/users/me` - the
  user has to update taiga-auth; comments on readable stories still work.
* "only its own comments / attachments": the comment / attachment is someone else's - leave it.
* "no inbox status": creating needs `TAIGA_INBOX_STATUS` (or `inbox_status` of the instance) - tell the user.
* "rate limit": too many writes - tell the user, don't retry right away.
* "file: ... not found in the files directory": put the file into `/workspace/gitlab-files` first and pass its name.
* "tags: ... release user stories for AI models": you sent a level tag - leave it out, only people set them.
* "unknown status / member / sprint": the error lists the existing names - use one of them or ask the user.
* "unknown tool: get_user_story (the tools are prefixed ...)": several instances are configured - use the prefixed
  tools.
