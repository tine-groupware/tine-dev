# E2E monitor image for the dev setup (compose/monitor.yml): node, the e2e node_modules and the
# Chrome pinned by e2etests/package-lock.json. The tests are mounted from the checkout; the
# node_modules come from this image (anonymous volume in compose/monitor.yml).
# Built by the CI, see monitor_image in .gitlab-ci.yml (context: tine20 tests/ dir).

ARG APP_VERSION
FROM ghcr.io/tine-groupware/tine-dev/puppeteer:${APP_VERSION}

# The base image sets PUPPETEER_SKIP_DOWNLOAD=true, so npm ci does not download a browser;
# `browsers install` bakes in the exact Chrome version pinned by the lock file.
# Owned by node: devs can `npm install` in the container to try out a dependency.
COPY e2etests/package.json e2etests/package-lock.json /usr/share/tests/e2etests/
RUN cd /usr/share/tests/e2etests \
    && npm ci --no-audit --no-fund \
    && PUPPETEER_CACHE_DIR=/opt/puppeteer npx puppeteer browsers install chrome \
    && chown -R node:node node_modules \
    && rm -rf /root/.npm
# Use the baked-in Chrome for Testing, not the base image's distro chromium
ENV PUPPETEER_CACHE_DIR=/opt/puppeteer
ENV PUPPETEER_EXECUTABLE_PATH=

WORKDIR /usr/share/tests/e2etests

# Unprivileged user (uid 1000, matches user: "1000:1000" in compose/monitor.yml)
USER node
