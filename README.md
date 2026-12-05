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

Built: phases 1 to 8 of `docs/SPEC.md` section 22 (selling, quotations, forecast and targets, demos, orders and dealers, robotic, reports and dashboards, the field app), Universe, Library, Tenders, Admin, the Clinical Apps desk, messaging (email and WhatsApp), follow-up drafts, the daily digest, nightly reconciliation with SAP, the Account 360 summary and Ask TEKAI (Phase 9). Still to come: the automatic deploy.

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

## Deploying

Nothing runs on a server when a pull request is merged: there is no deploy pipeline yet (planned in `docs/SPEC.md` section 20). Until there is, whoever deploys runs the steps below. Every step can be run again safely.

### Every deploy

After the new code is on the server:

```bash
composer install --no-dev --optimize-autoloader
```

```bash
npm ci && npm run build
```

```bash
php artisan migrate --force
```

```bash
php artisan crm:seed-lookups
```

```bash
php artisan sap:preflight
```

```bash
php artisan optimize
```

```bash
php artisan queue:restart
```

`composer install` and the build bring in new packages and screens. `migrate` applies every database change since the last deploy, in order, so a first deploy after many merged pull requests needs nothing more. `crm:seed-lookups` adds new dropdown values and never changes values Admin edited. `optimize` caches the settings and routes; after any change to `.env`, run it again.

### Once, on the first deploy

Before anything else, the server needs:

- PHP 8.3 with the extensions `pdo_sqlsrv` and `sqlsrv` (and Microsoft ODBC Driver 18 for SQL Server), `mbstring`, `openssl`, `curl`, `fileinfo`, `zip`, `intl`, `bcmath`; `upload_max_filesize` and `post_max_size` at least `CRM_LIBRARY_MAX_MB`;
- Node 22 for the build; Composer;
- `storage/` and `bootstrap/cache` writable by the web server and the services;
- a daily backup of the CRM database and of `storage/app/private` (PAN and GST copies, purchase orders, installation reports, PCPNDT papers, Library files).

1. `.env` from `.env.example`, then `php artisan key:generate`. For production, in particular:
   - `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning`, `APP_URL=https://<crm address>`, `SESSION_SECURE_COOKIE=true`, `INERTIA_DEVTOOLS_ENABLED=false`;
   - the CRM database, SAP (SQL read and Service Layer);
   - mail: `MAIL_MAILER=smtp` and the server's details (the `log` mailer does not send: messages fail and say so);
   - SMS for sign-in codes [D19]: with `SMS_DRIVER=log` nobody can sign in in production, on purpose, since codes in the log would let anyone who reads it sign in. Only for a trial before any real user, `SMS_LOG_IN_PRODUCTION=true`;
   - WhatsApp [D14] and AI [D28] as in steps 7 and 8.
2. Two services that restart on failure and at boot (a Windows service or systemd unit):
   - `php artisan queue:work --timeout=170 --tries=1`: posts to SAP and sends messages. `DB_QUEUE_RETRY_AFTER=200` must stay above the timeout;
   - `php artisan schedule:work` (or `php artisan schedule:run` every minute from Task Scheduler or cron): SAP syncs, reminders, escalations, the forecast freeze, report push, fit scores, tender reminders, follow-up drafts, the daily digest, the nightly check against SAP and the queue sweep (postings left behind by a stopped worker are posted again).
3. Territory: `php artisan crm:import-territory territory.csv --apply` (below).
4. SAP copies: `php artisan crm:sync-items --full`, `php artisan crm:sync-partners --full`, `php artisan crm:sync-sales-employees`, then `php artisan crm:seed-gst-rates --apply`.
5. The first Admin user, with `crm:create-user` (below). Everyone else is created by Admin on the Admin screen.
6. On the Admin screen:
   - discount bands for each principal (Discount bands / MSP);
   - settings;
   - picklists.

   In Universe: Fit rules → "Start from the suggested rule" for each principal.
7. WhatsApp, once HWPL's WhatsApp Business account is ready [D14]:
   - set `WHATSAPP_DRIVER=cloud` and the account's values in `.env`;
   - point the account's webhook at `https://<crm address>/webhooks/whatsapp`, with the same verify token, subscribed to message statuses;
   - have each template approved in WhatsApp Business (the staff notification is `crm_staff_notification`), then approve it in Admin → Messages and use "Send me a test".
8. AI drafts, only once HWPL agrees [D28]: `AI_DRIVER=anthropic` and `ANTHROPIC_API_KEY` in `.env`. Without them, follow-ups use standard drafts. For follow-ups sent from Healthware's own number or address, approve the "Follow-up" templates in Admin → Messages (WhatsApp: `crm_follow_up`, approved in WhatsApp Business first).
9. Optional data loads: demo units (`crm:import-demo-units`) and bought hospital lists (`crm:import-universe`), each first without `--apply` to check the file.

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

## Items (until SAP is connected)

Quotations price items from the CRM's copy of SAP items (MRP, MSP, cost). Until the SAP sync fills it, load a CSV with the columns `item_code, name, part_number, principal, product, mrp, msp, cost, ultrasound`. `database/sample/items.csv` has made-up prices for testing only.

```bash
php artisan crm:import-items items.csv --apply
```

Discount bands are set by Admin (Admin → Discount bands / MSP). The command does the same, for scripts. Example: up to 12% the Sales Exec, up to 25% the RM, above that Sales Support.

```bash
php artisan crm:set-discount-bands EMS --band=12:none --band=25:RM --band=:SUPPORT
```

## First users

Create the first Admin on the server; after that Admin creates users on the Admin screen (Users & territory). The commands below do the same, for scripts. Create the reporting line from the top: the NSM, then the RMs, then their Sales Execs.

```bash
php artisan crm:create-user it.admin@example.com "IT Admin" ADMIN 9000000000
```

```bash
php artisan crm:create-user nsm@example.com "Rajiv Menon" NSM 9000000001
```

```bash
php artisan crm:create-user meera.nair@example.com "Meera Nair" RM 9000000002 --manager=nsm@example.com
```

```bash
php artisan crm:create-user anand.rao@example.com "Anand Rao" EXEC 9000000003 --manager=meera.nair@example.com --slp=12
```

The last argument is the user's mobile. Each command prints a temporary password once. Every sign-in asks for the password, then a 6-digit code sent by SMS to that mobile.

No SMS provider is set up yet (`SMS_DRIVER=log`): the code is written to `storage/logs/laravel.log` instead of being sent. That is for testing only; production needs a provider with DLT registration.

Then set what each person covers: regions for an RM, clusters for a Sales Exec or Clinical Apps engineer.

```bash
php artisan crm:assign-territory meera.nair@example.com --region=South
```

```bash
php artisan crm:assign-territory anand.rao@example.com --cluster=Hyderabad --cluster=Secunderabad
```
