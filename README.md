# Healthware CRM

CRM for Healthware Pvt Ltd (HWPL) on SAP Business One (SQL Server): leads, accounts and doctors, opportunities, quotations with discount and MSP approval, demos, forecast for principal POs, dealer sales and serial traceability, targets, and role-based reports. Web app for the office, phone app for the field.

Built by TEKROI Private Limited.

## Where things are

| Path | What |
|---|---|
| `docs/SPEC.md` | The build specification. Every module builds against it. |
| `docs/source/` | HWPL's requirements (v3) and the workflow explorer they were turned into. |
| `CLAUDE.md` | Rules for every developer and Claude Code session. |
| `sap-setup/manifest.json` | UDFs and UDTs the CRM needs in SAP. |
| `.env.example` | Settings, with dummy values. |

Clickable prototype for flow review: https://sivapolu.github.io/hwpl-crm-prototype/

## Status

Phase 0 (foundation) in progress: project setup, sign-in, and Region/Cluster/dropdown masters done. Build order is in `docs/SPEC.md` section 22.

## Run it locally

```bash
composer install
cp .env.example .env
php artisan key:generate
npm ci
npm run build
php artisan test
```

For local work without SQL Server, set `DB_CONNECTION=sqlite` in `.env`.

## Dropdown values and territory

Add the dropdown values from the spec (safe to run on every deploy; it never changes values Admin edited):

```bash
php artisan crm:seed-lookups
```

Load Sales Ops' territory list: a CSV with the columns `region, cluster, pin, city`, one row per PIN code or city. The first run only checks the file; `--apply` saves it.

```bash
php artisan crm:import-territory territory.csv
```

```bash
php artisan crm:import-territory territory.csv --apply
```

## First users

Until the Admin screens exist, create users on the server. Create the reporting line from the top: the NSM, then the RMs, then their Sales Execs.

```bash
php artisan crm:create-user nsm@healthwareindia.com "Rajiv Menon" NSM
```

```bash
php artisan crm:create-user meera.nair@healthwareindia.com "Meera Nair" RM --manager=nsm@healthwareindia.com
```

```bash
php artisan crm:create-user anand.rao@healthwareindia.com "Anand Rao" EXEC --manager=meera.nair@healthwareindia.com --slp=12
```

Each command prints a temporary password once. At first sign-in the user sets up an authenticator app (Google or Microsoft Authenticator); after that, every sign-in asks for its 6-digit code.

Then set what each person covers: regions for an RM, clusters for a Sales Exec or Clinical Apps engineer.

```bash
php artisan crm:assign-territory meera.nair@healthwareindia.com --region=South
```

```bash
php artisan crm:assign-territory anand.rao@healthwareindia.com --cluster=Hyderabad --cluster=Secunderabad
```
