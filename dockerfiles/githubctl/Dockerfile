# githubctl: MCP server for AI coding clients (GitHub issues, discussions, security advisories), see githubctl.php
# and compose/aicoding.yml
FROM php:8.4-cli-alpine
COPY githubctl.php /opt/githubctl/githubctl.php

ENV PHP_CLI_SERVER_WORKERS=4
EXPOSE 3004
USER nobody
CMD ["php", "-S", "0.0.0.0:3004", "/opt/githubctl/githubctl.php"]
