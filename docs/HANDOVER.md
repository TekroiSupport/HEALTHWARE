# Healthware CRM: handover for go-live

For HWPL's leadership and IT, and for whoever installs and runs the CRM. It says what is built, what HWPL still has to decide or provide, how to install it, how to prove it before go-live, and how to run it day to day. The full design is in `docs/SPEC.md`; the step-by-step install commands are in `README.md` ("Deploying").

## 1. Where things stand

Every module in the spec is built, reviewed and merged into `main`: phases 1 to 9 of `docs/SPEC.md` section 22 and the extra modules from the accepted prototype (section 23). A pre-go-live review of the whole application (data scope, permissions, SAP rules, security, privacy) was completed and its fixes merged. There are about 650 automated tests, run on every change.

Nothing is installed on a server yet. The CRM has been run only on test data.

## 2. What is built

| Area | What people do | Who |
|---|---|---|
| Sign-in | password, then a 6-digit code by SMS; dealers sign in by mobile and code | everyone |
| Leads and events | capture (also offline on the phone), duplicate check, routing by territory, assignment, cold calls, closure | Sales, RM, Marketing |
| Accounts, doctors, Universe | hospital and doctor profiles, consent ledger, Account 360 with SAP financials and a summary, bought lists, fit scores, merging duplicates | Sales, Support, NSM |
| Opportunities | stages A–F and robotic C1–C5 with gates, forecast, win / loss | Sales, RM, NSM |
| Quotations | versions, discount bands and MSP approval (web and phone), print, posting to SAP | Sales, RM, NSM, Support |
| Orders | sales order from a Proforma Invoice, customer creation with Finance approval, credit hold | Sales, Finance |
| Demos | units, booking rules, approval, PCPNDT papers, dispatch and return, feedback | Sales, Clinical Apps, Demo Approver, Warehouse |
| Dealers | dealer portal: price list, orders and end-user POs, secondary sales, leads to Healthware, service requests, serial traceability | dealers, RM, NSM |
| Activities and visits | calendar, reminders, week plans with approval, check-in by GPS or site QR, travel | Sales, Clinical Apps |
| Field app | phone layout installable on the home screen; works without signal and syncs | Sales, Clinical Apps |
| Tenders, Toumai | tender go / no-go, compliance, EMD, result; robotic programme steps | Sales, RM, NSM |
| Targets and reports | targets, reports R01–R27 (R25 waits for D13) and three dashboards, Excel, scheduled report push | all, by role |
| Library | brochures and documents, shared with doctors by link (with consent) | all |
| Clinical desk | trainings, skills, post-installation visits, utilisation from SAP's installed base | Clinical Apps |
| Messaging | email and WhatsApp with consent and approved templates, a log of every message, notification copies | all |
| Follow-ups, digest, Ask TEKAI | nightly follow-up drafts, the morning digest, set questions answered from the person's records | Sales |
| Admin | users and territory, discount bands, approval matrix, product catalog, picklists, settings, messages, audit log | Admin |
| SAP | reads live and read-only; writes only through a queue to Service Layer, each document checked against SAP each night | system |

## 3. What HWPL must decide or provide

Each decision has a default the CRM follows until HWPL decides (spec section 18). These matter for go-live:

| # | Decision | Until decided | Blocks go-live? | Owner |
|---|---|---|---|---|
| D19 | SMS provider for sign-in codes, with DLT sender ID and template | nobody can sign in on the production server (on purpose: codes are never written to the log there) | **Yes** | HWPL IT |
| D22 | A numbering series in SAP for new lead customers ("L" codes) | a new customer cannot be created in SAP from the CRM | **Yes**, for new customers | HWPL IT / SAP consultant |
| D23 | Fill the MSP price lists in SAP | items without MSP cannot be checked against it | **Yes**, for quotations below MSP | Sales Support |
| D6 | Discount bands for principals other than Richard Wolf | quotations for those principals cannot be issued | **Yes**, per principal | Sales Support / product heads |
| D2 | Region and cluster list with PIN codes | leads cannot be routed | **Yes** | Sales Ops |
| D14 | WhatsApp Business account | WhatsApp messages are not sent (staff can still send from their own phone with consent) | No | HWPL IT |
| D26 | Who approves a dealer order | the dealer's RM; the NSM below MSP | No (confirm) | NSM |
| D28 | AI drafts and summaries (sends names and record facts to Anthropic, outside India) | off: standard drafts and summaries | No | Leadership / IT |
| D29 | Keeping and erasing personal data (DPDP Act 2023) | everything is kept; no erasure on request yet | No, but needed soon | Leadership / Legal |
| D13 | Incentive policy | report R25 is not available | No | HR / Finance |
| D16, D18, D20, D21 | Lead profile fields, demo reports, cold-call and closure reasons, call outcomes | the proposed lists in the spec | No (confirm) | Sales, Clinical Apps |

## 4. SAP setup, by HWPL's SAP consultant

On the test company first, then on `HWPL_Live` (spec section 19, `sap-setup/manifest.json`):

1. The user-defined fields and table in the manifest (on business partners, items, quotations, orders, transfers, equipment cards), created in SAP by the consultant from `sap-setup/manifest.json`. `php artisan sap:preflight` checks them, read-only.
2. In `SBO_SP_TransactionNotification`: reject a second quotation, order, transfer, business partner or equipment card with the same `U_CRMUUID`; reject order lines below the item's MSP without an approval id.
3. The lead numbering series [D22] and the MSP price lists filled [D23].
4. A demo warehouse per region.
5. A read-only SQL login for the CRM, and a Service Layer user allowed to create the documents in spec section 6.

## 5. Installing

`README.md` → "Deploying" has every command. In short:

- **Server**: PHP 8.3 with the SQL Server drivers (`sqlsrv`, `pdo_sqlsrv`, ODBC Driver 18) and the other listed extensions; Node 22 and Composer for the build; a SQL Server database for the CRM; HTTPS in front (the spec assumes a tunnel on the same server).
- **Settings** (`.env`, from `.env.example`): production mode with debug off and an `https://` address; the CRM database; SAP SQL (read-only) and Service Layer; mail (SMTP); SMS [D19]; later WhatsApp [D14] and AI [D28].
- **Two services** that start at boot: the queue worker (`queue:work --timeout=170 --tries=1`) and the scheduler (`schedule:work`).
- **First data**: territory list, SAP copies (items, partners, sales employees), GST rates, the first Admin user; then on the Admin screen: users, discount bands, settings, picklists, fit rules.
- **Backups**: the CRM database and `storage/app/private` (uploaded PAN/GST copies, POs, installation reports, PCPNDT papers, Library files), daily.
- **Every later update**: `composer install`, build, `migrate`, `crm:seed-lookups`, `sap:preflight`, `optimize`, `queue:restart`.

An automatic deploy on each merge is designed (spec section 20) but not built: it needs the server's details and HWPL IT's go-ahead.

## 6. Proving it before go-live

The spec's gates (section 21):

- **Gate 1, before user testing**: all tests pass (they do), every SAP posting is made in the test company, and "Not yet posted" works.
- **Gate 2, before go-live**: one full month on the test company with zero unexplained differences between the CRM and SAP for quotations, orders and revenue. The nightly check (Not yet posted → "Checked against SAP") shows each night's result; revenue in the CRM is read from SAP, so it matches by construction.

Suggested user test: a few people per role (Sales Exec, RM, NSM, Sales Support, Finance, Clinical Apps, Demo Approver, a dealer) work their real week on the test company for two to four weeks, including the phone app with poor signal.

## 7. Running it day to day

**What runs on its own** (times in India time):

| When | What |
|---|---|
| every minute | activity reminders |
| every 5 minutes | SAP customer copy; postings left behind are started again |
| every 15 minutes | SAP item copy |
| hourly | escalations; SAP sales employees |
| 02:20 | Universe fit scores |
| 02:40 | the CRM's postings checked against SAP |
| 03:10 | follow-up drafts |
| 07:10 | scheduled report push |
| 07:30 | daily digest |
| 08:05 | tender reminders |
| 1st of the month, 00:15 | forecast snapshot |

**Where to look when something is wrong**

- **Not yet posted**: postings waiting for SAP or failed, with SAP's own message; Admin and Sales Support post again after the data is fixed. "Checked against SAP" lists the nightly differences.
- **Admin → Audit log**: every Admin change, merge and template approval.
- **Admin → Messages**: every email and WhatsApp message with its delivery status.
- **The server log** (`storage/logs`): technical errors, for IT.
- Admin and Sales Support are told in the app when the nightly check finds differences or cannot read SAP.

## 8. Not built yet

- The automatic deploy and the `/health` page with SAP and queue checks (spec section 20).
- Report R25, incentives [D13].
- A command that creates the SAP fields (`sap:setup` in the spec): the consultant creates them from the manifest instead.
- Erasing a doctor's personal data on request [D29].
- "→ Campaign" and "→ Lead batch" from a Universe segment.
- The second company, Theracis [D15]: the company switch and company on every record are built; it goes live once its SAP company and masters are given.
