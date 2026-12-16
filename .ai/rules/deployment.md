---
paths:
  - composer.json
  - nixpacks.toml
  - config/database.php
---

# Deployment & Runtime Compatibility Rules

## PHP Version
- This project targets **PHP 8.5** (`"php": "^8.5"` in `composer.json`) and uses PHP 8.4+/8.5 APIs such as `Pdo\Mysql::ATTR_SSL_CA` in `config/database.php`.
- Production (`https://deals.fr34k.ch`) deploys behind Traefik via `nixpacks.toml` (Nginx + PHP-FPM + 12 queue workers + `schedule:work` under Supervisor). Ensure the deployment builder provides PHP 8.5 (via Nixpacks/Railpack or a custom `Dockerfile` if the host's Nixpacks channel caps out below PHP 8.5).

## Runtime Config Caching
- `nixpacks.toml` runs `php /app/artisan optimize` in `start.sh` at container startup rather than during the build phase so runtime-only environment variables (such as `PROXY_URL`) are not baked in as `null`. Do not move config caching back into the build phase.
