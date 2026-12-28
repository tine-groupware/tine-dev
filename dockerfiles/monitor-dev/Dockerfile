# E2E monitor image for the dev setup (compose/monitor.yml): only node + the Chrome
# pinned by e2etests/package-lock.json; tests and node_modules are mounted.
# Built by the CI, see monitor_image in .gitlab-ci.yml (context: tine20 tests/ dir).

ARG APP_VERSION
FROM ghcr.io/tine-groupware/tine-dev/puppeteer:${APP_VERSION}

# Bake in the exact Chrome version pinned by the e2e tests' puppeteer.
# Only package.json + lock are needed for that; the install below is throwaway.
# Owned by node: compose/monitor.yml installs a newer Chrome at startup if the lock file needs one.
COPY e2etests/package.json e2etests/package-lock.json /opt/e2e/
RUN cd /opt/e2e \
    && PUPPETEER_CACHE_DIR=/opt/puppeteer npm install --no-audit --no-fund \
    && PUPPETEER_CACHE_DIR=/opt/puppeteer npx puppeteer browsers install chrome \
    && chown -R node:node /opt/puppeteer \
    && rm -rf /opt/e2e /root/.npm
# Use the baked-in Chrome for Testing, not the base image's distro chromium
ENV PUPPETEER_CACHE_DIR=/opt/puppeteer
ENV PUPPETEER_EXECUTABLE_PATH=

WORKDIR /usr/share/tests/e2etests

# Unprivileged user (uid 1000, matches user: "1000:1000" in compose/monitor.yml)
USER node
