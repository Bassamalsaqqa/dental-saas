# DENTA+

<!-- proprietary-license-notice: Bassamalsaqqa -->
> **License:** Proprietary. Copyright (c) 2026 Bassamalsaqqa. All rights reserved for the original application code. Third-party components retain their own licenses. See [LICENSE](LICENSE) and [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).

DENTA+ supports bilingual clinic operations from booking through care, payment and reporting. CodeIgniter 4 serves native Studio views and APIs. Each clinic has its own records and permissions. Platform operators manage clinics, plans and services in a separate Control Plane.

[Product workflows](PRODUCT.md) · [Contract index](docs/START_HERE.md) · [Open work](docs/WORK_PROGRAM.md) · [Installed release](docs/PROJECT_STATE.md)

## Local setup and continuing on another machine

For an authorized new checkout, use Git Bash or a POSIX shell, PHP 8.2+ with `intl`, `mbstring`, MySQLi and XML support, Composer 2.2+ and Node/npm. Keep the lockfiles unchanged.

```sh
git clone --branch main https://github.com/Bassamalsaqqa/dental-saas.git &&
cd dental-saas &&
composer install --no-interaction --no-scripts --no-plugins &&
composer check-platform-reqs &&
npm ci --ignore-scripts --no-fund &&
if [ ! -e .env ] && [ ! -L .env ]; then cp .env.example .env; fi
```

On an existing checkout, [inspect local changes first](docs/START_HERE.md#fresh-thread). Preserve private configuration. In your private `.env`, set development URLs, a fresh development encryption key and explicit credentials for an [isolated synthetic MySQL or MariaDB database](docs/DEVELOPER_ONBOARDING.md#database-isolation). Keep optional features and outbound delivery off. Never reuse production credentials, customer backups or an existing business database. A clone supplies no compatible database. Do not migrate or seed during setup.

Serve only on loopback with `public/` as document root. Protect dotfiles, application source, configuration, dependencies, storage, scripts, tests, docs, logs and dumps from HTTP access. Check web PHP extensions separately, including GD for signatures. Follow the [verification guide](docs/DEVELOPER_ONBOARDING.md#verification).

### Asset preservation

Keep `public/assets/css/tailwind.css` at SHA-256 `3a51d2fffb54ae89fbb4188e3b1ddfc2bce09c7e81148adba78ce750b7fd801a`. The [build scripts](package.json) overwrite it. For authorized CSS work, build to a temporary path, compare bytes, verify runtime and print consumers and review the artifact separately.

## Deployment

`main` can advance independently of production. Publication, deployment, migrations and activation each require explicit Owner approval. Keep GitHub Actions off. Use the [controlled release procedure](docs/OPERATIONS_RUNBOOK.md#controlled-production-release) and [recovery constraints](docs/DEVELOPER_ONBOARDING.md#release-and-recovery).
