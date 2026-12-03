# DoonPortal — All Things Doon

**Discover. Connect. Belong.** A trusted, structured guide to Dehradun: businesses, places, events, neighbourhoods and stories.

Laravel 12 API + React 19 SPA. MySQL/MariaDB today (portable to PostgreSQL), Groq as the configurable AI provider.

## Quick start

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed                    # roles, areas, categories
php artisan db:seed --class=DemoDataSeeder    # optional fictional demo content
composer dev                                  # http://localhost:8000
```

Create the MySQL database first (`doonportal`, utf8mb4). Set `GROQ_API_KEY` in `.env` when the AI engine is in use; never commit it.

## OpenStreetMap import

Business discovery takes OpenStreetMap places from a downloaded extract, not from daily Overpass queries. Geofabrik has no Uttarakhand-only file: Uttarakhand (and Dehradun) is in the India **Central Zone** extract (about 340 MB), which the import crops to Dehradun.

1. Download the extract (or let the command do it with `--download`):

   ```bash
   mkdir -p storage/app/osm
   curl -L -o storage/app/osm/source-latest.osm.pbf https://download.geofabrik.de/asia/india/central-zone-latest.osm.pbf
   ```

2. Run the import. New named businesses inside Dehradun are queued in Admin > AI discoveries, deduped against existing listings by OpenStreetMap id, then by name nearby or phone. No AI is used; the nightly run writes descriptions, and nothing is published without one.

   ```bash
   php artisan doon:osm-import --dry-run    # counts per category, writes nothing
   php artisan doon:osm-import              # or: php artisan doon:osm-import /path/to/file.osm.pbf
   ```

   It works with plain PHP (measured on the December 2026 Central Zone file: about 2 minutes, under 100 MB memory; it holds about 490 named businesses inside Dehradun before dedupe). If [osmium-tool](https://osmcode.org/osmium-tool/) is installed (`apt install osmium-tool`), the file is cropped to Dehradun first, which makes this take seconds.

3. Monthly refresh: already scheduled in `routes/console.php` (`doon:osm-import --download --scheduled`, 2nd of each month, 02:30 IST). It needs the scheduler cron (`* * * * * php artisan schedule:run`) and discovery switched on in Admin > AI settings. Only places not seen before are added.

Related settings (`.env`): `OSM_EXTRACT_URL`, `OSM_EXTRACT_PATH`, `OSMIUM_BINARY`, `DISCOVERY_OVERPASS` (old daily queries, off), `DISCOVERY_ALERT_EMAIL` (run alerts), `SEARCH_CONSOLE_CREDENTIALS` / `SEARCH_CONSOLE_SITE` (listings report). To write descriptions for listings that went out without one: `php artisan doon:describe-backfill --month=2026-11`. Details: [docs/ai-data-engine.md](docs/ai-data-engine.md).

## Checks

```bash
php artisan test
vendor/bin/pint --test
npm run lint
npm run build
```

## Documentation

| Doc | Contents |
|---|---|
| [docs/product-blueprint.md](docs/product-blueprint.md) | Product scope and principles |
| [docs/architecture.md](docs/architecture.md) | Stack, code layout, mechanisms, decisions |
| [docs/database-erd.md](docs/database-erd.md) | Schema diagram, constraints, statuses |
| [docs/api-specification.md](docs/api-specification.md) | `/api/v1` endpoints |
| [docs/ai-data-engine.md](docs/ai-data-engine.md) | AI provider and Phase 14 design |
| [docs/implementation-roadmap.md](docs/implementation-roadmap.md) | Phases and next steps |
| [docs/implementation-status.md](docs/implementation-status.md) | Task ledger and known issues |
| [docs/deployment-runbook.md](docs/deployment-runbook.md) | Setup, checks, production checklist |
| [docs/security-checklist.md](docs/security-checklist.md) | Security controls and gaps |
