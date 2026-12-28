tine-dev (docker dev setup)
----

[[_TOC_]]

# Pullup / console

## Quickstart

Prerequisites: git, docker, php, composer, npm and your user is in the docker group. If not see "Install and Setup Docker"

Note for Mac users: install composer and npm via homebrew:
```
brew install composer
brew install node
```

1. clone this repository: 
   ```
   git clone https://github.com/tine-groupware/tine-dev.git tine-dev
   cd tine-dev
   ```
2. install symfony/console dependencies: 
   ```
   composer install
   ```
3. get tine20 repository: 
   - OPTION 1: via console script
     - next step (`docker:up`) will ask you:
        > tine20 dir is not linked. Should it be cloned? [yes]:  
         [0] yes  
         [1] no  
         [2] ignore
       
   - OPTION 2: by yourself
     - clone from GitHub/GitLab:
       ```
       cd ..
       git clone https://github.com/tine-groupware/tine.git tine20
       cd -
       ```
     - link tine20 repository to tine-dev:
       ```
       ln -s ../tine20 tine20
       ```
4. run Docker setup:
   ```
   ./console docker:up
   ```
5. open a new Terminal window (closing the window will stop the Docker containers)
6. install tine:
   ```
   ./console tine:install`
   ```
7. visit https://tine.local.tine-dev.de, login as `tine20admin` pw: `tine20admin`

Note:
In case tine stops working after a branch switch or computer restart run "./console tine:reinstall" WITHOUT stopping tine before that
(it drops the dataset of the branch, see "Datasets").

## Optional

- for console commands autocomplete on Linux (bash) add `eval $(~/path/to//docker/console _completion --generate-hook)` to your shell's profile (e.g. ~/.bashrc)
- for autocomplete on macOS (zsh) add `autoload -Uz compinit && compinit` and below `eval $(~/path/to//docker/console _completion --generate-hook)` to your shell's profile (e.g. ~/.zshrc)
- link your tine20 source `ln -s /path/to/tine/repo tine20` or just wait for console to clone it for you
- link docservice source `ln -s /path/to/docservice/repo docservice` or just wait for console to clone it for you
- link broadcasthub source `ln -s /path/to/tine20-broadcsthub/repo broadcasthub` or just wait for console to clone it for you
- install docservice dependencies, if console has cloned it you don't need to do anything: `cd docservice && composer install --ignore-platform-reqs`
- install broadcasthub dependencies, if console has cloned it you don't need to do anything: `cd broadcasthub && npm install`

## Console Commands
Run `./console` in tine-dev directory to see available Commands

**docker compose:** run compose commands of your own (e.g. recreate a single service) in the tine-dev directory
via `./console docker:composestring` - it prints the `docker compose` command with all compose files of your
profile (`pullup.yml`) and the env `./console` sets (images, dataset, host paths):

    eval "$(./console docker:composestring) up -d gitlab-mcp devctl"
    eval "$(./console docker:composestring) ps"

A plain `docker compose ...` reads only `docker-compose.yml`: it doesn't know the services of the modules (e.g.
`gitlab-mcp`, `devctl`, `claude-code` of `aicoding`) and would recreate containers without that env.

## pullup.yml

The stack is configured in profiles: `.pullup.yml` (committed) has the profiles `default` (local development),
`e2e` (with the e2e test runner) and `ai` (AI coding clients, see "Datasets"). Own profiles and settings go into
`pullup.yml` (not committed): its profiles are added, a profile with the same name replaces the one of
`.pullup.yml` - also `default`.

~~~yaml
# pullup.yml
trustedServices: [traefik, devctl]   # settings outside of "profiles" apply to all profiles
profiles:
  default:                           # replaces "default" of .pullup.yml
    composeFiles: [webpack, mailstack, xdebug, spam, docs]
  customer:
    composeFiles: [webpack, mailstack, sso]
~~~

+ composeFiles: docker sets up "modules". Take a look at `./compose` dir
+ data: datasets, see "Datasets"
+ trustedServices, ignoreConfig, builtImage: see below

`./console docker:up --profile <name>` (`-p`) selects a profile; it is kept for all following commands (in
`data/state.json`) until another one is selected. Without a selection the profile `default` is used.

`pullup.json` still works as before (without profiles) as long as there is no `pullup.yml`.
`./console pullup:migrate` turns it into the profile `default` of `pullup.yml` (the other settings apply to all
profiles) and renames it to `pullup.json.bak`. `.pullup.json` is gone, see `.pullup.yml`.

`./console docker:up` and `./console src:changeBranch` pull the images first: new images with updates are pushed
under the same tag. `--no-pull` skips it (e.g. offline); images that can't be pulled (`src:build`, a locally
built devctl) are used as they are.

## Datasets

A dataset is the data of a tine installation: the db tables of a table prefix, the files dir
`/var/lib/tine20/files/<prefix>` and the redis keys with that prefix. The name of a dataset is the table prefix
without `_`. The code is chosen independently (the checked out branch, or `--branch`); `node_modules` always belong
to the major branch (see "node_modules per major branch").

The profile setting `data` selects how datasets are used:

+ `mode: branch` (default, local development): several datasets side by side, switching without losing data.
  Without a selection every branch has its own dataset: the branch name without `pu/<user>/`, lower case letters
  and digits, the first 8 chars (`pu/cw/hr-qualifications` → `hrqualif_`, `2026.11` → `202611_`).
  Datasets of feature branches from before (7 chars incl. `pu/<user>`, e.g. `pucwhrq_`) are no longer found
  automatically: `data:list` shows them, `data:use pucwhrq` keeps using one, `cleanup` removes them.
  `./console data:use <name>` selects a dataset by name for all branches - e.g. a customer or a feature
  (letters, digits, at most 8 chars) - and recreates the containers; `data:use --reset` goes back to the dataset of the
  branch. A dataset not installed yet needs `./console tine:install`.
+ `mode: single`: one dataset (`name`, default `tine`) for all branches.

The DB lives in the `db` container: `./console docker:stop` keeps all datasets, `./console docker:down` wipes all of
them - it removes the container with the DB and the volume `tine20_tinefiles` (files dirs and stored license) - run
`./console tine:install` afterwards.

Independent of which dataset is used: `./console src:changeBranch --reinstall` drops it and installs it again,
`--demodata` (includes `--reinstall`) also creates demo data. The profile settings `reinstall` / `demodata` turn them
on by default: the profile `ai` reinstalls on every branch change - no old data, no update problems.

~~~yaml
profiles:
  ai:
    composeFiles: [webpack, mailstack, spam, e2etest, aicoding, aicoding-claude-code]
    data:
      mode: single
      name: tine
      reinstall: true
      demodata: true
~~~

Commands:

+ `./console data:list` - the datasets in the db (prefixes with an installed tine: tables, size), the active one marked with `*`
+ `./console data:use <name>` / `data:use --reset` - see above
+ `./console data:drop <name>...` - drops datasets: one `DROP TABLE` for all tables of the prefix (< 1 s,
  `setup.php --uninstall` takes 7 - 14 s), the files dir and the redis keys
+ `./console tine:reinstall` - drops the active dataset, then installs it
+ `./console cleanup` - drops all datasets except the active one and removes the node_modules caches except the
  one of the current major branch (`--data` / `--caches`: only one of both, `--all`: also the active ones and the
  download caches of npm and composer, `--force`: without asking)

`tine20.tableprefix` of `cli/config.yml` (a fixed table prefix) still works, `data:use` and `mode: single` take
precedence.

## Containers and modules (overview)

Always running (`docker-compose.yml`):

| container | does |
|-----------|------|
| `traefik` | reverse proxy, routes `*.local.tine-dev.de` (tine, mailcatcher, ...) to the containers |
| `web`     | tine itself: nginx + PHP-FPM, runs your checkout (bind-mounted via the `tine20-src` volume) |
| `db`      | MariaDB, the tine DB. Data lives in the container: `docker:down` wipes it, `docker:stop` keeps it |
| `cache`   | Valkey (Redis compatible): tine cache, sessions and action queue |

Modules most relevant for development (`compose/<name>.yml`, enabled in `composeFiles` of the profile,
see "pullup.yml"; dev defaults in the profile `default` of `.pullup.yml`):

| module | containers | does |
|--------|------------|------|
| `webpack`   | `webpack` | webpack dev server, builds the JS/CSS of your checkout on change (`./console docker:webpackrestart`) |
| `xdebug`    | (`web`)   | enables xdebug in `web` for PhpStorm, see "Debugging with Xdebug" (`xdebug-mac` for macOS) |
| `mailstack` | `postfix`, `dovecot`, `mailstack`, `mailcatcher` | mail server for the Felamimail app and mail accounts; all outgoing mail ends up in the mailcatcher, see "Mailcatcher" |
| `spam`, `clamav` | (`web`), `clamav` | Felamimail spam suspicion feature config, virus scanner for files / attachments |
| `e2etest`   | `e2etests`, `chrome-proxy` | jest + puppeteer test runner, see "E2E tests" |
| `worker`    | (`web`)   | action queue workers (async jobs) in `web`, as in production |
| `mysql`     | (`db`)    | MySQL instead of MariaDB |
| `pma`       | `pma`     | phpMyAdmin for the tine DB |
| `docservice`, `onlyoffice` | `document-preview`, `documentserver` | document previews, office editing |
| `ldap`, `samba-ad` | `ldap`, `samba` | user backends instead of the SQL accounts (`pla` adds phpLDAPadmin) |
| `broadcasthub`, `matrix`, `sso` | ... | live updates, chat, SSO/OIDC test server |
| `operaton`  | `operaton`, (`web`) | BPMN engine of the process app (Processes) and its worker in `web`, see "Process engine (Operaton)" |
| `aicoding`  | `devctl`, `gitlab-mcp` | infrastructure for AI coding clients (`aicoding-claude-code`, `aicoding-opencode`), see "AI coding clients" |
| `build`, `src-volumes` | (`web`) | prod-sim image vs. dev mounts, see "Simulated production environment" |

`(web)` / `(db)`: the module adds no container, it changes the config of an existing one.

**devctl** (module `aicoding`): the AI coding clients get no docker access. devctl holds the docker socket
and offers a fixed set of operations (change branch, `docker:up`, webpack restart, exec in `web` /
`e2etests`, logs, git fetch/push) as an MCP server. It runs `./console` like on the host, but never
recreates itself or the clients, and `docker:down` refuses to run inside it. While a container can change tine-dev
(e.g. a client with tine-dev mounted writable) it doesn't run `./console` and git, see "Working on tine-dev with a
client".

## Simulated production environment (src:build)

The dev setup serves the app from your linked source (DEVELOPMENT mode) and serves
uncompiled JS from a webpack dev-server container.  
To simulate the production
environment (release image: compiled JS bundles, RELEASE mode, action queue worker):

1. Stop and remove all containers: `./console docker:down`
2. `./console src:build` — builds `tinegroupware/built:local` from the CI Dockerfile
   (target `built`). A custom `--tag` is persisted to `pullup.yml` (`pullup.json`) automatically.
3. `./console docker:up --profile prodsim` — the profile `prodsim` of `.pullup.yml` has `"build"` instead of
   `"webpack"` and no `"xdebug"` (the production image has no xdebug); the web container now runs the built image
   (app baked in, no source mount). In an own profile: "build" must be the first entry in "composeFiles"!
4. `./console tine:install` — installs tine (same command as the dev setup).
    + Note: after `docker:down` (step 1) the DB is empty, so this is a fresh install. Switching with
      `docker:up --profile ...` without `docker:down` keeps the DB: `tine:install` re-uses the existing dataset
      (see "Datasets"), for a clean install: `./console tine:reinstall`

Back to dev: `./console docker:up --profile default` (and maybe a clean install as well).

## Fresh local dev environment

Use this script to clean up your dev environment and start 100% fresh.  
tine is installed without any output to keep the logs clean.  
All options can also be combined.

WARNING: wipes the DB (all datasets) and the tine-dev volumes `tine20_tinefiles`, `tine20_tine20-src`,
`tine-dev-tine20-src` (via `docker:down`), and removes ALL unused docker images and networks on this machine
(not with `KEEP_IMAGES=1`)!  
WARNING: resets to the profile `default` of `.pullup.yml`: `pullup.yml` / `pullup.json` are renamed to `*.bak`!

    # default, all steps, silent tine:install
    ./scripts/fresh-dev.sh

    # state wipe only (DB + tine-dev volumes), keeps images, networks and dependency caches, faster
    KEEP_IMAGES=1 ./scripts/fresh-dev.sh

    # leaves pullup.yml / pullup.json and the selected profile untouched
    KEEP_PULLUP=1 ./scripts/fresh-dev.sh

    # keeps node_modules (skips the npm install of docker:up)
    KEEP_NODE_MODULES=1 ./scripts/fresh-dev.sh

    # outputs tine:install logs for debugging
    TINE_INSTALL_LOGS=1 ./scripts/fresh-dev.sh

    # no confirmation prompt (e.g. without a terminal); doesn't follow the logs at the end then
    ASSUME_YES=1 ./scripts/fresh-dev.sh

The script first prints what it is going to do (depending on the options) and asks for confirmation.

Run it on the host. Inside the devctl container (AI coding clients) `./console docker:down` refuses to
run, because `compose down` would stop devctl itself, so the script aborts there.

The script aborts if `docker:down` can't remove a volume because a container
still uses it (e.g. a `./console` container, or a stack of another checkout; containers of modules
removed from the profile are removed by `docker:down`): stop that container and run it again.

What it does (without any options):

    # prints a summary, asks "Continue? [y/N]"
    ./console docker:down
    # aborts if the volume tine20_tinefiles still exists
    docker image prune -a -f
    docker network prune -f
    rm -rf tine20/tine20/vendor
    rm -rf tine20/tine20/Tinebase/js/node_modules
    rm -rf tine20/.git/tine-dev cache/node_modules_*
    rm -rf data/composer
    mv pullup.yml pullup.yml.bak; mv pullup.json pullup.json.bak; rm data/state.json
    ./console docker:up --detached
    ./console tine:awaitdb
    ./console tine:install >/dev/null 2>&1
    eval "$(./console docker:composestring) logs -f"   # after a key press, only with a terminal

# Development

Read `.agents/skills/tine-dev-env/SKILL.md` to get an overview and context of the tine-dev setup.

## Tine source (tine20 symlink)

`tine20` is a symlink to a git checkout of the Tine project (https://github.com/tine-groupware/tine).
In dev mode it is mounted into the web container at `/usr/share/tine20` (DEVELOPMENT mode),
so PHP changes take effect immediately — run `./console tine:clearcache` if cached code hides your changes.

Sub paths of the checkout (`tine20/tine20`, `tests`, webpack build dirs, ...) are mounted from the volume
`tine20-src` (`docker-compose.yml`, bound to the checkout root `TINE20_DIR`) — not as bind mounts: docker follows
symlinks in bind sources, so a symlink planted in the (container writable) checkout could mount any host
dir. `volume.subpath` mounts don't follow symlinks. `./console docker:checkmounts` (also run by
`docker:up` and `docker:webpackrestart`) rejects bind mounts of checkout sub paths,
docker socket mounts, privileged mode etc. for services not in `"trustedServices"` (`pullup.yml` / `pullup.json`)
(default `["traefik", "devctl"]`). The volumes stay bound to the checkout they were created for: after moving the
checkout (or when switching between two tine-dev environments on one machine) run `./console docker:down`, it
removes `tine20_tine20-src` and `tine-dev-tine20-src` (recreated for the current checkout by `docker:up` /
`./console`); with a stale volume `docker:checkmounts` refuses to start. If a volume is still in use,
`docker:down` warns and exits 1: stop the containers using it, then `docker volume rm` it.

Switching branches: `./console src:changeBranch --git --branch <branch>` does the git checkout (without
`--git`: after a checkout by hand), submodule update, then pull of the images, composer install, npm install,
webpack restart (recreates the containers) and cache clear in one go (`--nonpm` skips npm, `--no-pull` the pull).
The dev web image is selected per branch (`main` → `tinegroupware/dev:main-8.5`, see `$imageMap` in
`cli/Commands/Docker/DockerCommand.php`). The dataset follows the profile, see "Datasets"; `--reinstall` /
`--demodata` drop it and install it again (with demo data).

## Source tooling (runs in a container against your checkout)

- `./console src:composer "<cmd>"` — composer in the Tine source context, e.g. `src:composer "require metaways/timezoneconverter"`
- `./console src:npm "<cmd>"` — npm in `Tinebase/js`, e.g. `src:npm "install --save-dev <pkg>"`
- `./console src:npminstall` — (re)install npm dependencies (`src:npm` / `src:npminstall` remove what npm left in
  `data/npm-cache/_cacache/tmp` after interrupted runs, e.g. `git-clone*` dirs - they can use up all inodes)
- `./console src:langHelper "<cmd>"` — translation helper, e.g. `src:langHelper "-- '-u --app Calendar'"`
- `./console src:build` — build the simulated production image (see "Simulated production environment")

### node_modules per major branch

`node_modules` (~60000 files) are kept per major branch, in "slots" in the git dir of the tine checkout
(`tine20/.git/tine-dev/node_modules/<major>`: same file system, not indexed by IDEs, not seen by `git status` /
`git clean`). Switching to a branch of another major moves `node_modules` of the checkout into the slot of its major
and the slot of the new major into the checkout - two renames, nothing is copied or written. `npm prune` then applies
the differences of the branch (feature branches use the slot of their major). A major without a slot starts with the
`node_modules` of the checkout, the former major keeps a copy of them (once). `./console cleanup --caches` removes the
slots of the other majors.

Measured on Linux (ext4) for main ↔ 2026.11, which have the same modules: the former strategy (a cache per branch
in `cache/node_modules_*`, `npm prune` in it, then `rsync` into the checkout) copied all 63104 files each time,
632 MB written and an extra copy (~69000 inodes) per branch; two renames take 0.03 s. Leftovers of an interrupted
npm run in `node_modules` (`ENOTEMPTY`, `.<package>-XXXXXXXX`) are removed and npm runs again.

`src:composer` runs with `COMPOSER_DISCARD_CHANGES=stash`: packages installed from git (e.g. simplesamlphp) with
local changes no longer abort `composer install` (leaving `vendor` half updated) - their changes are stashed and
applied again after the update.
## JavaScript

In dev mode the JS is served uncompiled from the webpack-dev-server container (`compose/webpack.yml`).
After larger JS changes restart it: `./console docker:webpackrestart`.

## Tine runtime helpers

- `./console tine:cli "<options>"` — run a Tine CLI method in the web container, e.g.
  `tine:cli "--method Tinebase.clearCache --username tine20admin --password tine20admin"` (don't pass `--config`)
- `./console tine:setup "<options>"` — run `setup.php` with arguments (e.g. `--setLicense`, see SKILL.md)
- `./console tine:demodata` — create demo data
- `./console tine:clearcache` — clear all caches
- `./console tine:test` / `./console tine:setuptest` — run the Tine unit tests / setup tests
  (dev mode only: the tests live in the `tests` mount, which prod-sim does not have)
- `./console docker:cli web` — shell into the web container
- `./console docker:log` — follow the container logs

## E2E tests

The `e2etest` compose module adds the container `e2etests` for the jest/puppeteer tests in
`tine20/tests/e2etests`. Its image `ghcr.io/tine-groupware/tine-dev/puppeteer` (`dockerfiles/puppeteer`) is the
one the e2e jobs of the tine CI use as well, built by the CI of this repo for amd64 and arm64. It uses Debian's
chromium (puppeteer's own Chrome download has no linux/arm64 build).

Use the profile `e2e` (`./console docker:up -d --profile e2e`) or add `"e2etest"` to `composeFiles` of your profile, then:

~~~
./console docker:up                         # installs node_modules if package-lock.json changed
./console tine:demodata                     # some tests need demo data
docker exec e2etests npm test src/test/CrewScheduling/crewScheduling.test.js
~~~

The tests use `TEST_URL` etc. from `tine20/tests/e2etests/.env`; the e2etests container sets `TEST_URL` to
`https://tine.${DOMAIN_SUFFIX}` (like the rest of the stack, default `local.tine-dev.de`), which wins over the
`.env` value. Inside the docker network that name resolves to traefik (network alias set in
`compose/e2etest.yml`). Error screenshots end up in `tine20/tests/e2etests/screenshots/Error/`.
AI coding clients run the tests with the devctl tool `exec` (see "AI coding clients").

**Firefox:** the image has Debian's `firefox-esr` as well. With `TEST_BROWSER=firefox` (from tine 2026.11) the
tests run headless in Firefox instead of chromium, e.g.
`docker exec -e TEST_BROWSER=firefox e2etests npm test src/test/...`.

**Fonts:** the browsers in the image use Noto Sans as UI font (`dockerfiles/puppeteer/fonts.conf`), the same font
for e2e screenshots, user manual screenshots and recorded tutorials.

**Watch the tests in your Chrome** (from tine 2026.11, see `tine20/tests/e2etests/README.md` "Debug in a
Running Browser"): start a separate Chrome on the host with its own profile and
`--remote-debugging-address=0.0.0.0 --remote-debugging-port=9222` (commands for macOS / Linux: client skill
`browser`). Without `--remote-debugging-address` the containers can't reach it. With it, everyone who reaches port
9222 of your machine controls that Chrome - close it when done.

~~~
docker exec -e TEST_BROWSER_URL=http://172.24.200.1:9222 e2etests npm test src/test/...
~~~

`172.24.200.1` is the service `chrome-proxy` (`compose/e2etest.yml`), which forwards to port 9222 of the host.
Chrome rejects debugging requests with a host name like `host.docker.internal` ("Host header is specified and is not
an IP address or localhost"), and the IP of the host differs per platform, so the proxy gives a fixed IP on all
platforms.

The same Chrome is used by Claude in Chrome (`claude --chrome` in the claude-code container, extension installed
in that Chrome instance), see the client skill `browser`.

## Docs

The `docs` compose module serves the tine docs (`tine20/docs`, MkDocs with live reload) at
https://docs.local.tine-dev.de/. See `tine20/docs/developers/mkdocs.md`.

It runs as uid 1000 (like `webpack`). Files an older setup created as root in the checkout (`docs/assets/icons`,
`docs/users/manual/index.md`, `docs/hooks/__pycache__`, all git-ignored) block its hooks - hand them over once:
`docker run --rm -v "$PWD/tine20:/docs" alpine chown -R 1000:1000 /docs/docs`

## Process engine (Operaton)

The `operaton` compose module runs [Operaton](https://operaton.org) (BPMN engine, fork of Camunda 7, Apache 2.0) for
the process app (Processes): tine deploys the published processes there, starts their instances and does the user and
service activities of tine (external tasks).

| what | where |
|------|-------|
| REST API (for tine) | `http://operaton:8080/engine-rest` in the stack, Swagger UI at `/swaggerui/index.html` |
| Cockpit, Tasklist, Admin | https://operaton.local.tine-dev.de/operaton/app/ (`demo` / `demo`) |
| database | `operaton` in the `db` container (created by `operaton-db-init`), wiped with the tine DB by `docker:down` |
| config of tine | `configs/operaton/processes.inc.php` (`Processes` → `engine`: type, url) |
| worker | supervisor program `processes-worker` in `web` (`configs/operaton/processes-worker.ini`): runs `Processes.runWorker` - in production the scheduler of tine does it every minute, the dev image has no cron job for tine |

All connections go from tine to the engine. Each tine installation (dataset) is a tenant of its own in the engine, so
the datasets of the stack don't see each other's processes; a reinstalled dataset starts with a new tenant.

## Adding a compose module

Create `compose/<name>.yml` (see the existing files), add `"<name>"` to `composeFiles` of your profile in `pullup.yml`,
then `./console docker:up`.

# Links

* https://linuxize.com/post/how-to-remove-docker-images-containers-volumes-and-networks/

# Install and Setup Docker & other Prerequisites

## Docker

https://docs.docker.com/engine/install/

Docker Compose v2 (the plugin, `docker compose`) **2.30 or newer** is needed - `./console` checks it. Older
versions fail with the mounts of the tine source (`invalid mount path: 'tine20_tine20-src' mount path must be
absolute`). On Linux use the packages of Docker's apt repository (`docker-ce`, `docker-compose-plugin`, see the link
above), the distribution packages (`docker.io`, `docker-compose` = Compose v1) are often too old.

## Add user to docker group (Linux)

https://docs.docker.com/engine/install/linux-postinstall/

## Install composer & npm (Ubuntu)

    sudo apt install composer npm

# Check/Get Docker Image

Our dev image is on docker hub:
https://hub.docker.com/r/tinegroupware/dev

# Show Containers

    docker ps

# Run bash in Container

    docker exec -it tine20 /bin/sh

# Open tine in Browser

[tine.local.tine-dev.de](https://tine.local.tine-dev.de/) - nginx

[tine.local.tine-dev.de](https://tine.local.tine-dev.de/) - webpack served

[tine.local.tine-dev.de/setup.php](https://tine.local.tine-dev.de/setup.php) - webpack served setup

[localhost:4002](http://localhost:4002) Phpmyadmin Username:tine20 Password:tine20pw

# Other Useful Functions
## Containers

    docker ps
    docker ps -a            # shows all (not running only) containers
    docker rm <container id/name>

## Images

    docker image ls
    docker image ls -a      # shows all containers, as well as deps
    docker image rm <image id/name>

# Debugging with Xdebug
## Debugging with PhpStorm

this is the default xdebug.ini:

    zend_extension=xdebug.so
    xdebug.default_enable=on
    xdebug.remote_enable=on
    xdebug.remote_handler=dbgp
    xdebug.remote_port=9001
    xdebug.remote_host=172.24.0.1
    xdebug.remote_autostart=on

you need to define a "PHP remote debug" server in PhpStorm:

     name: debugger
     server: 
       name: tine20docker
       host: 172.24.0.1 (or tine20docker)
       port: 9001 
       debugger: Xdebug
       path mapping:
         /local/tine/tests -> /usr/share/tests
         /local/tine/tine20 -> /usr/share/tine20
     
     ide key: serverName=tine20docker

open Xdebug port in PhpStorm

    File | Settings | Languages & Frameworks | PHP | Debug | Xdebug
    - Debug port : 9001
    - [x] can accept external connections 
    
if you have a different IP, you might need to use the XDEBUG_CONFIG env vars in docker-compose.yml

On macOS `./console` adds the module `macos` on its own (`compose/macos.yml`): xdebug connects to
`host.docker.internal` instead of `172.24.0.1` - use the module `xdebug` as on Linux (`xdebug-mac` is gone).

## Debugging with vscode:
You will need to install the "PHP Debug" extension by xdebug. The launch configuration to listen for xdebug connection, is already configured in this repo. Just start listening with "Listen for Xdebug".

## Troubleshooting

some tips on testing your xdebug/phpstorm setup:

### Check Connectivity

on docker host:

    $ netstat -tulpen | grep 9001
    tcp        0      0 0.0.0.0:9001            0.0.0.0:*               LISTEN      1000       2918160    14641/java

in container:

    $ nc -vz 172.24.0.1 9001
    172.24.0.1 (172.24.0.1:9001) open

### Check xdebug Log

- activate xdebug log in container (add `remote_log=/tine/logs/xdebug.log` in xdebug.yml)
- look into log (default path: /tine/logs/xdebug.log)

### Allow iptables Access from Container -> Host

    sudo iptables -I INPUT 1 -i <docker-bridge-interface> -j ACCEPT
    
`<docker-bridge-interface>` is something like "br-3ff4120010e5" which has ip:172.24.0.1 (visible with ifconfig)

OR use ufw (IP might differ):

    sudo ufw allow from 172.16.0.0/12 to any port 9001

### Docker Network Problems (for example: "ERROR: Pool overlaps ...")

you might need to remove old / unused docker networks:

    ➜  docker network ls                                                                                                                                 git:(phil|✚4⚑2
    NETWORK ID     NAME                           DRIVER    SCOPE
    833313480af2   docker_internal_network        bridge    local
    0ed859aaf6ea   tine20_internal_network        bridge    local
    92b66a6b4791   tine-docker_external_network   bridge    local
    c6e1e1f2a5cb   tine-docker_internal_network   bridge    local

    ➜  docker network rm docker_internal_network tine20_internal_network docker_external_network docker_internal_network

OR

    ➜  docker network prune

# Debug / Test Stuff with Fake Previews

sometimes you don't have a working doc service but need to test files with previews.

## Copy Some Images to Container:

    docker cp ~/Pictures/image1.png tine20:/tine/files
    docker cp ~/Pictures/image2.png tine20:/tine/files
    
## Patch tine20/Tinebase/FileSystem/Preview/ServiceV1.php

```php
     public function getPreviewsForFile($_filePath, array $_config)
     {
        // just for testing
        $blob1 = file_get_contents('/tine/files/ssh_password.png');
        $blob2 = file_get_contents('/tine/files/tine20_datenbanken.png');
        return array('thumbnail' => array('blob'), 'previews' => array($blob1, $blob2));
        // [...]
     }
```
## Configure Previews (config.inc.php)

```php
'filesystem' => array(
    'createPreviews' => true,
    'previewServiceVersion' => 1,
),
```

## Create Previews for files

     docker exec --user nginx tine20 sh -c "cd /tine/tine20/ && php tine20.php  --method Tinebase.fileSystemCheckPreviews  --username=test --password=test"

# Add Document Service

NOTE: some fonts are not available on the minimal docker image ... so don't
 wonder about strange looking texts ... ;) 

## Clone, Initialize and Link Repository

    git clone git@gitlab.metaways.net:tine20/documentPreview.git
    cd documentPreview
    composer install
    cd /path/to/tine20-docker
    ln -s /patch/to/docservice docservice
    
## Configure

note: this only works with tine20.com/2018.11* branches

```php
'filesystem' => array(
    'createPreviews' => true,
    'previewServiceVersion' => 2,
    'previewServiceUrl' => 'http://docservice/v2/documentPreviewService',
),
```

# Add tine Broadcasthub
## Clone, Initialize and Link Repository

    git clone git@gitlab.metaways.net:tine20/tine20-broadcasthub.git broadcasthub
    cd broadcasthub
    # Make sure NODE_ENV is not set or is not "production"
    # development dependencies have to get installed
    npm install
    cd /path/to/tine20-docker
    ln -s /patch/to/broadcasthub broadcasthub

Make sure to always fetch the latest production docker image for the tine broadcasthub, change the tag in file `compose/broadcasthub` accordingly.


## Configure
There is a setup task in the tine repository for adding an `auth_token` record: `setup.php --add_auth_token --`.
`tine:install` runs it with the token `longlongtoken` for tine20admin if the broadcasthub is active. The setup task
was removed in 2026.11, there no token is created.

Formerly this record had to be inserted manually via [phpMyAdmin](#open-tine20-in-browser) in order to connect with a websocket client to the tine Broadcasthub websocket server:

    INSERT INTO tine20_auth_token (id, auth_token, account_id, valid_until, channels) VALUES ('longlongid', 'longlongtoken', (select id from tine20_accounts where login_name = "tine20admin"), ADDDATE(NOW(), INTERVAL 1 YEAR), '["broadcasthub"]');

## Development
Follow the setup instructions above. Make sure to link your local tine Broadcasthub repository into the docker setup. Prior to run `./console docker:up` change the entry `broadcasthub` to `broadcasthub-dev`. in `composeFiles` of your profile (`pullup.yml`). This way a development container for the tine Broadcasthub is ran rather than the production container. The development container has the following features (see `compose/broadcasthub-dev.yml` for complete setup):

* The tine Broadcasthub code is mounted from localhost into the container
* DEBUG is set to full debug output. This output is displayed along with all other logs when `./console docker:up` is used to pullup the `tine20/docker` setup
* Node is executed by `nodemon` within the container. `nodemon` automatically restarts `node` in the container on file changes in the local tine Broadcasthub repository. A file change can also be simulated with `touch app.js` on localhost

Adapt the websocket URL in `broadcasthub/dev/client.js` to match the URL of the tine Broadcasthub in the docker setup, i.e. change the port in `ws://localhost:8080` to whatever port the tine Broadcasthub is exposed to in the docker setup (see `compose/broadcasthub-dev.yml`).

Now you can start the development websocket client: `node broadcasthub/dev/client.js` and check if broadcast messages are received.

In order to trigger a websocket broadcast message, either log into the Redis CLI of the `tine20/docker` setup using something like `docker exec -it cache redis-cli` and execute something like `publish broadcasthub "A broadcast message!"`. Or log into the tine frontend, open the file manager and upload a file. Running `dev/trigger.js` does not work here because the `tine20/docker` Redis service is not exposed to the localhost and only available from within the `docker-compose` environment.

NOTE (2021-09-29): The websocket client in the tine client and the markup of changed files in file manager do not exist yet.


# Clear tine Cache

    docker exec --user nginx tine20 sh -c "cd /tine/tine20/ && php tine20.php --method=Tinebase.clearCache --username test --password test"
    
# TODO: Add phing invocations

# Restart webpack-dev-server

im tine container:

    ps aux | grep webpack
    kill [PID]

# Sentry

you need to add sentry to your /etc/hosts file (because of CSRF):

    127.0.0.1       localhost sentry

First boot:

    ./console docker:up sentry [...]
    docker exec -it sentry bash
    ./entrypoint.sh sentry upgrade

# Use MySQL Instead of MariaDB

add "mysql" to `composeFiles` of your profile!

# https
(From now ) Only https on port 443 is supported for services integrated in tine. Like tine itself (tine.local.tine-dev.de), broadcasthub (broadcasthub.local.tine-dev.de) or onlyoffice (onlyoffice.local.tine-dev.de). Backend only services like documentpreview and utility applications like phpmyadmin (localhost:4002
) still use http without domain nam

Update: Letsencrypt now works for every one. It is recommended. See [Configure letsencrypt certificate](#Configure-letsencrypt-certificate)

Certificates are set up automatically. There are several options that are tried in this order:
1. Custom certificates: If there ist a certificate in configs/traefik/privatekey.pem and configs/traefik/fullchain.pem, it will be used. See Generate self-signed certificates
2. letsencrypt certificate: real certificate signed by letsencrypt. See Configure letsencrypt certificate

## Generate self-signed certificates
It is easist to use a wildcard certificate for *.local.tine-dev.de. You can generate one with ./console docker:generateCert.

The resulting ca, certificate and private key will be placed in configs/traefik/ca.pem, configs/traefik/fullchain.pem or configs/traefik/privatekey.pem.

You may import your self-signed certificate into your browser. Be aware of the security implications.
1. (firefox) goto Settings -> search("Certificates")  -> Certificates -> View Certificates… or (chrome) goto chrome://settings/certificates  
3. press Authorities -> Import
4. select `/<path to docker setup>/configs/traefik/ca.pem`
5. check `Trust this CA to identify websites.` or `Trust this certificate for identifying websites`
6. press OK

## Configure letsencrypt certificate
Our private key for *.local.tine-dev.de is included in this repo. It is encrypted with the password "well-known". This should only hide it from
automatic security scanners. (Who will otherwise spam as that we leaked a key.)

### Setup

0. if a custom cert was used before, remove it `rm configs/traefik/privkey.pem`
1. install openssl
2. run `./console docker:up` for the changes to take effect

### Cert is expired
The certificate is distributed in our git repo. If its outdate, try pulling. After pulling a `./console docker:up` is needed to load the new private key.

If there is no new certificate available in git. It is in the file `configs/traefik/letsencrypt.privkey.sops.pem`, ask a devops to update the certificat. The certe needs to be generated manualy. 

Updateing the certificate requries updateing the dns. This can be done using nsupdate, but requires a key.
1. `sudo certbot certonly --manual --preferred-challenges=dns -d '*.local.tine-dev.de'`
2. `echo -e 'server dns0.metaways.net\nupdate add _acme-challenge.local.tine-dev.de. 60 txt oNs2fcFzTYm47o-ltnWRyi0VR8EgTG5oht1MBtbiiq0\nsend' | nsupdate -k ~/.mwclouddns`
3. press enter (to contine requesting a certificate) and wait for cert to be acquired
4. `sudo cat /etc/letsencrypt/live/local.tine-dev.de/fullchain.pem > configs/traefik/letsencrypt.fullchain.pem`
5. `sudo cat /etc/letsencrypt/live/local.tine-dev.de/privkey.pem | openssl enc -aes-256-cbc -a -e -salt -pbkdf2 -pass pass:well-known > configs/traefik/letsencrypt.privkey.pem.aes`
6. `echo -e 'server dns0.metaways.net\nupdate delete _acme-challenge.local.tine-dev.de. 60 txt oNs2fcFzTYm47o-ltnWRyi0VR8EgTG5oht1MBtbiiq0\nsend' | nsupdate -k ~/.mwclouddns`

### Adding more service
* take a look at the other service. (broadcasthub is a good example)
* the service should use there own domain -> <service-name>.local.tine-dev.de
* we use traefik and traefik labeles to configure our reverse proxy
    ```
        - traefik.enable=true
        - traefik.http.routers.broadcasthub.rule=Host(`broadcasthub.local.tine-dev.de`)
        - traefik.http.routers.broadcasthub.entrypoints=websecure
        - traefik.http.routers.broadcasthub.tls=true
        - traefik.http.services.broadcasthub.loadbalancer.server.port=80
    ```
* a service that is also on networks traefik isn't on (e.g. `devctl-net`) needs the label
  `traefik.docker.network=tine20_external_network` (the network traefik reaches it on): otherwise traefik picks one of
  the networks of the container at random, and the route fails whenever it picked one traefik can't reach (example:
  `compose/aicoding-opencode.yml`)
* if a service needs to be accessable under its domain, you can use links. Example: make tine accessable to the broadcasthub throug the revers proxy as `tine.local.tine-dev.de`. Docker will add an /etc/hosts `tine.local.tine-dev.de <traefik internal ip>` in the broadcasthub continer:
    ```
    # this is a override file to add a broadcasthub container
    services:
    broadcasthub-service: # technical debt: should be simply named broadcasthub
        ...
        links:
        - traefik:tine.local.tine-dev.de
        ...
    ```
* routing based on path (webpack):
    ```
    ...
        labels:
            - traefik.http.routers.webpack.rule=Host(`tine.local.tine-dev.de`) && (PathPrefix(`/webpack-dev-server`) || PathPrefix(`/sockjs-node`) || PathRegexp(`\.js$`))
    ```
# Activate tine Cronjob

~~~shell
$ docker exec --user root -it tine20-web-1 sh
$ cat > /etc/crontabs/tine20
*/1    *   *   *   *   tine20.php --method Tinebase.triggerAsyncEvents
~~~

# Mailcatcher
Our mail setup (or more precisely postfix) forwards all non-local mails to a mailcatcher. Mailcatcher is reachable under [https://mailcatcher.local.tine-dev.de](https://mailcatcher.local.tine-dev.de).


Note: Do not click on quit in mailcatcher ui, it stops the container!

# Build Util Docker images
Util docker images for docker dev and tine ci are build from this repo.

There image specification should life in `./dockerfiles/<image name>`

Exception: `monitor` and `monitor-dev` are built by the job `monitor_image` (see `.gitlab-ci.yml`) from the
`tests/` dir of the tine20 checkout. Only `monitor-dev` is published on ghcr.io; `monitor` (for k8s) stays in our
gitlab registry. Re-create the tag after the tests or puppeteer changed.

The images are build by the ci. To trigger a build create a tag and push it. Resulting images will be pushed to ghrc.io (github container registry) and our gitlab container registry.

The gitlab container registry dose not support multi architecture image. Images from there should only be used by the ci.

### git tag schema for images
This is our git tag schema for docker images. It needs to be followed other wise the ci will not work.
`<image name>-image-<app version>[-mw<release counter>][-<extra eg. rc>]`

image name (normaly the same `./dockerfiles/<image name>`, see .gitlab-ci.yml). eg.:
* docker (helper image of the tine CI, still tagged with the old `-0mw1` - move it to `-mw<n>` when it is rebuilt)
* ldap
* node
* node-element
* dovecot
* mailstackcontrol
* postfix
* opencode
* puppeteer (app version = node version; the image of the e2e tests, also used by the tine CI)
* devctl (own software like mailstack: semantic version, no app_version file, no `-mw`)
* githubctl (like devctl)
* claude-code (app version = Claude Code version)
* monitor, monitor-dev (app version = puppeteer image version)

App version is the version of the base image / software. It is specified in `./dockerfiles/<image name>/.meta/app_version`. The `tag app_version` and `app_version file` muss match otherwise the ci will fail!
Updating the app version: Update app version file and create a new tag.
The app version must be a full `x.y.z` version (e.g. `24.22.3`, not `24`): the CI additionally tags `<x>` and
`<x>.<y>` (and `latest`) - with a bare major version it produces a broken `<x>-mw<n>.undefined` tag.

Mailstack is an exception exception. It dose not has app_version files. Its app version is a semantic version of the mailstack container image. It should be increased by semantic version standart.
Mailstack container tags do not have an `-mw`.

mw version: Images we modify have an mw version postfix `-mw<release counter>`, e.g. `opencode:1.17.7-mw2`
(tag `opencode-image-1.17.7-mw2`): the release of our image for the same app version. The release counter is reset
for each app version. It starts with
* 0 if our modification was not changed by the update
* 1 if our modification was changed in any way

and is increased when the image changes without a new app version (e.g. a changed Dockerfile).
Images are pushed to ghcr only by the tag pipeline; new ghcr packages are private - make them public
(github.com/orgs/tine-groupware/packages -> package settings -> change visibility).

## Image not published yet

Compose files reference the images as published on ghcr. Until the CI built an image (tag pushed, see above), build
it locally with exactly that name and tag - compose only pulls images that don't exist locally, otherwise
`docker:up` fails with `denied`:

~~~
# e.g. image ghcr.io/tine-groupware/tine-dev/puppeteer:22-mw1 from dockerfiles/puppeteer
docker build -t ghcr.io/tine-groupware/tine-dev/puppeteer:22-mw1 \
  --build-arg APP_VERSION=$(cat dockerfiles/puppeteer/.meta/app_version) dockerfiles/puppeteer
# images without .meta/app_version (e.g. devctl): leave out --build-arg
# monitor-dev: build context is the tine20 tests dir
docker build -t ghcr.io/tine-groupware/tine-dev/monitor-dev:22-mw1 --build-arg APP_VERSION=22-mw1 \
  -f dockerfiles/monitor-dev/Dockerfile tine20/tests
~~~

## New image repository (first time image push)

When a new image is added, we need to create a new repository on ghcr.io by manually building and pushing the image:

Example with opencode image :
~~~
docker login ghcr.io -u <username> -p <token> # token needs packages:write scope
cd dockerfiles/opencode
docker build -t opencode:1.17.7-mw1 . --build-arg APP_VERSION=$(cat .meta/app_version)
docker tag opencode:1.17.7-mw1 ghcr.io/tine-groupware/tine-dev/opencode:1.17.7-mw1       
docker push ghcr.io/tine-groupware/tine-dev/opencode:1.17.7-mw1
~~~

The packages need to be added to the github repository and made public (inherit repo access):
https://github.com/orgs/tine-groupware/packages 

# AI coding clients

AI coding clients run as containers. `compose/aicoding.yml` holds the shared parts, and every
client has its own module, so only the client you actually use is started:

| module                  | contents                                              |
|-------------------------|-------------------------------------------------------|
| `aicoding`              | `devctl`, `gitlab-mcp`, network `devctl-net`          |
| `aicoding-claude-code`  | Claude Code container (`claude-code`)                 |
| `aicoding-opencode`     | opencode server (`opencode`)                          |
| `githubctl`             | GitHub MCP server `githubctl` (optional, see GitHub below) |
| `taigactl`              | Taiga MCP server `taigactl` (optional, see Taiga below) |

The profile `ai` of `.pullup.yml` has them (`./console docker:up -d --profile ai`), together with one dataset that
every `change_branch` drops and installs again (`data: {mode: single, reinstall: true}`, see "Datasets"). Or in an
own profile:

~~~yaml
composeFiles: [..., aicoding, aicoding-claude-code]
~~~

`./console` refuses to start if an `aicoding-*` client module is listed without `aicoding`.

Clients get **no docker access**. `devctl` (`dockerfiles/devctl`) has the docker socket and offers a fixed
set of operations as MCP server `http://devctl:3003/mcp` (`Authorization: Bearer ${MCP_AUTH_TOKEN}`, only
reachable in the internal network `devctl-net`):

| tool              | does                                                                                 |
|-------------------|--------------------------------------------------------------------------------------|
| `change_branch`   | `./console src:changeBranch [--reinstall] [--demodata]` for the branch checked out (the client does the checkout) |
| `up`              | `./console docker:up -d`                                                             |
| `restart_webpack` | `./console docker:webpackrestart`                                                    |
| `exec`            | `sh -c <command>` in `web` or `e2etests` (tests, tine cli, ...)                      |
| `tine_console`    | `./console tine:<install\|demodata\|clearcache\|test\|...> [args]`                    |
| `data_list` / `data_use` / `data_drop` / `cleanup` | `./console data:list`, `data:use <name>\|--reset`, `data:drop --force <names>`, `cleanup --force [--data\|--caches\|--all]` (see "Datasets"), names validated |
| `gitlab_artifact` | one file of the artifacts of a job (e.g. a screenshot of a failed e2e test) into `data/gitlab-files` (`/workspace/gitlab-files` in the clients), max 20 MB |
| `gitlab_attachment` | an attachment of an issue / MR / note (markdown upload `/uploads/<secret>/<file name>`, e.g. a docx template, an ics file) into `data/gitlab-files`, max 20 MB; images also inline via gitlab-mcp `download_attachment` (toolset `users`) |
| `gitlab_upload`   | a file of `data/gitlab-files` (any type, e.g. a screenshot, a pdf, a log; max 20 MB) to a project, returns its markdown for issue notes (task board) and MR descriptions / notes; only regular files, no symlinks |
| `lang_helper`     | `./console src:langHelper` for an app (mode `update` / `pot` / `potmerge` / `mo` / `statistics`, optional `language`), only validated values are passed |
| `ps`, `logs`      | container status, log tail of a service (tine/PHP logs of web: `/workspace/logs`, below) |
| `push`            | push the checked out branch to `origin`, only `pu/<DEVCTL_DEVELOPER>/...`, optionally force with lease |
| `fetch`           | fetch a branch (any, e.g. of a merge request to review or build on) or the whole remote |

devctl mounts tine-dev and the checkout at their host paths and runs `./console` as on the host
(`TINE_DEV_DIR`, `TINE_DEV_USER`, `TINE_DEV_ARM64`, `HOMEDIR` are passed by `./console`); it never
recreates itself and the AI clients (`DEVCTL_SKIP_SERVICES`, their env may only be set in your shell). It never checks out - the client does
the checkout in its container; fetch and push run via the tools of the same name.

There is no devctl tool for `docker:down`, and `./console docker:down` refuses to run inside devctl
(`DEVCTL_SKIP_SERVICES` is set): `compose down` would stop and remove devctl itself, killing `./console`
before it removes the env-specific volumes. Run `docker:down` (and `scripts/fresh-dev.sh`) on the host.

**Settings and tokens** (`.env` of tine-dev; the clients never read it - they get their own settings via their
environment, and a placeholder hides `.env` from them, see "Working on tine-dev with a client"):

~~~
# shared secret between the AI clients and their MCP servers (gitlab-mcp, devctl, githubctl, taigactl),
# any random string
MCP_AUTH_TOKEN=...            # e.g. openssl rand -hex 32

# gitlab-mcp: read MRs, pipelines and jobs, answer and resolve review threads, open MRs
GITLAB_API_URL=https://gitlab.metaways.net/api/v4
GITLAB_ACCESS_TOKEN=...

# git over https: devctl tools fetch and push (optional)
GITLAB_GIT_TOKEN=...
DEVCTL_DEVELOPER=cw           # your short name: pushes only pu/cw/...
# DEVCTL_GIT_REMOTE=origin                             (default)
# DEVCTL_GIT_URL_PREFIX=https://gitlab.metaways.net/   (default, the push url of the remote must start with it)

# githubctl: GitHub issues, pull requests, discussions, security advisories (optional)
GITHUB_TOKEN=...
# GITHUBCTL_REPO=tine-groupware/tine                  (default)

# taigactl: Taiga user stories of one project (optional)
TAIGA_URL=https://taiga.example.org/project/my-project
TAIGA_TOKEN=tgat_...                                  # agent token of taiga-auth, see Taiga
# TAIGA_USERNAME=...                                  (instead of the token: a Taiga without taiga-auth)
# TAIGA_PASSWORD=...
# TAIGA_API_URL=https://api.taiga.io/api/v1          (default <host of TAIGA_URL>/api/v1)
# TAIGA_AI_LEVEL=public                               (default; AI level of the clients: public, contracted, private)
# TAIGA_ACCESS_TAG=public-ai                          (default; the tag of the AI level public)
TAIGA_INBOX_STATUS=New                                # status of user stories the clients create (a status of the project)
# and / or several projects (instances, also on other Taiga servers): JSON on one line, in single quotes, see Taiga
# TAIGA_INSTANCES='{"intern": {"url": "https://taiga.example.org/project/foo", "token": "tgat_..."}}'

# Claude Code: an API key, or log in interactively in the container
# ANTHROPIC_API_KEY=...
# Claude Code: the version it is updated to when compose starts claude-code - a dist-tag (latest, stable) or a version
# like 2.1.352; empty: the version of the image (see "claude-code")
# CLAUDE_CODE_VERSION=latest

# opencode server (aicoding-opencode, required there): password of the login of the web UI (username "opencode")
# and of `opencode --server` in the container; fixed, so the browser can keep the login
OPENCODE_PASSWORD=...            # e.g. openssl rand -hex 32

~~~

Create both gitlab tokens as *fine-grained* **personal access tokens**, limited to the projects you work on with the
client (e.g. `tine20/tine20` and `tine20/docker`), with an expiry date. Keep them separate: the AI client uses
`GITLAB_ACCESS_TOKEN` through gitlab-mcp for every request, `GITLAB_GIT_TOKEN` is for git over https only (devctl
`fetch` / `push`; `download_code` also allows clone / fetch of the other projects, e.g. tine20/docker).

**Quick way:** log in to gitlab, open the browser developer console on a gitlab page, paste
`scripts/gitlab/create-tokens.js` and press Enter. It creates both tokens (180 days; projects and
permissions are at the top of the file, it checks that the permission names exist in your gitlab) with the GraphQL mutation `personalAccessTokenCreate` (gitlab >= 18.7,
experiment status there) and prints the `.env` lines. By hand: avatar → Preferences → Access tokens.

| token | permissions (fine-grained, API name) | not |
|-------|--------------------------------------|-----|
| `GITLAB_ACCESS_TOKEN` | Project: Read (`read_project`); Code, Repository, Commit: Read (`read_code`, `read_repository`, `read_commit`: file contents, commits); Merge Request: Create, Read, Update (MRs, threads, resolve threads, new MRs); Work Item: Create, Read (`create_work_item`: plain MR comments, `create_merge_request_note` - threads work without it); Pipeline: Read, Update (pipelines, their jobs; `update_pipeline`: retry / cancel a pipeline); Job: Read, Run, Update (job logs; `run_job`: retry a job, e.g. a flaky e2e test; `update_job`: cancel a job of outdated code); Job Artifact: Read (e.g. test reports, screenshots - devctl `gitlab_artifact`); Markdown Upload: Create, Read (`create_markdown_upload`, `read_markdown_upload`: files for issue notes and MR descriptions - devctl `gitlab_upload`; attachments of issues / MRs - devctl `gitlab_attachment`, gitlab-mcp `download_attachment`) | repository write, delete, admin |
| `GITLAB_GIT_TOKEN` | Project: Read; Code: Read, Download, Push (`read_code`, `download_code`, `push_code`: git clone, fetch and push over https); Repository: Read; Merge Request: Read | everything else |

The permission names may differ between gitlab versions (the list: GraphQL query `accessTokenPermissions`); gitlab
names a missing permission in its 403 answer (e.g. `insufficient_granular_scope` ... `[Job: Read]` when reading a
job log without it). Without fine-grained tokens: `GITLAB_GIT_TOKEN` needs the scopes `read_repository` and
`write_repository`, gitlab-mcp `api` (which allows much more - prefer fine-grained tokens). After changing a token:
`eval "$(./console docker:composestring) up -d gitlab-mcp devctl"` (devctl uses `GITLAB_ACCESS_TOKEN` too, for
`gitlab_artifact` / `gitlab_attachment` / `gitlab_upload`; `GITLAB_GIT_TOKEN` only devctl; both are not recreated by
`./console docker:up`).

**Push:** the token stays in devctl, the client never sees it (git gets it via askpass from the environment).
devctl pushes the checked out branch `pu/<DEVCTL_DEVELOPER>/...` to `DEVCTL_GIT_REMOTE`, only via https and only if
its push url starts with `DEVCTL_GIT_URL_PREFIX` and contains no credentials (the client can't change the url,
`.git/config` is read-only for it); hooks and fsmonitor are disabled, force push only with lease. Use an https
remote for that, ssh remotes are not supported. Merge requests are opened via gitlab-mcp. Note: anything pushed to
`pu/...` can run in merge request pipelines, keep protected CI variables protected.

**GitHub:** `githubctl` (`dockerfiles/githubctl`, module `githubctl`) is an MCP server for GitHub issues, pull requests,
discussions, release descriptions and repository security advisories of **one** repository (`GITHUBCTL_REPO`, default
`tine-groupware/tine` - the tools take no repository). Clients reach it as MCP server `github` at `http://githubctl:3004/mcp`
(`Authorization: Bearer ${MCP_AUTH_TOKEN}`, only in `devctl-net`). `GITHUB_TOKEN` stays in githubctl, the client
never sees it.

*Setup:*

1. Create `GITHUB_TOKEN` as **fine-grained personal access token** (GitHub → Settings → Developer settings →
   Fine-grained tokens): resource owner `tine-groupware`, *Only select repositories*: `tine-groupware/tine`, with an
   expiry date (the organization may have to approve it). Repository permissions: Metadata: Read (set
   automatically), Issues: Read and write, Pull requests: Read and write, Discussions: Read and write, Repository
   security advisories: Read and write, Actions: Read (CI), Commit statuses: Read (CLA check of pull requests) -
   nothing else. Creating / editing advisories also needs the admin or security manager role on the repository.
   Only for release day (skill `release`, changes the release description) and merging pull requests (skill
   `community`): Contents: Read and write - GitHub has no narrower permission for these (it would allow pushes to the
   repository, but githubctl only offers changing release descriptions and merging a reviewed pull request). Merging
   a pull request that changes `.github/workflows` would also need Workflows: Read and write - better merge such a
   pull request in the web UI.
2. `.env`: `GITHUB_TOKEN=...` (optional `GITHUBCTL_REPO=owner/repo`, e.g. a test repo to try the write tools).
3. your profile in `pullup.yml`: add `"githubctl"` to `composeFiles` (next to `"aicoding"` and a client module).
4. `eval "$(./console docker:composestring) up -d githubctl claude-code"` - githubctl and the clients are not
   recreated by `./console docker:up`; the same after changing the token or the repo.
5. Check in Claude Code: `/mcp` lists `github` as connected.

*Tools:*

| tool | does |
|------|------|
| `list_issues`, `search_issues`, `get_issue` | issues (incl. comments; search with GitHub search syntax) |
| `create_issue`, `update_issue`, `add_issue_comment` | create / change issues (title, body, state, labels, assignees), comment |
| `list_labels`, `create_label`, `add_issue_labels` | labels of the repository, create one, add labels to an issue (only existing labels - no label by typo) |
| `list_pull_requests`, `get_pull_request`, `list_pull_request_files` | pull requests (incl. CI runs, reviews, comments, patches) |
| `create_pull_request_review`, `reply_to_review_comment` | review (comment / request changes / approve, comments at lines), reply in a review thread |
| `update_pull_request`, `merge_pull_request` | change title / body, close / reopen; merge (only the reviewed head sha) |
| `list_ci_runs`, `get_ci_run`, `get_ci_job_log` | GitHub Actions runs of a commit / branch, their jobs and failed steps, the end of a job log |
| `list_discussion_categories`, `list_discussions`, `get_discussion` | discussions (incl. labels, comments and replies) |
| `create_discussion`, `add_discussion_comment` | create a discussion (optionally with labels), comment / reply |
| `mark_discussion_answer`, `close_discussion` | mark a comment as answer (Q&A), close (resolved / outdated / duplicate) |
| `list_pinned_discussions` | the pinned discussions (pinning / unpinning itself has no GitHub API - web UI) |
| `get_release`, `update_release` | a release by tag; change its description only (`keep_from`: keep e.g. the generated `# Changelog` part) |
| `list_security_advisories`, `get_security_advisory` | repository security advisories (incl. triage and drafts) |
| `create_security_advisory`, `update_security_advisory` | create / change an advisory as **draft** (state only `draft` / `closed`; credits, collaborators on update) |

*Usage:* just ask the client - the skill `github` tells it the tools and rules. Examples:

~~~
check issue #280 - is it already fixed? (looks up the code, drafts a comment)
comment on #280 with the fix commit and close it
list the open security advisories in triage
create a discussion in "Announcements" about ...
~~~

*Community:* `check the community` (or `what's new on GitHub since Monday`) - the skill `community` checks whether the
GitHub CI of `main` is green (and why not), lists the issues (new, re-opened, new comments), pull requests and
discussions that wait for a maintainer, with a proposal for each.
Then it works through the ones you choose: analyses and labels issues (app / area, new labels with your OK),
reproduces and fixes bugs (own branch, gitlab MR), reviews pull requests, merges them when you say so and
backports bug fixes into the oldest affected supported major branch (cherry-pick, gitlab MR - GitHub has only
`main`), drafts answers and closes resolved discussions.

- Issues, pull requests, reviews, comments and discussions are **public**: the client shows the text and waits for
  your OK before it writes anything; it merges, approves and closes only when you say so.
- Security advisories are private **drafts**. Publishing an advisory and requesting a CVE is not possible with
  githubctl - a maintainer does that in the GitHub web UI.

*Draft advisories from reports:* put security reports (one markdown file per vulnerability, `# title`, CVSS vector,
CWE ids, sections Summary / Details / Impact / Affected versions / Fix / Detection) into `data/advisories`
(gitignored - never put reports anywhere else in tine-dev, the repo is public). claude-code sees them read-only at
`/workspace/advisories`. Then ask e.g. `create draft advisories from the reports`: the skill
`security-advisories` skips reports that already have an advisory (same title), asks for the GitHub login of the
reporter (credits + collaborator), shows the plan, creates the drafts and lists the links. The report files stay
untouched - delete them yourself when the drafts are fine.

*Release day:* after the CI has created the GitHub release, ask e.g. `release day for 2026.11.2`: the skill `release`
drafts the summary of the most important features and fixes (with the skill `changelog` of the tine repo) and the
announcement discussion (category Announcements, label `release`), lists the draft advisories, shows all of it and waits
for your OK and your choice of
advisories. Then it creates the discussion and sets the release as patched version of the chosen advisories; you
publish them and pin the new / unpin the previous discussion in the web UI. At last it writes Summary, Security Issues (all
published advisories of the release, with credits) and Discussion above the generated changelog of the release.

*Podcast:* give the client the link to a new episode, e.g. `publish the podcast
https://www.tine-groupware.de/podcast/05-datenschutz-in-tine/`: the skill `podcast` translates the text of the page into
English (the discussion has both, English and German; the client may ask you to paste the German text), chooses the
labels (`podcast` and the ones fitting the topic), shows the draft and creates the discussion (category Announcements)
after your OK. Then it reminds you to pin the new episode and unpin the previous one in the web UI.

*Errors:* `GITHUB_TOKEN is not set` / HTTP 401 → token missing or expired (step 1, 4). HTTP 403 / 404 → the token
lacks a permission (releases: Contents), or (advisories) your account lacks the role. `docker logs githubctl` shows
the requests.

**Taiga:** `taigactl` (repo `ai-tools/taiga-mcp`, module `taigactl`) is an MCP server for the user stories of Taiga
projects. Each project is an **instance**, given by its URL (e.g. `https://taiga.example.org/project/my-project` - the
tools take no project): one (`TAIGA_URL`, ...) and / or several (`TAIGA_INSTANCES`), also on different Taiga servers.
Clients reach it as MCP server `taiga` at `http://taigactl:3005/mcp` (`Authorization: Bearer ${MCP_AUTH_TOKEN}`, only
in `devctl-net`). The Taiga credentials stay in taigactl, the client never sees them.

*Access control - AI levels:* the AI level of the clients is the protection level of their models - `public`
(providers without special commitments), `contracted` (providers under contract, data processing agreement with the
customer) or `private` (own hardware / data center, local). A client reads only the user stories a person released
for its level or a lower one, by a tag in Taiga (`public-ai`: all levels; `contracted-ai`: contracted and private;
`private-ai`: private only):

* **at the story** - its own level tag goes first (the lowest one counts);
* else at its **epics**, if one of them has a level tag - then the epics decide, not the project: all its epics need
  a level tag, the strictest one counts (e.g. project `public-ai`, epic `private-ai`: only private clients) - for
  large projects not released as a whole;
* else at the **project** (project tags `public-ai`, `contracted-ai`, `private-ai` - Taiga: project settings, only
  project admins).
* Without any of these no client reads a story, not even a private one (also in doubt, e.g. epics taigactl can't
  read). Stories in the answers have `ai_level` and
  `ai_level_source` (`story`, `epic`, `project`).

Writing (only when you ask for exactly that change):

* **Stories the client can't read:** only new comments and attachments (and changing / deleting its own), and only if
  its **twin is assigned** to the story and a member of the project - assign the twin in Taiga to hand it a story
  "blind" (e.g. to report back on it). Only people assign twins: the client can't (not even its own twin, not even on
  readable stories). The answers carry nothing of the story. Never description, title, tags, status or the comments /
  attachments of others.
* **No writing down:** before the client writes content (title, description, tags, comments, attachments) to a story a
  lower level reads, taigactl lifts the story: it replaces the lower level tags by the tag of the client's level. Only
  people lower a story again.
* **Creating:** new stories start in the status `TAIGA_INBOX_STATUS` (e.g. "New" - you move them on) with the tag of
  the client's level; without that setting the client doesn't create stories.
* **Rate limits** per client: writes per story and hour, created stories per hour / day (`TAIGACTL_LIMIT_*`, see the
  README of `ai-tools/taiga-mcp`).

taigactl enforces this, whatever the Taiga user may do in Taiga. The level of the clients of tine-dev is
`TAIGA_AI_LEVEL` in `.env` (default `public`; Claude Code and opencode share the token `MCP_AUTH_TOKEN`). taigactl
can't see which model reads its answer: set the level of the weakest model any client uses - e.g. `public` as soon as
opencode can use a public model. Own tokens of clients with their own level: `TAIGACTL_CLIENTS` (see the README of
`ai-tools/taiga-mcp`). Epics and the twin need a taiga-auth that allows agent tokens `GET /api/v1/epics` and
`GET /api/v1/users/me` (taiga-auth >= a188bfa; a token limited to paths needs exactly `/api/v1/users/me`);
without, epics release nothing and the client can't write to stories it can't read.

*Setup:*

1. `.env`: `TAIGA_URL` (the project URL as shown in the browser) and the Taiga user the client acts as:
   * `TAIGA_TOKEN` (default): an agent token of [taiga-auth](https://github.com/ecclesias-de/taiga-auth) - in Taiga:
     user settings → **Access tokens** → *Create new token*: *For* your twin "<name> (Agent)" (the history of Taiga
     shows that an agent made the change; the twin is a member of every project of its person, with the agent role
     of the project), *Permission* **read and write** (read only: listing and reading only), *Valid for* at most 90
     days. The token (`tgat_...`) is shown only once - put it into `.env` right away. Expired or revoked: the tools
     answer HTTP 401 - create a new one, then step 3.
   * without taiga-auth: `TAIGA_USERNAME` / `TAIGA_PASSWORD` of a separate Taiga user that is only member of this
     project (taigactl logs in and renews the login itself). If `TAIGA_TOKEN` is set too, the token is used.

   `TAIGA_INBOX_STATUS`: the status of user stories the client creates (a status of the project, e.g. "New").
   The API is expected at `<host of TAIGA_URL>/api/v1`; otherwise set `TAIGA_API_URL` (taiga.io:
   `https://api.taiga.io/api/v1`). Another name for the tag `public-ai`: `TAIGA_ACCESS_TAG`.
   *Several projects:* `TAIGA_INSTANCES`, a JSON object on **one line** in single quotes (nothing in it is
   substituted then, e.g. a `$` of a password), instance name => the same settings: `url` (required), `api_url`,
   `token` (or `username` / `password`), `access_tag`, `inbox_status`. Names: `a-z`, `0-9`, `-`, at most 20
   characters. `TAIGA_URL` can stay - that is the instance `default`. One token works for all projects of its Taiga
   server the twin is member of.
   ~~~
   TAIGA_INSTANCES='{"intern": {"url": "https://taiga.example.org/project/foo", "token": "tgat_...", "inbox_status": "New"}, "customer": {"url": "https://tree.taiga.io/project/bar", "api_url": "https://api.taiga.io/api/v1", "username": "...", "password": "..."}}'
   ~~~
2. `pullup.yml`: add `taigactl` to the `composeFiles` of your profile (next to `aicoding` and a client module). The
   image is only in the gitlab registry: `docker login dockerregistry.metaways.net` (gitlab user with access to
   `ai-tools/taiga-mcp`).
3. `eval "$(./console docker:composestring) up -d taigactl claude-code"` - taigactl and the clients are not
   recreated by `./console docker:up`; the same after changing the settings.
4. Check in Claude Code: `/mcp` lists `taiga` as connected.

*Tools* (per instance; with several instances they are prefixed with it: `intern_get_user_story`, ... - the target is
part of the tool name, the descriptions name project and host):

| tool | does |
|------|------|
| `get_project` | statuses, members, sprints and tags of the project (the names the other tools take), the access of the client (level, twin, inbox status) |
| `list_user_stories`, `get_user_story` | user stories readable for the AI level of the client (filter by text, status, open / closed, assignee, sprint / backlog, tags); one by ref with description, comments and attachments |
| `create_user_story`, `update_user_story` | create user stories (in the inbox status) / change readable ones (subject, description, status, assignee, sprint, tags; update optionally with a comment) |
| `add_user_story_comment`, `edit_user_story_comment`, `delete_user_story_comment` | comment on a user story; change / delete the twin's own comments |
| `add_user_story_attachment`, `delete_user_story_attachment` | attach a file of `/workspace/gitlab-files` (taigactl reads `data/gitlab-files` read only) to a user story; delete the twin's own attachments |

One MCP server per instance instead (e.g. own permission rules): `http://taigactl:3005/mcp/<instance>` serves one
instance with the plain tool names (`/mcp/default`: the one of `TAIGA_URL`) - as own entries of the client, not in
`configs/claude/mcp.json` (shared by everyone).

Deleting user stories is not possible with taigactl. *Usage:* just ask the client (skill `taiga`), e.g. `create a user
story for ...`, `move #12 to "Ready for test" and comment the MR link`, `attach the screenshot to #12`. *Errors* (they
say what to do): HTTP 401 → the token is expired, revoked or invalid (a new one, step 1, 3); `Taiga login failed` →
username / password wrong. HTTP 403 "Token scope 'read' ..." → the token is read only. HTTP 403 / 404 otherwise → the
Taiga user (the twin of the token) is no member of the project, or the URL / API URL is wrong. `not readable for this
client` → the user story isn't released for the level of the client. `... if its twin "..." is assigned` → assign the
twin to the story in Taiga. `no inbox status` → `TAIGA_INBOX_STATUS`. `rate limit` → wait, or raise the limit.
`TAIGA_INSTANCES: ...`, `TAIGA_TOKEN: ...`, `TAIGA_AI_LEVEL: ...` → the setting is invalid (the message says what,
without passwords and tokens). `docker logs taigactl` shows the requests and reached rate limits.

**Task board:** the skill `board` lets the client work tasks you queue as issues in an own, private gitlab project
(e.g. `tine20/<username>-ki-workflow`). Its issue board has one list per label: `To Do`, `In Progress`, `Feedback`,
`Ready for Test` (case doesn't matter, e.g. `to do` works too; the client never creates labels).
**Create it:** paste `scripts/gitlab/create-board.js` into the browser developer console on a gitlab page (namespace
and name at the top) - it creates the private project, the labels and the board with the four lists, and keeps what
exists already. Ask e.g. `work the board`: it picks the `To Do` issues in board order (and `Feedback` issues you
answered), works on them one by one and moves them to `Feedback` (questions in the issue) or `Ready for Test` (draft MR, linked in the issue). Its notes start with
`🤖 <agent>:` (e.g. `🤖 Claude:`, `🤖 opencode:`). Moving an issue to `To Do` is your OK to commit, push and open a draft MR for it. You close an issue
after testing; the client removes the column label of closed issues. Then create the tokens again with
`scripts/gitlab/create-tokens.js` - it adds the board project `tine20/<username>-ki-workflow` if it exists (another
path: add it to `projects` there; the token gets `read_work_item`, `create_work_item`, `update_work_item`,
`read_label`), then ask the client to check the board (`set up the board <project>`).

**Skills for the clients:** `.agents/skills` holds all skills of tine-dev: the skills for working in this setup,
e.g. `mergerequests` (review MRs, work on them, answer review threads with gitlab-mcp and devctl), and
`tine-dev-env` for working on tine-dev itself. They are mounted read-only into the clients (Claude Code:
`~/.claude/skills`, opencode: `skills` in `configs/opencode/config/opencode.json`), as the clients don't see
tine-dev. Skills about the tine code itself belong into the tine repo (`.agents/skills` there). Where the skills
live, who reads them and how to add one: `AGENTS.md`, "Skills".

**Logs for the clients:** the `aicoding` module adds a second tine log writer (`configs/aicoding/logger.inc.php`,
JSON, DEBUG) and writes PHP errors of web requests to a file (`configs/aicoding/php-fpm-errors.ini`; nginx cuts
them after ~1 KB in docker logs, and they are no longer in docker logs of web then). Both live in the volume
`tine20-logs` (`/var/log/tine20` in web), the clients get it read-only at `/workspace/logs`. `docker:up -d` and
`docker:webpackrestart` empty them (they grow by MBs per minute on DEBUG). The normal log in docker logs is unchanged.
After enabling it: `./console docker:up -d` (web) and `eval "$(./console docker:composestring) up -d claude-code"`
(the client).

**Users / Linux:** bind mounts keep the uid of the host, the clients' images run as `node` (uid 1000) - with a
checkout of another uid they couldn't write it. `configs/aicoding/run-as-checkout-owner.sh` (needs root) gives
`node` the uid/gid of the owner of the checkout. claude-code runs as `node` and calls it in a `post_start` hook as
root (Docker Compose >= 2.30): sessions (`docker exec`) run as `node` without `-u`. opencode starts as root with it
as entrypoint (its main command is the client): open sessions there with `docker exec -u node ...` (without
`-u node` they run as root and leave root-owned files in the checkout). devctl runs as root, but runs git (fetch, push) and `./console` as the owner of the checkout, with the group of
the docker socket. On Docker Desktop (macOS) the ownership is mapped anyway, nothing changes there. Files that
older devctl versions or client sessions as root created in the checkout break git of the host user, check once:
`find tine20 ! -user $(id -u)` (fix: `sudo chown -R $(id -u):$(id -g) tine20`).

**Git protection:** clients get a writable checkout incl. `.git` (commits), but the parts of `.git`
that make git run code — `config` (fsmonitor, filters, aliases, ...), `hooks`, `modules`, `worktrees`
and `commondir` (git reads config and hooks from the dir it names) — are mounted read-only, and every
path leading to them is a mount point, so it can't be renamed and replaced. `./console` creates
`.git/commondir` containing `.` (the git dir itself) for that. Clients can't run git commands that
write the config (`push -u`, `branch --set-upstream-to`, `remote add`, `submodule init`); run them on
the host. `./console` runs git with fsmonitor and hooks disabled. Remaining risk: nested repos —
git (and shell prompts showing git status) in a sub dir uses the nearest `.git`, e.g. a planted
`tine20/Foo/.git` or the composer source installs in `tine20/vendor/*/.git`; check `git rev-parse
--show-toplevel` before running git in sub dirs, and don't register vendor repos in your IDE.

**Working on tine-dev with a client:** the clients don't see tine-dev (opencode only its skills and memory files). For
work on tine-dev itself uncomment the mount `${TINE_DEV_DIR}:/workspace/tine-dev` in `compose/aicoding-claude-code.yml`
(opencode: `./:/tine-dev` in `compose/aicoding-opencode.yml`) temporarily and recreate the client
(`eval "$(./console docker:composestring) up -d claude-code"`). Writable, it removes the separation: `./console` (its
code, the compose files, `pullup.yml`, `.env`) runs with the docker socket, a change there runs code on the host.
So while a container other than devctl has tine-dev, a dir above it (e.g. your home dir) or a path `./console` runs or
reads (`cli`, `compose`, `.env`, ... - `TINE_DEV_PROTECTED` in `dockerfiles/devctl/devctl.php`) mounted writable,
devctl refuses

* the tools that run `./console`: `change_branch`, `up`, `restart_webpack`, `tine_console`, `lang_helper`,
  `data_list`, `data_use`, `data_drop`, `cleanup`
* `fetch` and `push`: their git runs with the token in the repo the symlink `tine-dev/tine20` points to, which the
  client could point to a repo with a git config of its own

with an error naming the container and the mount (checked on every call, also volumes bound to a host dir). `exec`,
`ps`, `logs` and the `gitlab_*` tools keep working. Only you run `./console` meanwhile, after looking at the changes.
`./console docker:up` warns about a writable mount of tine-dev or a dir above it in a client (network `devctl-net`)
and refuses it for other services (unless they are in `trustedServices`). Read-only (`:ro`) is enough if the client
only reads tine-dev, devctl works as usual then.

`.env` stays hidden either way: both client modules always mount the placeholder `configs/aicoding/env-hidden` over
it, read-only - the client can neither read the tokens nor change them. Everything else in tine-dev is visible with
the mount, also read-only: e.g. `claude-data` (credentials and sessions of Claude Code), `data` (security reports),
local files of yours.

When done, before the next `./console` - recreating the client with `./console docker:composestring` runs it too:

1. `docker stop claude-code` (or `opencode`, plain docker): the client can't change anything anymore.
2. Check what the client changed: `git status` and `git diff` in tine-dev, including untracked files (e.g. a new
   compose file), and what git doesn't show: `.env`, `pullup.yml` / `pullup.json`, `cli/config.yml`,
   `data/state.json`, the symlink `tine20`, `vendor` (`rm -rf vendor && composer install`), and `.git/config` and
   `.git/hooks` of tine-dev - git runs them on the host.
3. Comment out the mount again and recreate the client: `eval "$(./console docker:composestring) up -d claude-code"`.

**Adding a new client:** create `compose/aicoding-<client>.yml` with the client service and add
`devctl-net` to its `networks` and the devctl MCP server to its config (plus `internal_network`/`external_network` as needed).
Nothing in `aicoding.yml` needs to change.

**Migrating from the old `opencode` module:** replace `"opencode"` in your profile (`pullup.yml`) with
`"aicoding", "aicoding-opencode"` (and/or `"aicoding-claude-code"`), then run
`eval "$(./console docker:composestring) up -d --remove-orphans"` once (or `docker rm -f` the containers you
dropped) and `./console docker:up`.

## opencode

see https://opencode.ai/docs/

opencode 2 (npm `@opencode/cli`, image `dockerfiles/opencode`) runs in server mode (`opencode serve`, port 4096),
exposed via traefik.

1. Add your LLM provider credentials: `METAWAYS_AI_BASE_URL` + `METAWAYS_AI_API_KEY` in `.env`
   (or export them in your shell before `./console docker:up`).
   Alternatively adjust `configs/opencode/config/opencode.json` for your own LLM provider
2. Add `"aicoding", "aicoding-opencode"` to `composeFiles` of your profile (`pullup.yml`, e.g. a copy of `ai`) and run `./console docker:up`.
3. Open https://opencode.local.tine-dev.de/ - not the container IP (`http://172.x.x.x:4096`): it changes with every
   recreation of the container, so the browser can't keep the login for it
   - OR run in shell:
   ~~~
   docker exec -it -u node opencode bash
   # attach to the server of the container (same sessions as the browser), not to a new background service
   opencode --server http://localhost:4096 /tine20
   ~~~
4. The server is protected by a password: `OPENCODE_PASSWORD` in `.env` (see "Settings and tokens"), required -
   compose stops with a message without it (opencode would generate a new random one on every start). The web UI asks
   for it in its login form (the API takes it as Basic auth, username `opencode`): let the browser save it for
   https://opencode.local.tine-dev.de/. In the container, `opencode --server http://localhost:4096` picks it up from
   the environment automatically.
5. [browser] add project "tine20" via "+" button and adding the dir "/tine20"
   (your Tine checkout, writable). Of tine-dev opencode only sees, read-only, the skills (`/tine-dev/.agents/skills`)
   and the files of the memory (7., 8.); to let it read or work on all of tine-dev, see "Working on tine-dev with a
   client".
6. The repo bundles a skill with environment context:
   `.agents/skills/tine-dev-env/SKILL.md` (in the container: `/tine-dev/.agents/skills/...`).
7. Runtime data in `opencode-data` (gitignored, like `claude-data` of claude-code), kept across recreations of the
   container: `share` (`~/.local/share/opencode`: sessions, auth, snapshots) and `state` (`~/.local/state/opencode`:
   prompt history, selected model). It may hold Sentry data - never mount it into another client.
8. Memory (like the auto memory of Claude Code): opencode keeps facts across sessions in `opencode-data/memory`
   (`/workspace/memory` in the container) - one file per fact and the index `MEMORY.md`. The rules
   (`configs/opencode/memory.md`) and the index are loaded into every session (`instructions` in
   `configs/opencode/config/opencode.json`), the files on demand. Ask e.g. `remember that ...`; review or delete the
   files there like any notes. opencode also reads the memory of Claude Code (only its memory dirs of
   `claude-data`, read-only at `/tine-dev/claude-data/projects/*/memory`), not the other way round - opencode may see
   Sentry data, Claude Code must not.

You can also run opencode directly on your host in this repo — `AGENTS.md` and the skill above
provide the environment context.

### Show available models of provider

~~~
curl -s $METAWAYS_AI_BASE_URL/models -H "Authorization: Bearer $METAWAYS_AI_API_KEY" | jq
~~~

### UFW rule

You might need to add a UFW rule to allow outgoing connections to the AI-API server:

    sudo ufw route allow from any to $METAWAYS_AI_API_IPADDRESS

## claude-code
    docker exec -it -w /workspace/tine20 claude-code claude --chrome

Sessions run as `node` (with the uid/gid of the owner of the checkout), never use `-u root`: files root creates
(git objects, checked out files, `claude-data`) belong to root on the host then. Containers from before
`post_start` (`user: root`) need a recreation: `eval "$(./console docker:composestring) up -d claude-code"`.

**Updates of Claude Code:** the image installs Claude Code as root (`npm install -g`), the client runs as `node` and
can't change it - neither its version nor with it its permissions and hooks (its own auto updater is off,
`DISABLE_AUTOUPDATER` in `configs/claude/settings.json`). Instead the `post_start` hook updates it as root, whenever
compose starts the container (`./console docker:up` after a change, or
`eval "$(./console docker:composestring) up -d --force-recreate claude-code"`), to `CLAUDE_CODE_VERSION` of `.env`:
`latest` (default), `stable` (about a week behind) or a version like `2.1.352` to pin it; empty keeps the version
of the image. Running sessions keep their version, new ones get the update. A new image (`.meta/app_version`, tag
`claude-code-image-<version>-mw<n>`) is needed for the rest of the image only (node, PHP, tools) - or to start
without the download (about 360 MB).

Paths in the container:

- `/workspace/tine20` — your Tine checkout (writable, work and commit here; git config, hooks etc. read-only)
- no tine-dev and no docker: the stack is controlled via the devctl MCP server (see above). `/workspace/tine-dev`
  only holds the placeholder for `.env`, unless you mount tine-dev (see "Working on tine-dev with a client")

# E2E Monitor

Opens the bookmarks listed in `MONITOR_BOOKMARKS_JSON` (`tine20/tests/e2etests/.env.monitor`) in a real
browser and checks that the target pages load. Triggered by the CLI method `Tinebase.monitoringCheckExternal`
(Nagios result). The tine20 MR pipelines run it as job `js-e2e-monitor-tests-source`.
Test details: `tine20/tests/e2etests/src/monitor/monitor.md`.

## Quick start

1. Add `"monitor"` to `composeFiles` in `pullup.json`.
2. Set `'monitoringEnabled' => true` in the `externalMonitoring` section of
   `configs/conf.d/custom.inc.php` (don't commit it).
3. `./console docker:up` - installs `tine20/tests/e2etests/node_modules` if `package-lock.json` changed
   (also after a branch switch: restart the container, e.g. `docker restart tine20-monitor-1`).
4. **Create the quickstart bookmark yourself** (again after every `tine:install`): name `Metaways Impressum` and URL `https://www.tine-groupware.de/impressum`.
5. Run it:

       docker exec --user tine20 tine20-web-1 sh -c "cd /usr/share/tine20/ && php tine20.php --method Tinebase.monitoringCheckExternal"

   Expected: `EXTERNAL MONITORING OK | ...`

## Config (`externalMonitoring`)

| Option | Default | Description |
|--------|---------|-------------|
| `monitoringEnabled` | `false` | Off: the method reports `EXTERNAL MONITORING INACTIVE` |
| `serverUrl` | `http://monitor:3000` | Monitor server, reachable from the web container |
| `requestTimeout` | `180` | Seconds; keep it above `MONITOR_SERVER_RUN_TIMEOUT` (ms, default `150000`) + 15 s |

k8s: same section in the deployed `config.inc.php`; env vars (e.g. `MONITOR_BOOKMARKS_JSON`) win
over the `.env` files baked into the `monitor` image. The image writes `result.json` to
`/tmp/tine-e2e-monitor-external-websites/` (`MONITOR_RESULT_FILE`): its tests dir belongs to root.

## Results

| Exit code | Message | Meaning |
|-----------|---------|---------|
| 0 | `INACTIVE` | `monitoringEnabled` is `false` |
| 0 | `OK` | All targets loaded |
| 1 | `WARN` | A run is already in progress |
| 1 | `FAIL` | Target(s) failed, see `failedTests` / `testErrors` |
| 2 | `CRIT` | `serverUrl` missing, monitor server not reachable or invalid answer |
| 2 | `CRIT: monitor error` | The server answers with `error`: `result.json` not writable, run ended without a result, or run stopped at `MONITOR_SERVER_RUN_TIMEOUT` |

`Error__Invalid_config_in_MONITOR_BOOKMARKS_JSON`: `MONITOR_BOOKMARKS_JSON` is missing or not valid JSON
with a `targets` array.

## Debugging

    docker exec tine20-web-1 curl -s http://monitor:3000/health        # server up?
    docker exec tine20-web-1 curl -s -X POST http://monitor:3000/run   # raw server answer, `error` says why the run has no valid result
    docker exec tine20-monitor-1 npm run test:monitor                  # raw jest output
    docker logs --tail 50 tine20-monitor-1                             # server log: result file, timeouts

DEBUG/INFO lines in the output: add `"lessLogs"` to `pullup.json` and `./console docker:up`.

