---
name: security-advisories
description: >-
  Create draft GitHub security advisories (GHSA) for the tine repo from security reports (markdown files, one
  vulnerability per file) in the tine-dev AI coding setup, via the MCP server github (githubctl). Credits the
  reporter and adds them as collaborator. Use when the user wants to turn reports / audit findings / *.md files
  (default directory /workspace/advisories) into security advisories, or to create a draft advisory from a report.
license: AGPL-3.0
metadata:
  author: tine-dev with Claude Code
  version: "1.1"
---

# Draft security advisories from reports

Turns every `*.md` file of a directory into a **draft** repository security advisory of the tine repo. Drafts are
private; publishing and requesting a CVE is done by a maintainer in the GitHub web UI - never try to publish.

Tools (MCP server `github`, see skill `github`): `list_security_advisories`, `get_security_advisory`,
`create_security_advisory`, `update_security_advisory`.

## Input

- **Directory**: the one the user names, default `/workspace/advisories` (read-only mount of
  `tine-dev/data/advisories`, which is gitignored). Only `*.md` files directly in it, sorted by name.
- **One file = one advisory.** Expected layout of a report (deviations are fine, map what is there):

  ```
  # <title>
  commit: <audited commit>
  status: **reproduced** ... | **not reproduced** ...
  `CVSS:3.1/...` (score)          one or more vectors, the first is the main one
  CWE-<n> (name)                  one or more
  ## Summary / ## Details / ## Impact / ### Affected versions / ## Fix / ## Detection
  ```

## Steps

1. **Read all files** of the directory. Report files without a `# title` or without any content to the user and
   skip them.
2. **Duplicates:** `list_security_advisories` (`per_page` 100, no state filter: triage, draft, published, closed).
   A file whose title equals the `summary` of an existing advisory (case-insensitive, trimmed) is skipped - name
   the existing GHSA id.
3. **Ask the user** (one question, not per file):
   - the GitHub login of the reporter for credits and as collaborator (or none),
   - the credit type, default `reporter` (others: `finder`, `analyst`, `coordinator`, `remediation_developer`, ...).
   Never guess a login. Also show the plan: per file the title, the main CVSS vector + score (or severity), the
   CWE ids, the version range, and which files are skipped and why. Wait for the OK.
4. **Create** each advisory with `create_security_advisory` (mapping below), one after the other. On an error
   report it for that file and go on with the next.
5. **Collaborator:** if a login was given, `update_security_advisory` with `ghsa_id` and
   `collaborating_users` = the current `collaborating_users` of the result plus the login (the list replaces the
   existing one). If GitHub refuses the login (unknown user), report it - the draft stays.
6. **Report** a table: file → GHSA id (link) / skipped (why) / error. Remind the user that:
   - credits stay "pending" until the credited user accepts them,
   - the private fork, publishing, and the CVE request are done in the web UI,
   - the report files are not changed or deleted (read-only) - the user may remove them from
     `tine-dev/data/advisories` once the drafts are fine.

## Mapping report → advisory

| advisory field | from the report |
|----------------|-----------------|
| `summary` | the `# title`, verbatim |
| `cvss_vector_string` | the first CVSS vector (not `severity` - GitHub derives it) |
| `cwe_ids` | all `CWE-<n>` ids |
| `vulnerabilities` | `[{package: {ecosystem: "other", name: "tine-groupware/tine"}, vulnerable_version_range: ">= <oldest affected version named>"}]`; no `patched_versions` unless the report names a release with the fix; no `vulnerable_functions` (GitHub drops them for `other`) |
| `credits` | `[{login, type}]` from step 3, or none |
| `description` | the report text, restructured as below |

`description` - keep the reporter's wording, facts, code, paths and line numbers; don't add, shorten or "improve"
content. Use `###` headings in this order (leave out sections the report doesn't have):

```
### Summary
<summary text>

Audited commit: `<commit>` (`<branch, if known>`).

Status: <status line, incl. the bold reproduced / not reproduced>

### Affected versions
### Details
### Impact
### Suggested fix          (from "## Fix")
### Detection
### CVSS
- `<vector 1>` (<score>)
- `<vector 2>` (<score>) <condition from the report>

### Proof of concept and patches
The proposed fix patch and the PHPUnit regression tests against `<short commit>` are available to the
maintainers. They are not part of this text because it becomes public when the advisory is published.
```

- The commit / status / CVSS / CWE lines at the top of the report become the "Audited commit" / "Status" lines,
  the `### CVSS` section and the fields above - they don't stay as a header block.
- "attached patch" / "attached test patch" → "proposed fix patch" / "regression test" (advisories have no
  attachments); the last section says where they are. Leave it out if the report has no patch or tests.
- The text becomes public on publishing: if the report contains secrets, real credentials, customer names, real
  user data or internal hostnames / URLs, stop and ask the user before creating that advisory. Demo personas
  (`jsmith`, `pwulf`, ...) and canary values are fine.

## Updating later

- When the fix is merged: `update_security_advisory` with `vulnerabilities` (`patched_versions`, adjusted
  `vulnerable_version_range`) - always send the complete list, it replaces the existing one.
- Release day (skill `release`): the drafts the user chooses get the release as `patched_versions`; the user
  publishes them.
- Wrong report / not a vulnerability: `update_security_advisory` with `state: closed` (after asking).
