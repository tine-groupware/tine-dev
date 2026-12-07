#!/usr/bin/env bash
# 100% fresh local dev environment:
#   ./scripts/fresh-dev.sh                      (full wipe: images + state + dep caches)
#   KEEP_IMAGES=1 ./scripts/fresh-dev.sh        (state wipe only, keeps images, faster)
#   KEEP_PULLUP=1 ./scripts/fresh-dev.sh        (leaves pullup.yml / pullup.json and the selected profile untouched)
#   KEEP_NODE_MODULES=1 ./scripts/fresh-dev.sh  (keeps node_modules, skips the npm install of docker:up)
#   TINE_INSTALL_LOGS=1 ./scripts/fresh-dev.sh  (outputs tine:install logs)
#   ASSUME_YES=1 ./scripts/fresh-dev.sh         (no confirmation prompt, e.g. without a terminal)
#
# It prints what it is going to do and asks for confirmation first.
#
# Run it on the host, not inside devctl (aicoding module): docker:down would stop the devctl container
# it runs in, so docker:down refuses there (DEVCTL_SKIP_SERVICES is set) and this script aborts.
#
# TODO: Refactor this to be used as ./console src:freshDevEnv with the options described above.

set -euo pipefail
cd "$(dirname "$0")/.."

if [ -t 1 ]; then
  BLUE=$'\033[1;94m'
  RESET=$'\033[0m'
else
  BLUE=''
  RESET=''
fi

step() {
  printf '\n%s==> %s%s\n\n' "$BLUE" "$*" "$RESET"
}

step "This will:"
echo "  - ./console docker:down: remove all containers + networks of the stack (the DB lives in the db"
echo "    container -> all datasets are wiped) and the volumes tine20_tinefiles (files dir + stored license),"
echo "    tine20_tine20-src, tine-dev-tine20-src"
if [ "${KEEP_IMAGES:-0}" != "1" ]; then
  echo "  - remove ALL unused docker images and networks (affects every project on this machine!)"
  if [ "${KEEP_NODE_MODULES:-0}" != "1" ]; then
    echo "  - remove vendor, data/composer and node_modules (incl. the per major branch copies)"
  else
    echo "  - remove vendor and data/composer (node_modules are kept, KEEP_NODE_MODULES=1)"
  fi
fi
if [ "${KEEP_PULLUP:-0}" != "1" ]; then
  echo "  - rename pullup.yml / pullup.json to *.bak and reset the selected profile / dataset"
fi
echo "  - start the stack and install tine"
echo

if [ "${ASSUME_YES:-0}" != "1" ]; then
  if ! { exec 3< /dev/tty; } 2>/dev/null; then
    echo "no terminal to ask for confirmation - run it with ASSUME_YES=1 to skip the prompt" >&2
    exit 1
  fi
  read -r -u 3 -p "Continue? [y/N] " answer
  exec 3<&-
  [[ "$answer" =~ ^[yY]$ ]] || exit 1
fi

step "[1/7] Stopping and removing containers + networks + tine-dev volumes (docker:down)"
./console docker:down

# safety net: a fresh install needs tinefiles gone (if it is still in use, docker:down exits 1 and
# set -e aborts above already)
if docker volume inspect tine20_tinefiles >/dev/null 2>&1; then
  echo "volume tine20_tinefiles still exists (in use?) - aborting" >&2
  exit 1
fi

if [ "${KEEP_IMAGES:-0}" != "1" ]; then
  step "[2/7] Removing ALL unused docker images/networks"
  docker image prune -a -f
  docker network prune -f

  step "[3/7] Removing local dependency caches (recreated by docker:up)"
  rm -rf tine20/tine20/vendor data/composer
  if [ "${KEEP_NODE_MODULES:-0}" != "1" ]; then
    rm -rf tine20/tine20/Tinebase/js/node_modules tine20/.git/tine-dev cache/node_modules_*
  fi
else
  step "[2-3/7] Skipped Docker cleanup (KEEP_IMAGES=1)"
fi

if [ "${KEEP_PULLUP:-0}" != "1" ]; then
  step "[4/7] Resetting to the profile default of .pullup.yml (pullup.yml / pullup.json -> *.bak, no profile / dataset selected)"
  for f in pullup.yml pullup.json; do
    if [ -f "$f" ]; then mv "$f" "$f.bak"; fi
  done
  rm -f data/state.json
else
  step "[4/7] Skipped pullup.yml / pullup.json reset (KEEP_PULLUP=1)"
fi

step "[5/7] Starting stack in detached mode"
./console docker:up --detached

COMPOSE=$(./console docker:composestring | tail -n 1)

step "[6/7] Waiting for database ..."
./console tine:awaitdb

if [ "${TINE_INSTALL_LOGS:-0}" != "1" ]; then
  step "[7/7] Installing Tine (mailstack init/reset, redis flush, install, postInstall) silently"
  ./console tine:install >/dev/null 2>&1
else
  step "[7/7] Installing Tine (mailstack init/reset, redis flush, install, postInstall)"
  ./console tine:install
fi

step "Done."
echo "ATTENTION: Stack runs in detached mode."
echo "How to stop Docker containers:"
echo "./console docker:stop"


# without a terminal (e.g. ASSUME_YES=1 in a script) don't wait for a key and don't follow the logs
if { exec 3< /dev/tty; } 2>/dev/null; then
  echo
  printf "Press any key to follow the live logs (Ctrl+C exits the script; the stack keeps running) ..."
  echo
  read -r -n 1 -u 3
  exec 3<&-
  eval "$COMPOSE logs -f"
fi
