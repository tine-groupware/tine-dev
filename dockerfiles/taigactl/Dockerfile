# taigactl: MCP server for AI coding clients (Taiga user stories), see taigactl.php
# and compose/taigactl.yml
FROM php:8.4-cli-alpine
COPY taigactl.php /opt/taigactl/taigactl.php

ENV PHP_CLI_SERVER_WORKERS=4
EXPOSE 3005
USER nobody
CMD ["php", "-S", "0.0.0.0:3005", "/opt/taigactl/taigactl.php"]
