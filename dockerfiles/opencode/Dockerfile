# opencode 2 (npm package @opencode/cli, version = .meta/app_version), based on the Dockerfile of ghcr.io/pilinux/opencode
FROM node:24.21.0-bookworm

ARG APP_VERSION

WORKDIR /app

RUN if [ -z "${APP_VERSION}" ]; then \
    echo "APP_VERSION missing: docker build --build-arg APP_VERSION=\$(cat dockerfiles/opencode/.meta/app_version) ..." >&2; \
    exit 1; \
  fi && \
  npm i -g "@opencode/cli@${APP_VERSION}" && \
  npm cache clean --force && \
  installed_version_raw="$(opencode --version)" && \
  installed_version="${installed_version_raw##*v}" && \
  echo "Installed opencode version: ${installed_version}" && \
  if [ "${installed_version}" != "${APP_VERSION}" ]; then \
    echo "Expected opencode version ${APP_VERSION}, got ${installed_version}" >&2; \
    exit 1; \
  fi

# tools for the agent: docker cli (DOCKER_HOST is empty in compose, kept for own setups), php
RUN install -m 0755 -d /etc/apt/keyrings \
    && curl -fsSL https://download.docker.com/linux/debian/gpg | gpg --dearmor -o /etc/apt/keyrings/docker.gpg \
    && chmod a+r /etc/apt/keyrings/docker.gpg \
    && echo \
      "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/debian \
      $(. /etc/os-release && echo "$VERSION_CODENAME") stable" | \
      tee /etc/apt/sources.list.d/docker.list > /dev/null \
    && apt-get update \
    && apt-get install -y --no-install-recommends docker-ce-cli docker-buildx-plugin docker-compose-plugin php-cli \
    && rm -rf /var/lib/apt/lists/*

# opencode runs as node (uid 1000 of the base image): compose starts as root and configs/aicoding/run-as-checkout-owner.sh
# gives node the uid/gid of the owner of the checkout, then drops to node
RUN mkdir -p /home/node/.local/share/opencode/ && \
  mkdir -p /home/node/.local/state/opencode && \
  mkdir -p /home/node/.config/opencode/ && \
  chown -R node:node /home/node

USER node

CMD ["opencode", "serve", "--hostname", "0.0.0.0", "--port", "4096"]
