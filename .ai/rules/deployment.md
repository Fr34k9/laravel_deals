---
paths:
  - composer.json
  - Dockerfile
  - docker/**
  - config/database.php
---

# Deployment & Runtime Compatibility Rules

## PHP Version & Docker Build
- This project targets **PHP 8.5** (`"php": "^8.5"` in `composer.json`) and uses PHP 8.4+/8.5 APIs such as `Pdo\Mysql::ATTR_SSL_CA` in `config/database.php`.
- Production (`https://deals.fr34k.ch`) deploys on Coolify behind Traefik using the multi-stage `Dockerfile` (PHP 8.5-FPM + Nginx + 12 queue workers + `schedule:work` under Supervisor, with Vite 8 built on Node 22).

## Runtime Config Caching
- `docker/start.sh` runs `php /app/artisan optimize` as `www-data` at container startup rather than during the image build so runtime-only environment variables (such as `PROXY_URL` and `DB_*`) are not baked in as `null`. Do not move `artisan optimize` into the `Dockerfile` build stage.
