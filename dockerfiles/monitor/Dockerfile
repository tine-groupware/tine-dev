# Monitor container for the E2E monitoring tests (Tinebase.monitoringCheckExternal).
# Setup and usage: see the "E2E Monitor" section of README.md.
#
# The build context is the tine20 checkout (./console docker:buildmonitor), not the
# tine-dev repo. Only Chrome and the system libraries are baked in; the test code and
# node_modules are mounted at runtime. The Chrome version is pinned by
# tests/e2etests/package-lock.json, so rebuild the image after upgrading puppeteer
# in the checkout.

FROM node:22-bookworm

# Chrome runtime dependencies (glibc) + fonts for text rendering
RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates \
    fontconfig \
    fonts-liberation \
    libasound2 \
    libatk-bridge2.0-0 \
    libatk1.0-0 \
    libatspi2.0-0 \
    libcups2 \
    libdbus-1-3 \
    libdrm2 \
    libgbm1 \
    libgtk-3-0 \
    libnspr4 \
    libnss3 \
    libx11-6 \
    libxcb1 \
    libxcomposite1 \
    libxdamage1 \
    libxext6 \
    libxfixes3 \
    libxkbcommon0 \
    libxrandr2 \
    xdg-utils \
    && rm -rf /var/lib/apt/lists/*

# Bake in the exact Chrome version pinned by the e2e tests' puppeteer.
# Only package.json + lock are needed for that; the install below is throwaway.
COPY tests/e2etests/package.json tests/e2etests/package-lock.json /opt/e2e/
RUN cd /opt/e2e \
    && PUPPETEER_CACHE_DIR=/opt/puppeteer npm install --no-audit --no-fund \
    && PUPPETEER_CACHE_DIR=/opt/puppeteer npx puppeteer browsers install chrome \
    && rm -rf /opt/e2e /root/.npm
ENV PUPPETEER_CACHE_DIR=/opt/puppeteer

WORKDIR /usr/share/tests/e2etests

# Unprivileged user (uid 1000, matches user: "1000:1000" in compose/monitor.yml)
USER node
