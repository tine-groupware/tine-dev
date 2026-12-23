---
name: tine-dev-env
description: "Use when working in the tine-dev repository (the Tine 2.0 Docker dev setup): starting/debugging the local dev stack (docker:up, tine:install), building the simulated-production image (./console src:build), editing compose/*.yml or the profiles (.pullup.yml / pullup.yml), datasets (table prefixes), the Tine license mechanism, or diagnosing install / license / trial banner / environment problems. Covers the dev vs prod-sim environments, the CI Dockerfile targets, the ./console command internals, and the 29-vs-30 application count."
license: AGPL-3.0
metadata:
  author: tine-dev
  version: "1.0"
---

# tine-dev environment setup

Reference for the `tine-dev` repo: a Docker-based dev environment for **Tine 2.0** (a PHP
groupware). It wraps `docker compose` plus a PHP `symfony/console` app (`./console`) to bring up
Tine and supporting services (mailstack, spam, clamav, db, cache, traefik). Two modes exist:
**dev** (default) and **simulated production** (a locally built release image).

Read this first when you need to understand how the environment is wired before editing files.

## The two environments

| | Dev (default) | Prod-sim (`src:build`) |
|---|---|---|
| profile (`.pullup.yml`) | `default`: `webpack, mailstack, xdebug, spam, broadcasthub` | `prodsim`: `build, mailstack, spam` |
| Web image | pre-built `tinegroupware/dev:<branch>-<php>` (no app code) | locally built `tinegroupware/built:*` (app baked in) |
| App source | host bind-mounted at `/usr/share/tine20` (DEVELOPMENT mode) | baked into image (RELEASE mode, compiled JS) |
| JS | webpack-dev-server container (uncompiled) | compiled FAT bundles in image |
| xdebug | yes (dev image) | **no** (built image) |
| Log level | DEBUG (7, `TINE20_LOGGER_PRIORITY=7` in `docker-compose.yml`) | NOTICE (5, `TINE20_LOGGER_PRIORITY=5` in `compose/build.yml`) |
| Apps installed (licensed) | 30 (incl. `ExampleApplication`) | 29 |
| License | `TINE20_LICENSE_PATH` in `docker-compose.yml` + `tests` mount in `compose/src-volumes.yml` | the same `TINE20_LICENSE_PATH` + single-file mount in `compose/build.yml` |

The built image **does contain the app code** (the `built` Dockerfile target copies
`/usr/share/tine20` from the `build` stage: compiled JS, RELEASE mode, `composer --no-dev`,
`ExampleApplication` removed). What is **not** baked in is the **database install** —
`./console tine:install` is still required after `docker:up` in both modes; it only performs the
DB setup and stores the license.

## Repo layout (key files)
- `console` — PHP entrypoint; registers every command (see "Console commands").
- `cli/Commands/Docker/DockerCommand.php` — base class. Builds the `docker compose` command,
  derives env (`WEB_IMAGE`, `BUILT_IMAGE`, table prefix, `IMAGE_SUFFIX`), reads the profile (`App\Pullup`: `.pullup.yml` + `pullup.yml`, legacy `pullup.json`).
  Key methods: `getComposeString()`, `getComposeEnv()`, `initCompose()`, `active($name)`,
  `updateConfig()`, `getComposeConf()`.
- `cli/Commands/Docker/DockerUpCommand.php` — `docker:up`.
- `cli/Commands/Tine/TineCommand.php` — base for `tine:*` commands (`tineInstall`,
  `tineUninstall`, `setupCli`, `tineCli`, `mailstackInit`, ...).
- `cli/Commands/Src/BuildCommand.php` — `src:build` (builds the prod image).
- `docker-compose.yml` — base services (traefik, db, cache, web). The dev `web` env sets
  `TINE20_LICENSE_PATH`, `TINE20_LOGGER_PRIORITY=7`; the source and `tests` mounts are in `compose/src-volumes.yml`.
- `compose/*.yml` — optional add-on services, merged in the order of `composeFiles` of the profile. `compose/build.yml`
  is the prod-sim override of the `web` service. `compose/lessLogs.yml` lowers the dev log level
  to NOTICE (5).
- `.pullup.yml` — profiles (`default`, `e2e`, `prodsim`, `ai`), selected with `docker:up --profile <name>` (kept in
  `data/state.json`).
- `pullup.yml` — own profiles and settings (a profile with the same name replaces the one of `.pullup.yml`).
  `src:build` writes `builtImage` here. The legacy `pullup.json` is used as long as there is no `pullup.yml`
  (`./console pullup:migrate`).
- `tine20` — **symlink to a git checkout of the Tine 2.0 project**
  (`https://github.com/tine-groupware/tine.git`); link it with `ln -s /path/to/tine/repo tine20`
  or let `./console` clone it (`BaseCommand::getTineDir()` prompts when `tine20/tine20.php` is
  missing). The CI Dockerfile is `tine20/ci/dockerimage/Dockerfile`; the license file is
  `tine20/tests/tine20/Tinebase/License/license_contract_MW-TEST-3.0.0.pem`.
- `README.md` — user-facing docs (quickstart, prod-sim flow, xdebug, certs, mailcatcher, ...).
- Tine docs: compose module `docs` serves `tine20/docs` (MkDocs, live reload) at https://docs.local.tine-dev.de/.

## Console commands (run `./console` to list)
- Docker: `docker:up`, `docker:stop`, `docker:down`, `docker:pull`, `docker:log`, `docker:cli`,
  `docker:composestring`, `docker:webpackrestart`, `docker:generateCert`.
- Tine: `tine:install`, `tine:uninstall`, `tine:reinstall`, `tine:update`, `tine:test`,
  `tine:setuptest`, `tine:demodata`, `tine:cli`, `tine:setup`, `tine:awaitdb`, `tine:clearcache`.
- Src: `src:build`, `src:changeBranch`, `src:composer`, `src:npm`, `src:npminstall`,
  `src:langHelper`.

How `./console` builds the docker command (see `DockerCommand.php`):
- `getComposeString()` →
  `WEB_IMAGE=… WEBPACK_IMAGE=… HOMEDIR=… IMAGE_SUFFIX=-arm64 TINE20_DATABASE_TABLEPREFIX=… BUILT_IMAGE=… docker compose -f docker-compose.yml -f compose/<each composeFiles entry of the profile>.yml`.
- `getComposeEnv()` derives `WEB_IMAGE`/`WEBPACK_IMAGE` from `$imageMap` (keyed by major branch;
  `main` → `tinegroupware/dev:main-8.5`; other branches, e.g. `pu/cw/foo`, get the images of their
  major branch as the CI defines it: `CUSTOMER_` + `BASE_MAJOR_COMMIT_REF_NAME` from
  `tine20/ci/ci-config.yml` of the branch, see `findMajorBranch()`), `IMAGE_SUFFIX` = `-arm64` on Apple Silicon,
  `TINE20_DATABASE_TABLEPREFIX` = the dataset (`_getTablePrefix()`: data mode `single` → `data.name`, else
  `data:use`, `tine20.tableprefix` of `cli/config.yml`, the branch without `pu/<user>/`, 8 chars, see `branchDatasetName()`), and `BUILT_IMAGE` from
  `builtImage`.
- `initCompose()` reads the profile; adds `compose/env.yml` if a
  `.env` exists.
- `active($name)` → is that compose file in the current set? Commands branch on it (e.g.
  `tine:install` runs `mailstack init`/`reset` only when mailstack is active, and always flushes
  redis before installing).

## The Tine license (most common cause of the "trial" banner)
Symptom: login page shows `tine ® trial — Please contact Metaways Infosystems GmbH to buy a valid license.`

- `TINE20_LICENSE_PATH` is **install-time only**: the container script
  `tine20/ci/dockerimage/scripts/tine20_install` appends `license='<path>'` to `setup.php --install`
  only if the var is set **and** the file exists.
- At install time the license is stored into the filesdir volume
  (`/var/lib/tine20/files/<prefix>/Tinebase/license.pem`, the `tinefiles` volume); at runtime it
  is read from there, **not** from `TINE20_LICENSE_PATH` — so it persists across `docker:up`/`docker:stop`, but **not**
  across `docker:down`: that removes the `tinefiles` volume and the `tine20-src` volumes -> reinstall (`tine:install`) after `docker:down`.
- Without a stored license → trial banner, and 5 license-gated apps are skipped at install.
- Test license (mounted in both dev and prod-sim):
  `tine20/tests/tine20/Tinebase/License/license_contract_MW-TEST-3.0.0.pem`.
- Apply to a running stack without reinstalling (flag spelling is `--setLicense`):
  ```
  ./console tine:setup "--setLicense -- file=/usr/share/tests/tine20/Tinebase/License/license_contract_MW-TEST-3.0.0.pem"
  ```
  Heavier alternative: `./console tine:reinstall`.

### Application counts
- 5 apps are license-gated: `UserManual, GDPR, EFile, OnlyOfficeIntegrator, DFCom`
  (`tine20/Tinebase/License/Abstract.php::_featureNeedsPermission`).
- With a valid license: **dev installs 30, prod-sim 29** — dev additionally has
  `ExampleApplication`, which the prod image removes. Without a license: 25 (dev) / 24 (prod-sim).
- Verify (replace `<prefix>` with `TINE20_DATABASE_TABLEPREFIX`):
  `docker exec tine20-web-1 sh -c 'mysql -h db -utine20 -ptine20pw tine20 -N -e "SELECT name FROM <prefix>applications ORDER BY name;"'`

## Building the prod image (src:build)
- `./console src:build` runs, from the `tine20` repo:
  `docker build -f ci/dockerimage/Dockerfile --target built --build-arg PHP_IMAGE=php<ver> --build-arg RELEASE=… --build-arg CODENAME=<branch> --build-arg REVISION=<git short> --tag <tag> .`
- Default tag `tinegroupware/built:local`; `--tag` is persisted to `builtImage` of `pullup.yml`
  (becomes the `BUILT_IMAGE` env for `docker:up`).
- CI Dockerfile multi-stage targets: `php8.x` → `base` (nginx/php-fpm/supervisor/cron) →
  `source` (composer install) → `jsbuild` (webpack) → `build` (RELEASE mode:
  `rm -rf ExampleApplication`, build translations, `composer install --no-dev`) → **`built`**
  (runtime image; copies the app from `build`, no xdebug, no `/usr/share/tests`).

## Full prod-sim sequence (from scratch)
```
./console docker:down   # also removes the tinefiles + tine20-src volumes; the DB is wiped with the db container
docker image prune -a -f
docker network prune -f
./console src:build
./console docker:up --profile prodsim
./console tine:install
curl -k https://tine.local.tine-dev.de/health   # verify
```
`README.md` § Simulated production environment has the everyday flow (without the prune steps).
Back to dev: `./console docker:up --profile default`.

## Log output and speed: dev vs prod-sim
The `tine:install` output differs drastically (dev ~46k lines, prod-sim ~40 lines) — this is
**log level, not different behavior**:
- Dev: `TINE20_LOGGER_PRIORITY=7` (DEBUG) in `docker-compose.yml` → every DEBUG/INFO line prints.
- Prod-sim: `compose/build.yml` sets `TINE20_LOGGER_PRIORITY=5`
  (NOTICE) → only WARN/NOTICE lines survive.
- The WARN/NOTICE lines in the prod-sim output are benign: `No valid email address`
  (Tinebase_EmailUser::checkAllowedDomain), `Custom field already exists: matrix_id`,
  `Import exception: Der Name muss eindeutig sein.` During `tine:reinstall` the uninstall phase
  also logs transient non-fatal errors (`Application Filemanager not found`,
  `Table '<prefix>applications' doesn't exist`).
- Dev installs are also slower (expected): xdebug, VirtioFS bind-mounted source on Mac,
  DEVELOPMENT mode.
- Only visible difference on the website: dev shows "Example Application" in the app menu;
  prod-sim does not.

## Gotchas
- `compose/build.yml` merges on top of the base `web` service (no `!override`): env variables and mounts of
  `docker-compose.yml` stay active in prod-sim unless `build.yml` sets them again. Don't combine it with
  `compose/src-volumes.yml` (the dev source mounts).
- The built image has **no xdebug** — never add `"xdebug"` to the `composeFiles` of a prod-sim profile
  (would break PHP-FPM startup).
- The built image contains the app code but not the DB install — `tine:install` is required after
  `docker:up` in both modes.
- `tine:install` reuses the existing DB. For a clean install use `tine:reinstall` (drops the dataset, then install)
  or `docker:down` (the DB lives in the db container, no volume: wipes all datasets).
- Dev and prod-sim share the same db container: switching with `docker:up --profile ...` keeps the data, the
  documented sequences starting with `docker:down` wipe it.
- After editing `opencode.json` or any config-time file, opencode must be restarted.
