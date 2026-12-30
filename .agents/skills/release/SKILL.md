---
name: release
description: >-
  Release day of tine in the tine-dev AI coding setup (MCP server github / githubctl, git in /workspace/tine20):
  summary of the most important features and fixes, the notes of the commits marked "@releasenotes", announcement
  discussion (label "release"), patched versions of the draft security advisories the user publishes, and the release
  description (Summary, Upgrade Notes, Security Issues with credits, Discussion link) of a GitHub release. Use when
  the user says it is release day, names a release version to announce (e.g. "release 2026.11.2"), or wants the
  release notes / announcement of a release.
license: AGPL-3.0
metadata:
  author: tine-dev with Claude Code
  version: "1.3"
---

# Release day

Everything here is **public** once written (discussion, release description, published advisories). Nothing is
written before the user has seen all texts and said OK. The user publishes the advisories and pins / unpins the
discussions in the GitHub web UI - githubctl can't (advisories are draft-only, pinning has no GitHub API).

Tools: MCP server `github` (skill `github`): `get_release`, `update_release`, `list_discussions`,
`get_discussion`, `list_pinned_discussions`, `create_discussion`, `list_security_advisories`,
`get_security_advisory`, `update_security_advisory`. git (read only) in the tine checkout `/workspace/tine20`;
devctl `fetch` (whole remote) if a tag is missing. Repo skill `changelog` (tine repo) for the summary (step 1.2).

## Input

- **Version** of the release, e.g. `2026.11.2` (`<major>.<n>`, major line `2026.11`). Ask if not given.
- **Reference version**: the plain release tag (`YYYY.MM.N` only) directly before the version in its line, e.g.
  `2026.11.1` for `2026.11.2`: `git tag -l '2026.11.*' | grep -E '^[0-9]{4}\.[0-9]{2}\.[0-9]+$' | sort -V`. The first
  release of a line has none: ask the user.
- **Same-day releases** (e.g. the LTS release `2025.11.20` next to `2026.11.2`): plain release tags (`YYYY.MM.N`
  only - ignore tags with any suffix) created on the same day as the version:
  `git for-each-ref --sort=-creatordate --format='%(refname:short) %(creatordate:short)' refs/tags` - confirm them
  with the user. They only matter for patched versions and the announcement text.
- **Codename** of each major line (e.g. `Mats`, `Liva`): from the titles of earlier release discussions
  (`list_discussions`, category `announcements`, titles like `New release: "<codename>" <version>`). Ask if none.

## Before the tag: the What's new texts

The rest of this skill runs after the CI created the release. The "What's new" texts (tine shows them to the users after
an update, files `tine20/Tinebase/changelog/<version>.<language>.md`) must be in the repository **before** the tag is
set. So when the user prepares a release and its tag doesn't exist yet: write them with the repo skill `changelog`,
section "What's new texts" (where to read it: step 1.2). Only for branches that have the directory. The user merges
them and sets the tag, then continue with step 1.

## 1. Collect (read only)

1. **Release:** `get_release` with the version. Missing → the CI hasn't created the release yet; stop and tell the
   user. The body has the generated part from the line `# Changelog` on (`### Features`, `### Bugfixes`,
   `### Tweaks`, lines like `[<hash>](<commit url>) fix(Calendar): ...`) and above it a head (usually
   `# Releasenotes`, sometimes a PDF line or other sections the user added). Read the rest with `body_offset` =
   `next_body_offset` while it is not null. No `# Changelog` line → ask the user how to proceed.
2. **Summary:** from the repo skill `changelog` - read `/workspace/tine20/.agents/skills/changelog/SKILL.md`; if the
   checked out branch doesn't have it: `git show origin/main:.agents/skills/changelog/SKILL.md`. Follow it in
   `/workspace/tine20` with the version and the reference version (no extra confirmation, step 2 shows the range).
   It writes `/workspace/gitlab-files/changelog-<version>.md`: the changelog of `scripts/git/changelog.sh` and a
   summary of the most important features and bugfixes. What to pick and how to word it is defined there, here only
   what differs for the public release:
   - The 3-8 most important bullets of both lists, features first, as one flat list (`<App>: ...`, one short line
     each).
   - No security fixes, not even hinted at (the summary of the skill `changelog` has them) - they are in Security
     Issues.
   - The notes of step 1.3 for users are always in it.

   The file is only the source of the summary: it is not published, and the generated `# Changelog` of the release
   stays as the CI wrote it.
3. **Notes of the commits:** developers mark what belongs into the release notes with `@releasenotes` in the commit
   message (repo skill `contributing`, "Commit": config changes, own templates to adapt, PHP versions, ...). The
   changelog shows only the subjects, so read the commits:
   `git log --no-merges --grep='@releasenotes' --format='%h %s%n%b%n--' <reference version>..<version>`
   (devctl `fetch` if a tag is missing). A note is the text after `@releasenotes` (`:` optional) up to an empty
   line, the next `@` marker (`@usermanual`, another `@releasenotes`) or the trailers (`Co-Authored-By:`, ...); a
   bare `@releasenotes` means the subject. Each note goes into the release head:
   - something administrators have to do or know before the update (a config option new / renamed / removed, a
     changed default, own templates to adapt, PHP / database versions): **Upgrade Notes**
   - otherwise (a change for users): a bullet of the Summary, also if it wouldn't be among the most important
   Same-day releases: collect their notes too (their own range) and show them in step 2 - the user decides whether
   they go into this release head (such a release often has no GitHub release).
   **What's new texts:** does the tag have the directory (`git ls-tree -d <version> tine20/Tinebase/changelog`)? Then
   check for the texts: `git ls-tree --name-only <version> tine20/Tinebase/changelog/` lists `<version>.en.md` and
   `<version>.de.md`. If one is missing, say so in step 2: users see no changes after this update (or the English
   text), and it can't be added to this release any more. If they exist, use them as a source of the Summary, so both
   name the same changes.
4. **Draft advisories:** `list_security_advisories` `state: draft`, `per_page: 100`, then
   `get_security_advisory` for each (summary, severity, `vulnerabilities`, credits). The user decides which of them
   go out with this release (step 2) - no checks of fixes or commits here, the user publishes them.
   - `patched_versions` = the version and the confirmed same-day releases, the version first, comma separated
     (e.g. `2026.11.2, 2025.11.20`). Per advisory the user can leave out a release.
   - Keep `vulnerable_version_range` as it is, but point out odd ones: in GitHub's range syntax a comma means
     AND, so `<= 2026.11.1, <= 2025.11.19` means `<= 2025.11.19`. Correct is one `vulnerabilities` entry per release
     line, each with its own patched version (e.g. `>= 2026.11.0, <= 2026.11.1` → `2026.11.2` and
     `<= 2025.11.19` → `2025.11.20`) - propose it, change it only with the user's OK.
   - The description becomes public when the user publishes: point out internal URLs / hostnames, secrets or
     customer data in it - the user fixes them before publishing.
5. **Previous release discussion:** `list_pinned_discussions` - the pinned discussion in Announcements with a
   release title (`New ... release: "<codename>" <version>`) of another version. Not by label alone: other
   announcements (e.g. podcasts) carry `release` too and stay pinned. None pinned → nothing to unpin.
6. **Existing state (re-run):** a discussion in Announcements with the version in its title already exists → reuse
   it, don't create a second one. Advisories that already have the patched versions → nothing to do for them.

## 2. Show everything, wait for one OK

In one message:

- **Discussion** (category `Announcements`, labels `release`, plus `security` for a security release - as the
  earlier release discussions), title by the kind of release:
  - patch number 1: `New major release: "<codename>" <version>`
  - with advisories going out: `New security release: "<codename>" <version>`
  - otherwise: `New release: "<codename>" <version>`

  Body in the style of the earlier ones - short, `#tinegroupware`, a link to the release (`html_url`), e.g.:
  - `We just released the new version of #tinegroupware "<codename>" <version> 🎉 Check the release notes for more
    information: <release url>`
  - with advisories, before that: `🚨 Security alert: ` and after it `It fixes several security issues (one
    security issue) - please update ASAP.` No titles or details of the advisories (not published yet), no count.
  - same-day releases with the fixes: `"<codename>" <other version> got the fixes as well.` (no link - such a
    release often has no GitHub release)
- **Advisories:** table of all drafts: GHSA (link) | summary | severity | current range | new `patched_versions` |
  credits | notes (internal URLs, odd range). Ask which of them go out with this release (all or a selection);
  only these get patched versions.
- **Release description:** the new head (the text above `# Changelog`), see "Release head" below, with the
  Security Issues of the advisories expected to be published and a placeholder for the discussion link. Name the
  range of the summary (`<reference version>..<version>`) and say that the generated changelog stays unchanged.
- **Notes of the commits** (step 1.3): commit (hash, subject), note, and where it went (Summary / Upgrade Notes) -
  also the notes of the same-day releases, and "none" if there are none.

Changes requested → adjust and show again. Only after the OK go on.

## 3. Write

Stop at the first error and report it (what was written, what not).

1. `create_discussion`: `category: "Announcements"`, title, body, `labels: ["release"]` or
   `["release", "security"]` (unless reused). Check the `labels` of the result.
   "unknown label" → nothing was created; the user creates the label `release` in the repository, then again.
2. `update_security_advisory` per chosen advisory: `vulnerabilities` = the complete current list with `patched_versions`
   set in each entry (keep package, range, functions - the list replaces the existing one), or the per-line entries
   the user agreed to. They stay drafts.
3. **Hand over** to the user, with links: each advisory to publish (`html_url`), the new discussion to pin, the
   previous one to unpin. Then wait until the user says done (or which advisories stay unpublished).
4. **Security Issues:** `list_security_advisories` `state: published` (recent ones, `published_at` after the
   previous release) and `get_security_advisory` for each - every advisory whose `patched_versions` contains the
   version, also ones the user published earlier by hand. Name the prepared advisories that are still drafts.
5. `update_release`: `tag` = version, `keep_from: "# Changelog"`, `body` = the new head. Never send the changelog.
6. `get_release` (first slice) and `list_pinned_discussions`: check the head and the pins; report what differs.

## Release head

The existing head without the skill's own sections (`## Summary`, `## Upgrade Notes`, `## Security Issues`,
`## Discussion`, each up to the next heading - from an earlier run), then these sections at its end, directly above
`# Changelog`. Other content of the head (`# Releasenotes`, PDF line, podcast, ...) stays as it is.

```markdown
## Summary
- <change 1>
- <change 2>

## Upgrade Notes
- <scope>: <note>

## Security Issues
Please update tine ASAP. Find the advisories here:
- [<summary>](<html_url>) (<severity>) - credits: [@<login>](https://github.com/<login>) (<type>), ...

## Discussion
<discussion url>
```

- Upgrade Notes: the notes of step 1.3 for administrators, one bullet each, the scope in plain words first (e.g.
  `Sales: ...`), names of config options and template snippets in backticks as in the commit. None → leave out
  the section.
- Security Issues: all published advisories of the release (step 3.4), critical → low, then by summary. Credits:
  every credited user of the advisory with its type (`remediation_developer` → `remediation developer`),
  accepted or pending; no credits → leave out ` - credits: ...`. No published advisories → leave out the section.
- Discussion: the `url` of the discussion as returned (an org discussion URL).

## Report

Links: release, discussion, published advisories. Still open: advisories not published, pin / unpin if
`list_pinned_discussions` doesn't show it yet. Remind: a CVE for an advisory is requested in the web UI; credited
users accept their credits themselves. A late publish → run the skill again (it reuses the discussion and replaces
the Security Issues section).
