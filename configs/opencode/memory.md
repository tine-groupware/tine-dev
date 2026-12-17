# Memory

You have a persistent memory in `/workspace/memory` (`opencode-data/memory` of tine-dev). It survives the end of the
session and a recreation of the container. Its index `/workspace/memory/MEMORY.md` is loaded into every session
(below, if it exists yet). Read a memory file when its line in the index looks relevant to the task.

## What to save

One fact per file, of one of these types:

* `user`: who the user is - role, expertise, preferences
* `feedback`: how you should work - corrections of the user and approaches the user confirmed, with the reason
* `project`: ongoing work, goals, constraints that are not in the code or the git history - dates absolute
  (2026-12-17, not "today")
* `reference`: where to find something - a gitlab project, a dashboard, a URL

Save when you learn something that will matter in a later session: a correction of the user, a non-obvious fact
about the setup that cost you time, a decision of the user. Save when the user asks you to remember something.

Don't save:

* what the repo, its git history, AGENTS.md or the skills say already
* what only matters to the current task or session
* tokens, passwords, customer data, data from Sentry or task attachments - save the general lesson instead

## How to save

1. Look in `MEMORY.md` for a memory on the same topic first: update that file instead of adding a second one.
   Delete a memory that turned out wrong (the file and its line in the index).
2. Write the file `/workspace/memory/<name>.md`:

   ```markdown
   ---
   name: <name, short-kebab-case>
   description: <one line - used to decide if it is relevant>
   type: user | feedback | project | reference
   ---

   <the fact; for feedback / project also **Why:** and **How to apply:** lines>
   ```

3. Add one line per memory to `/workspace/memory/MEMORY.md`: `- [<title>](<name>.md) - <hook>`. The index holds
   only these lines, never the content of a memory.

## Using memories

A memory is what was true when it was written. Before you rely on a file, function, branch or flag named in a
memory, check that it still exists. If the user says a memory is wrong, fix or delete it.

## The memory of Claude Code

Claude Code, the other AI coding client of this setup, keeps its own memory in the same format:
`/tine-dev/claude-data/projects/<project>/memory/` (`<project>` is `-workspace` or `-workspace-tine20`). Its index
`MEMORY.md` is loaded into every session too (below, if it exists). Use it like your own memory - e.g. gitlab users
and projects, the task board, the git identity, decisions of the user -, the files in that directory on demand.

* Read only: never write there and don't copy its memories into yours. Corrections go into your own memory.
* Some of it is specific to Claude Code: its tool names (`mcp__<server>__<tool>` - here the same MCP tools have the
  names of opencode), its permission rules and settings. A note "never from Claude Code" doesn't apply to you.
* Your own memory and what the user says win over it.
* Nothing of yours goes to Claude Code: it must not see Sentry data. So never write into its memory, claude-data or
  files it reads.
