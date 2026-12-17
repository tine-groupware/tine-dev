# AGENTS.md

This is **tine-dev**, a Docker-based dev environment for [Tine 2.0](https://tine20.com) (a PHP
groupware). It wraps `docker compose` + a PHP `symfony/console` app (`./console`) to run Tine and
its supporting services locally.

## Read this first

Before doing environment work (starting/debugging the stack, building the simulated-production
image, editing `compose/*.yml` or the profiles (`.pullup.yml` / `pullup.yml`), or diagnosing install / license / "trial" banner
problems), read the project skill:

**[.agents/skills/tine-dev-env/SKILL.md](.agents/skills/tine-dev-env/SKILL.md)**

It documents the dev vs prod-sim environments, the `./console` command internals, the CI Dockerfile
targets, the Tine license mechanism, and common pitfalls.

## Quick orientation
- `./console` — list/run all commands (`docker:up`, `tine:install`, `src:build`, ...).
- `.pullup.yml` / `pullup.yml` (own, not committed) — profiles: which `compose/*.yml` files are active and how
  datasets (table prefixes) are used; `docker:up --profile <name>` selects one (README "pullup.yml", "Datasets").
  The legacy `pullup.json` is used as long as there is no `pullup.yml`.
- `tine20` — symlink to the Tine 2.0 source checkout (CI Dockerfile + license file live there).
- Two modes: **dev** (source bind-mounted, DEVELOPMENT mode, xdebug, webpack) and **prod-sim**
  (locally built release image via `./console src:build`, RELEASE mode, no xdebug).
- User-facing docs: `README.md`.

## Public content

This repo and the tine repo are public (GitHub). No internal hostnames / URLs, internal project paths, customer
names or customer data in skills, docs, compose files or code.

## Skills

All skills of this repo live in one place: **`.agents/skills/<name>/SKILL.md`** (the layout of the tine repo too).

- Skills of the AI coding setup: board, browser, coding, community, github, mergerequests, release,
  security-advisories, sentry, taiga - working on tine in the clients with the devctl / gitlab-mcp / githubctl /
  taigactl / sentryctl tools (sentryctl only in clients of a private LLM, see README "Sentry").
- `tine-dev-env`: working on this repo itself (stack, `./console`, images).

Who reads them:

| client | how |
|---|---|
| Claude Code container (`compose/aicoding-claude-code.yml`) | mounted read-only at `~/.claude/skills` (personal skills) |
| opencode container (`compose/aicoding-opencode.yml`) | `"skills": ["/tine-dev/.agents/skills"]` in `configs/opencode/config/opencode.json` |
| agents on the host in this repo | `.agents/skills` directly; Claude Code via the symlink `.claude/skills` -> `../.agents/skills` |

Every client sees all skills; the `description` of a skill says when it applies ("in the tine-dev AI coding setup",
"when working in the tine-dev repository"), so keep that part in new descriptions. A client may need a new session
or a restart to see a new or changed skill.

**Add / change a skill:**

- A directory `.agents/skills/<name>/` with a `SKILL.md`; the directory name is the `name` of the frontmatter.
  Frontmatter: `name`, `description` (what it does and when to use it - the agent picks skills by it),
  `license: AGPL-3.0`, `metadata` with `author` and `version` (raise it on every change).
- **Agent-agnostic:** skills are read by different clients and models. Write "the agent" / "the client", not the name
  of a client; no paths or commands of one client in the instructions. What only one client has or needs goes into a
  marked note, e.g. `Claude Code: ...`, `opencode: ...`.
- **Only what is specific to this setup:** the devctl / gitlab-mcp / githubctl / taigactl / sentryctl tools, the
  limits of the clients, the stack. Project conventions (target branch, which tests to run, merge requests, failed pipelines,
  reviews) belong into the skills of the tine repo (`.agents/skills/contributing`, `review`, maintained in the
  oldest supported major branch and merged forward) - the skills here refer to them.
- Public: see "Public content" (no internal URLs, project paths or customer data, also not in examples).
