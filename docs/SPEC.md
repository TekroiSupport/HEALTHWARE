# Healthware CRM — Build Specification (v1, 2 Dec 2026)

CRM front end for Healthware Pvt Ltd (HWPL) on SAP Business One (MS SQL Server, company `HWPL_Live`).
Audience: TEKROI developers and Claude Code sessions working in parallel. Every module builds against this one file.

**Sources:**
1. **The clickable prototype, accepted by HWPL** (github.com/sivapolu/hwpl-crm-prototype, commit `17e87cc`): `web.html` (desktop) and `mobile.html` (field app). It is the agreed design for **screens, navigation, wording and scope**. Build what it shows. Its data is sample data.
2. `docs/source/Requirements_of_CRM_v3.docx`: HWPL's requirements, revised v3 (a Markdown copy is next to it). It governs **business rules** behind the screens.
3. `docs/source/HWPL_CRM_Workflow_Explorer_v3.html`: the workflow spec built from those requirements: steps, gates, approvals, status models, data ownership and report list.

Where the prototype shows less than the requirements, or differently, section 24 says what to build. If this file and a source disagree anywhere else, raise it in the pull request rather than choosing silently. Items marked **[decision]** follow the default in section 18 until HWPL decides otherwise.

---

## 1. Ground rules

1. **Reads are SQL, writes are Service Layer.** The app never writes to SAP tables. All SAP reads are `SELECT ... WITH (NOLOCK)` through a read-only login.
2. **Every SAP write goes through one queue** (section 6). No screen or controller calls Service Layer.
3. **SAP stays the system of record** for business partners, items, prices, MSP, cost, stock, orders, deliveries, serials, invoices, receipts and installed base. The CRM owns leads, opportunities, quotation versions before issue, activities, events, demos, targets and forecasts (section 5).
4. **Nothing is added inside `HWPL_Live`** except UDFs, UDTs and UDOs listed in `sap-setup/manifest.json` and the duplicate check in `SBO_SP_TransactionNotification`.
5. **Data scope is enforced in the API**, never only in the UI (section 3.2).
6. **Business rules are pure functions** in `app/Domain/` with unit tests for every branch: discount bands, MSP routing, forecast month, demo availability, stage gates, status transitions, duplicate matching and data scope.
7. **No AI model in a decision path.** AI features draft text (follow-up messages, summaries) for a person to approve. They never approve, price, route or post anything.
8. **Data capture uses controlled lists.** Every field the requirements list as standardised is a dropdown backed by the lookup master (section 4.4). Free text only in Remarks.

## 2. Architecture

```
Browser: web app (desktop)   ┐
Browser: field app (PWA)     ┴─>  Laravel API  ─>  CRM_APP database (SQL Server, same instance or beside it)
                                               ─>  HWPL_Live, read-only SQL (dashboards: read replica when available)
                                  Queue worker ─>  Service Layer (https://<server>:50000/b1s/v1)
                                  Scheduler    ─>  SAP cache sync, reminders, inactivity scan, forecast freeze, reconciliation
                                  Notifier     ─>  email (SMTP), WhatsApp Business API, in-app / push
```

- Stack: **Laravel 13, PHP 8.3, Inertia + Vue 3, SQL Server** (`pdo_sqlsrv`).
- The field app is the same codebase served as a PWA with phone layouts (360 px and 390 px wide). It must work with poor signal: queue visit logs, leads and activities locally and sync when back online (section 14).
- Publish over HTTPS through a Cloudflare tunnel. Never expose 1433 or 50000.
- Service Layer: pool of 4 logged-in sessions, reuse `B1SESSION` + `ROUTEID`, re-login on 401 and retry once. Never log in per request.
- Dashboards read a read-only replica of `HWPL_Live` when one exists, so heavy reports never slow SAP. Until then, they read `HWPL_Live` with `NOLOCK` and a 30-second query timeout.

### 2.1 SAP cache in CRM_APP (refreshed by the scheduler)

| Table | Source | Columns | Refresh |
|---|---|---|---|
| `sap_items` | OITM, ITM1, OITB | ItemCode, ItemName, part number (`SuppCatNum`), principal (item group or `U_PRINCIPAL`), model, MRP price list ("GI Equipment MRP"), MSP from the principal's MSP price list [decision D23], GST rate (CRM, seeded from SAP history [decision D24]), is ultrasound (`U_ISULTRASOUND`), serial managed, active | every 15 min by UpdateDate/UpdateTS |
| `sap_related_items` | UDT `@HW_RELITEM` + sales BOM (OITT/ITT1) | main ItemCode, related ItemCode, relation type (accessory, consumable, compatible), sort | every 15 min |
| `sap_bps` | OCRD (types C and L) with the default bill-to address (CRD1) | CardCode, CardName, CardType, GSTIN, phones, email, city, state, PIN, group, sales employee (`U_REGION`, `U_CLUSTER` once they exist) (`crm:sync-partners`) | every 5 min |
| `sap_sales_employees` | OSLP | SlpCode, SlpName, active (`crm:sync-sales-employees`) | hourly |

Never cached: stock (`OITW`), item cost, receivables, open orders, invoices. Read them live.

How items are found and priced (checked in HWPL's SAP, December 2026; `crm:sync-items`, every 15 minutes):
- a principal's items are those of its SAP **manufacturer** (OMRC): Richard Wolf 15, BK 3, DAMS (Dornier) 5, EMS 2, Wellead 28, Microport 33, set per principal;
- **MRP** is price list "GI Equipment MRP"; an item without MRP there cannot be quoted and is kept inactive;
- **MSP** is price list "<prefix> <Equipment | Spares | Accessories | Consumables> MSP", the category from the item group name (accessories first, so "RW-Accessories&Spares" is accessories). A price is taken only when above 0; until then the MSP from the item file stays [D23];
- **ultrasound** (PCPNDT, demo lead time) is equipment in an "Ultrasound" item group until `U_ISULTRASOUND` exists;
- GST rate and product category are the CRM's and never overwritten.

`sap:preflight` checks, read-only, everything the CRM reads and posts: company GST state, manifest fields and tables, MRP and MSP price lists, GST tax codes, the lead series, warehouses, demo return partners and state codes. It fails when a posting would be refused.

## 3. Users, roles and data scope

### 3.1 Roles

| Code | Role | Main work |
|---|---|---|
| `EXEC` | Sales Exec | leads, accounts, opportunities, quotations, demos, activities, own reports |
| `RM` | Regional Manager | assigns leads, approves discounts and MSP deviations, sets targets, team reports |
| `NSM` | National Sales Manager | final MSP/discount approval with GM, targets, national reports |
| `SUPPORT` | Sales Support | discount approvals above the top band, sales orders from PIs, failed postings |
| `MKT` | Marketing | events, lead capture and bulk upload |
| `DEMOAPP` | Demo Approver | approves demo bookings, allocates the Clinical Apps Engineer, edits demo BOM |
| `CAE` | Clinical Apps Engineer | demos, training, feedback reports |
| `WH` | Logistics & Warehouse | demo dispatch and returns, delivery serials, installation |
| `REG` | Regulatory (PCPNDT) | PCPNDT clearance for ultrasound movement |
| `FIN` | Finance | customer BP approval, credit holds, month-end lock, travel expense source |
| `PURCH` | Purchase | principal order forecast |
| `DEALER` | Dealer (external) | dealer orders, end-user POs, secondary sales, leads to Healthware, service requests |
| `ADMIN` | CRM Admin | users, masters, settings, re-post failed records. **No sales transactions.** |

A user has one primary role and may hold extra approver roles (for example an RM who is also `DEMOAPP`). Approver roles add permissions; they never widen data scope.

### 3.2 Data scope (enforced in the API)

| Level | Who | Sees |
|---|---|---|
| Own (I) | `EXEC`, `CAE` | records they own, plus accounts in their assigned clusters |
| Team (T) | `RM` | everything owned by their reporting line, in their regions |
| National (N) | `NSM`, `SUPPORT`, `FIN`, `PURCH`, `ADMIN` | everything; reports drill NSM → RM → Exec → transaction |
| Dealer | `DEALER` | only their own BP's orders, POs, serials, leads and service requests |

- The reporting hierarchy (Exec → RM → NSM) lives in CRM_APP and maps each user to an `OSLP` sales employee.
- Scope comes from the logged-in user. Any owner, region or cluster sent by the browser is a filter **inside** the user's scope, never a widening of it.
- **GM and item cost are visible to NSM only** [decision D5]. They are removed from API responses for every other role, not just hidden in the UI.
- **MSP is visible on screen to eligible roles only** [decision D3]. Printed quotations show MRP and net price, never MSP.
- Tests: one test per scoped read asserting another team's record returns 404; one test per GM/cost field asserting it is absent for non-NSM roles.

### 3.3 Region and Cluster

Every lead, account and BP carries **both a Region and a Cluster** (v3 requirement). They drive lead routing, data scope and every report filter.

- Masters: `regions`, `clusters` (belongs to a region), `pin_cluster_map` (PIN code or city → cluster) [decision D2].
- Region and Cluster are copied to the SAP BP as `U_REGION` and `U_CLUSTER`.
- Changing Region or Cluster on an existing account needs RM approval, because it moves the account between teams in every report.

### 3.4 Sign-in

- Staff: email + password, then a 6-digit code sent by SMS to the registered mobile (decided 3 Dec 2026, replacing the authenticator app). The code is valid for 5 minutes and works once; 5 wrong entries need a new code; a new code can be sent after 30 seconds, at most 5 an hour; only a hash of the code is stored. Session timeout 12 hours on web, 30 days on a registered phone with app lock.
- SMS goes through a pluggable provider (`SMS_DRIVER`). Until HWPL chooses one [decision D19], codes are written to the server log, which must not be used in production.
- Dealers: separate sign-in, OTP to the registered mobile.
  As built: `/dealer/login` takes the registered mobile and sends the same 6-digit code, with the staff code rules. Staff sign-in refuses dealer users and dealer sign-in refuses staff. A dealer user is created with `crm:create-user … DEALER … --dealer=<SAP dealer code> --manager=<RM>`. It reports to the Healthware RM who looks after the dealer, and that RM approves its orders.
- `ADMIN` is blocked (HTTP 403, before validation) on every endpoint that creates or changes a sales record: lead, account, opportunity, quotation, approval decision, demo, activity, order. Admin may change masters and settings, and re-post failed queue jobs.

## 4. Masters

### 4.1 From SAP (read-only in the CRM)

Items, sales BOMs, price lists (MRP), MSP, item cost, BPs, sales employees, warehouses, stock, equipment cards (`OINS`).

### 4.2 Owned by the CRM (edited by Admin, audited)

| Master | Notes |
|---|---|
| Principals | name, SAP item group link, discount policy (4.3), T&C text for quotation print |
| Regions, Clusters, PIN map | section 3.3 |
| Users and hierarchy | role, extra approver roles, manager, regions/clusters, OSLP code, active |
| Approval matrix | section 9.4 |
| Incentive rules | per HWPL policy [decision D13] |
| Demo units | serial number, item, demo warehouse, ultrasound flag, status, current location |
| Feedback form | questions for demo feedback [decision D11] |
| Lookup lists | 4.4 |

### 4.3 Principal discount policy

Each principal has an ordered list of bands: upper limit % and the approver role for that band. Example (Richard Wolf):

| Discount on a line | Approver |
|---|---|
| up to 15% | none, the Sales Exec applies it |
| above 15% up to 30% | `RM` (Sales Manager) |
| above 30% | `SUPPORT` |

A principal with no bands configured **cannot issue** a discounted quotation: the screen says so and names Sales Support as the owner [decision D6].

### 4.4 Lookup lists (dropdowns)

One table `lookups (list, code, label, sort, active)`. Lists needed by v1:

`lead_source`, `product_category`, `specialty`, `lead_status`, `qualification_status`, `cold_call_reason`, `call_outcome`, `next_action`, `communication_type`, `closure_reason`, `account_classification` (Individual, Corporate, Government, Trust, Medical College), `loss_reason` (Lost to Competitor, Budget Constraint, Requirement Cancelled, Customer Deferred Purchase, Technical Requirement Not Met, Pricing Issue, Product Unavailability, Procurement Decision, Other), `competitor`, `robotic_competitor` (Medbot, DV, CMR, SSI, Edge, Kangduo), `city_type` (T1, T2, T3), `doi_curve` [decision D10], `rating_lmh` (Low, Medium, High), `forecast_status` (Expected, Likely, Not expected, Deferred, Cancelled), `activity_type` (Appointment, Call, Meeting, Follow-up, Demo, Site visit, Other), `event_type`, `equipment_status`, `quote_category`.

Codes are stable and used in code and reports; labels can be renamed by Admin. "Other" in any list makes Remarks mandatory.

## 5. Data ownership

| Data | Master | SAP object | Sync |
|---|---|---|---|
| Lead (before first quotation) | CRM | none | not synced |
| Region and Cluster | CRM | OCRD `U_REGION`, `U_CLUSTER` | CRM → SAP |
| Lead BP for quotation | SAP | OCRD type L | CRM → SAP on first quotation |
| Customer and dealer BP | SAP | OCRD type C | Finance approves (section 8.2) |
| Contacts and doctors | CRM | OCPR | CRM → SAP for contacts on a BP |
| Items, BOM, price lists, MRP | SAP | OITM, OITT, ITM1 | SAP → CRM, 15 min |
| MSP | SAP | the principal's MSP price lists in ITM1 (e.g. "BK Equipment MSP"), filled by HWPL [D23] | SAP → CRM |
| Item cost for GM | SAP | OITM / OITW cost | read live, NSM only |
| Opportunities, incl. robotic | CRM | CRM id on OQUT, ORDR | link only |
| Quotation versions and categories | CRM | OQUT (issued versions only) | CRM → SAP on issue |
| Sales order | SAP | ORDR copied from OQUT | CRM → SAP |
| Delivery, serials, invoices, credit notes | SAP | ODLN, OSRN, OINV, ORIN | SAP → CRM |
| Receivables, advances | SAP | OINV, ORCT, ODPI | SAP → CRM |
| Installed base | SAP | OINS | both ways (installation report) |
| Demo booking and feedback | CRM | demo inventory transfers in OWTR (demo warehouse ↔ DEMO-CUS) | CRM → SAP on dispatch and return |
| Targets, incentives, forecasts | CRM | none | actuals read from SAP |
| Reporting hierarchy | CRM | OSLP mapping | CRM |

## 6. Posting queue (every SAP write)

Table `crm_queue`: `id, uuid, user_id, doc_type, operation (create|update), record_type, record_id, record_version, payload, depends_on, status (pending|posting|posted|failed), attempts, next_attempt_at, sap_key (DocEntry, or CardCode for a business partner), sap_docnum, error, created_at, posted_at`.

- The screen saves to CRM_APP and inserts a queue job in the same transaction, then returns. The user keeps working.
- **Idempotency key** = record id + version, stored on the SAP document as `U_CRMUUID`. Before posting, the worker checks by SQL whether that UUID already exists in the target table. `SBO_SP_TransactionNotification` rejects a second document with the same `U_CRMUUID`.
- Retries: 3 attempts with back-off on network, 5xx and session errors. A business error (4xx with an SAP message) goes straight to `failed` with SAP's `message.value` stored verbatim.
- Jobs for the same record are serialised. A job with `depends_on` waits for its parent and substitutes the parent's DocEntry (for example a quotation waits for its lead BP).
- **A record with a failed job cannot move stage** until the job posts. The owner fixes the data; Admin or Support re-posts.
- **Not yet posted / Failed** screen for owners, Support and Admin. Mandatory for go-live.
- After a successful post the app re-reads the document by SQL to show DocNum and totals exactly as SAP stored them.

Documents the CRM posts: BP (create lead BP, update Region/Cluster/contacts, convert L → C), Sales Quotation (OQUT), Sales Order (ORDR, from the quotation), demo dispatch and demo return (inventory transfers OWTR between the unit's demo warehouse and the customer-place demo warehouse, as HWPL moves demo units today), equipment card update (OINS) with installation details, and activity attachments where a document must sit in SAP. One payload mapper per document in `app/Sap/Payloads/`, each with a snapshot test.

Robustness (pre-go-live review): any error while checking SAP or posting is an attempt like any other, never a job left "posting"; a job given back while it waited is started again if what it waited for posted meanwhile; `crm:queue-sweep` (every five minutes) gives back jobs "posting" for more than 15 minutes (a stopped worker) and starts pending jobs nothing is posting; the worker's timeout (170 s) is above the longest posting. The U_CRMUUID check before each create keeps all of this from making a second document.

As built (nightly reconciliation, Phase 9d): `crm:reconcile` runs at 02:40 and keeps each run and what it found (Not yet posted → "Checked against SAP"):

- **Every posting of the last `CRM_RECONCILE_DAYS` (35)** is looked up in SAP by its `U_CRMUUID`. It must be found, under the number the queue recorded, not cancelled. A quotation's or sales order's lines must total the CRM's net (before GST) within ₹1: the quotation version's net, the Proforma Invoice's for a sales order from it, the lines' for a dealer order.
- **The queue**: failed postings, and postings waiting more than `CRM_RECONCILE_STUCK_MINUTES` (60).
- **Strangers**: SAP documents of those weeks carrying a CRM id the CRM's queue does not hold.
- **Revenue** is not compared: the CRM reads every revenue figure from SAP's invoices and credit notes (section 16).
- **Who sees it**: everyone with Not yet posted sees the differences on their own scope's postings; national roles see all, and the strangers. Admin and Sales Support are told in the app when a run finds differences or cannot read SAP.
- **When it cannot run**: a missing `U_CRMUUID` field says to run `sap:preflight`. Any other failure to read SAP says so on screen, without server details (they go to the log), and only the queue's findings are kept.

## 7. Selling flow

`Marketing event / lead source → Lead capture → Region allocation → RM assigns → Sales Exec → Hospital and doctor profiling → Qualification → Opportunity → Activities / Demo / Quotations → Win / Loss → Order in SAP → Invoice and reconciliation`

### 7.1 Lead and cold call

Statuses: `New → Assigned → Contacted → Profiled → Qualified | Cold Call → Converted | Closed`. Cold Call → Contacted to re-engage. Closed → Assigned to reopen (RM only).

1. **Capture.** Mandatory: name, mobile or email, city, lead source, product interest, Region, Cluster. Optional: event, organisation, specialty, remarks.
2. **Duplicate check before save**, on normalised mobile, email, GSTIN, and hospital name + city, across CRM leads, CRM accounts and SAP BPs. A match shows the existing record; saving anyway needs a reason.
3. **Assignment.** RM assigns to a Sales Exec. The Exec is notified in the app, by email and on WhatsApp. An assignment unread for 24 h escalates to the RM. Every assignment is logged: date, RM, Exec, reason, current owner.
4. **Initial call.** Activity with date, time, contact person, communication type and outcome (all dropdowns) and next action, with a pop-up reminder.
5. **Profiling.** Organisation, contact details, specialty/department, product category, source, location, basic profile, current requirement.
6. **Qualification.** Qualified → convert to opportunity (7.3). Not qualified → Cold Call with a mandatory reason, remarks if Other, and either a follow-up date or a closure reason.
7. **Follow-up.** Follow-up date in the future; the lead is reassessed at the next interaction and can be re-qualified.
8. **Closure** with a closure reason. All activities stay for reporting.

The lead source and event are kept on the lead and copied to the opportunity, so conversion can be reported by source at every stage.

### 7.2 Marketing events and lead routing

- Event: name, type, date(s), location, organiser, products featured, cost. An event must exist before leads can be tagged to it. Events show on the events calendar.
- Lead capture at the stall (field app) or bulk upload after the event. Bulk upload validates every row, runs the duplicate check, and returns rejected rows with reasons.
- Region and Cluster are set from PIN code or city using `pin_cluster_map`. Unresolved rows go to a Sales Ops queue.
- RM assigns; reassignment in the same region needs a reason; reassignment to another region needs both RMs to approve.
- Event report: leads assigned, qualified, opportunities, quotations, orders won and lost, value, cost per lead and per order.
- As built: Marketing, RMs, the NSM and Sales Support manage events; everyone sees them. In a bulk upload a person already known (same mobile or email among CRM leads, doctors and SAP customers and leads, or earlier in the same file) is rejected with the reason; a hospital that clearly matches one account in the same city is linked to it; the file's lead source is chosen once, defaulting to the event's type. The Sales Ops queue (leads in no cluster) is worked by Sales Support, Marketing and the NSM. A cross-region transfer is asked by the RM of the lead's region and approved by the receiving RM, who assigns it to one of their Sales Execs; the NSM assigns anywhere directly.

### 7.3 Opportunity, stages A to F

Each opportunity holds: account, contact(s), principal, channel (direct or dealer), lead source, event, expected value, expected close date, probability, and **BOM lines with quantity**. The BOM changes until the order is final; every change is versioned for the BOM tracker report.

| Stage | Meaning | Gate to enter |
|---|---|---|
| A Prospect | requirement identified | account linked, Region and Cluster set, contact linked, principal, BOM lines with quantity, expected value and close date |
| B Demo | demo requested or done (may be skipped) | approved demo booking linked |
| C Quotation / budget evaluation | quotations being issued | at least one Budgetary or Discounted quotation |
| D Negotiation | moved to procurement | approved, unexpired Discounted quote or PI; item forecast status filled on every line |
| F Order | customer PO received | customer PO uploaded; dealer and end user set for dealer sales; SAP sales order number returned |
| E Lost / Cancelled | no longer active | loss reason; competitor if lost to one; remarks if Other |

- Any open stage can move to E. Reopening E or F needs RM approval with a reason.
- Gates are one pure function `StageGate::check(opportunity, targetStage): list of missing items`. The screen shows the missing items; the API refuses the move with the same list.

### 7.4 Robotic system opportunity, stages C1 to C5

Used for robotic surgery systems (for example MicroPort Toumai). Same opportunity record with `pipeline = robotic`.

| Stage | Gate to enter |
|---|---|
| C1 Lead | product/system, account and HCP, country, city, city type, hotspot, Region, Cluster, leader, account type |
| C2 Prospect | surgeon discussion or presentation logged; user, influencer, gatekeeper and decision maker named; competition recorded; risk appetite and financial capability rated |
| C3 Mentally convinced | demo, case video or CoE visit logged; DoI curve set; confirmed by the Sales Exec |
| C4 Stakeholder negotiations | negotiations with surgeon, purchase and finance logged; probability and month of purchase set; discounted quote issued |
| C5 Close | PO uploaded and 10% advance received in SAP |

Robotic fields: product/system, account, HCP, country, city, hotspot (Y/N), city type, Region, Cluster, leader, competition (multi-select), account type, DoI curve, risk appetite, financial capability, stage, probability (default by stage [decision D9], editable), month of purchase, user, influencer, gatekeeper, decision maker (contact lookups), remarks.

As built (Phase 6a; the Toumai programme R1–R5 follows in 6b):

- **Creating**: an opportunity is created as Standard (A) or **Robotic (C1)**; the pipeline is chosen once. A robotic one asks for its C1 fields on the same form (country, city type, hotspot, leader). The city comes from the account, Region and Cluster from its cluster, and the account type from the account's classification. The C1 gate is checked when it is created.
- **Robotic section** on the opportunity: every robotic field, and the milestones the gates need, each logged with a date. These are the surgeon discussion or presentation (with what was discussed), the demo, case video or CoE visit (with which it was), and the negotiations with surgeon, purchase and finance. **Only the Sales Exec who owns the opportunity confirms the surgeon is convinced** (C3).
- **Gates** (pure, `RoboticGate`) are cumulative, and moves go one stage at a time. Any open stage can go to E (lost). Only the RM or NSM reopens a closed robotic deal, to C1–C4.
- **C5** needs the customer PO (recorded as in section 13) and **at least `CRM_ROBOTIC_ADVANCE_PERCENT` (10%) of its value received in SAP since the PI was issued**. HWPL takes advances as on-account incoming payments, and some as down payment invoices, so both count. The receipts read are shown on the opportunity. If SAP cannot be read, C5 waits.
- **Probability**: each stage's default [D9] is set on entering it. An Exec's own figure is kept. The weighted value of a robotic deal uses it.
- **Board**: Opportunities has a "Standard A–F / Robotic C1–C5" switch, as in the prototype.
- **R11** (`/opportunities/robotic-report`, linked from the robotic board): every robotic field per opportunity in the user's scope, counts and value by stage, open and weighted totals, and a CSV download.

### 7.5 Win and loss

- **Win:** order reference, value, items, quantity, principal, customer/dealer, expected invoicing. Requires the SAP sales order number.
- **Loss:** reason from the list, competitor if lost to one, remarks if Other.
- Reports by lead source, reason, competitor, model, Region and Sales Exec.

## 8. Accounts, doctors and BPs

### 8.1 Account profile (hospital)

- Search before create across CRM accounts and SAP BPs on name, city, GSTIN and phone. Create only on no match or with a stated reason.
- Basic: name, full address, city, state, Region, Cluster, phones, emails, website. Address, city, Region and Cluster mandatory.
- Classification: Individual, Corporate, Government, Trust, Medical College.
- Departments: per department, the doctors (name, contact number, number of cases), number of beds, number of OTs and the equipment list. At least one department with a doctor.
- Contacts: decision makers, procurement and administration. **Doctors are a separate master** so one doctor can link to many hospitals.
- Consent per contact and channel (WhatsApp, email) is recorded (DPDP Act 2023). No message goes to a contact without consent for that channel.
- Equipment: own installed base from SAP equipment cards (`OINS`, read-only), competitor equipment entered in the CRM: product, principal/brand, model, part number, own or competitor, installation date, age, quantity, location/department, status, warranty, AMC.
- Procedure profile: OTs, specialties, procedure volumes, key procedures, potential requirements.
- **SAP financials, read-only:** purchase history, previous and open orders, outstanding receivables with ageing, invoicing history. Read live when the Financials tab opens, never stored. An account shows them once it has its SAP code: from its first posted business partner, or linked to an existing SAP customer by Sales Support or Finance (the search before create lists SAP customers and leads too).
- Account 360 shows all of the above plus opportunities, quotations, activities, demos and service history on one screen.
- Account tiering (A/B/C) is **not** in scope (removed in v3).

### 8.2 BP creation in SAP

1. A lead lives only in the CRM.
2. On the first quotation, the CRM creates a **lead-type BP** (OCRD `CardType = L`) with Region and Cluster, so the quotation can post.
3. Before the first order, the Exec raises a **customer creation request**: GSTIN, PAN, billing and shipping addresses, payment terms, documents. GSTIN and PAN are validated by format and checksum.
4. **Finance approves or rejects** with remarks. On approval the queue converts the BP to `CardType = C`.
   As built: the PAN must be the one inside the GSTIN and the GSTIN must be from the billing state; a GST certificate is needed with a GSTIN, a PAN card always. Payment terms are SAP's own list. On approval the queue updates the partner in place (HWPL keeps the L-code, as on its converted leads today): type customer, payment terms, the GSTIN and addresses written over the partner's default bill-to and ship-to, and the PAN in the partner's tax ID row. The account takes the GSTIN, PAN and state.
5. Legal fields change only through Finance. Region/Cluster change needs RM approval.

## 9. Quotation, discount and MSP

### 9.1 Categories and versions

- A quotation belongs to one opportunity and is linked to the principal, customer or dealer, items and BOM.
- Categories in order: **Budgetary Quote → Discounted Quote 1, 2, … → Proforma Invoice → Order**. A PI needs an approved Discounted quote before it.
- Each category step or change is a new **version**; history is kept; the latest live version is clearly marked.
- Version statuses: `Draft → Pending RM → Pending NSM → Approved → Issued → Superseded | Expired | Accepted`. Any edit after approval creates a new Draft version. Approvals are bound to the version they were given on.
- Price list, MRP and MSP are fetched from SAP and **frozen on the version** when it is created.

### 9.2 Lines

Each line: item, part number, quantity, MRP (list price), discount %, discount amount, net selling price, MSP (screen only, eligible roles), approval status. For dealer sales, two prices per line: dealer selling price and end-user selling price.

**Related items:** selecting a main item (for example Logic 4K, Delta III Pro) shows its accessories, consumables and compatible items from `sap_related_items` for one-click add.

### 9.3 Approval routing (pure function `QuoteApproval::route(version, policy, settings)`)

1. For each line, find the discount band from the principal's policy. The highest band across lines sets the discount approver.
2. Any line with net price below MSP needs **MSP approval**. The variance from MSP and a mandatory reason are recorded per line.
3. **RM** reviews, seeing MSP per line. RM can approve, reject, send back, or forward to NSM when more discount is needed. If the deviation is beyond the RM's limit [decision D4], it must go to NSM.
4. **NSM** reviews, seeing MSP and **GM** for the quotation, and approves, rejects or sends back.
5. A quotation cannot be issued while any approval is pending.
6. The Exec is notified as soon as a version is approved, rejected or sent back. Pending approvals escalate after the time in the approval matrix [decision D8].

The approval screen (web and mobile) shows: customer/dealer, opportunity, principal, items, quantity, list price, discount, MSP, proposed price, total deal value, margin (NSM only), reason, and the previous version for comparison. Actions: Approve, Reject, Send back for revision. Approvers can act from the phone without the desktop app.

Recorded for every MSP exception: MSP, proposed price, variance, reason, approver, remarks, date/time, status. These rows feed the MSP deviation report.

### 9.4 Approval matrix

| Event | Trigger | Approver | Escalates after |
|---|---|---|---|
| Line discount | band per principal | as configured (example: RM above 15%, Support above 30%) | 24 h |
| Price below MSP | net < MSP on any line | RM (sees MSP) | 24 h |
| Further discount | RM forwards or limit exceeded | NSM (sees MSP and GM) | 24 h |
| New customer or dealer BP | first order for a lead BP | Finance | 48 h |
| Region or Cluster change on a BP | any | RM | — |
| Credit hold | over limit or overdue AR | Finance | 24 h |
| Demo booking or extension | every request | Demo Approver | 24 h |
| Lead reassignment across regions | any | both RMs | 48 h |
| Reopen won or lost opportunity | any | RM | — |

Escalation timings are proposals [decision D8]; they live in the approval matrix master, not in code.

### 9.5 Issue and print

- Issued PDF: principal T&C, MRP and net price only. **Never MSP, cost or GM.** Draft PDFs are watermarked "Not valid".
- On issue, the version posts to SAP as a Sales Quotation (OQUT) with `U_CRMUUID`, `U_CRMOPP`, `U_CRMVER` and `U_QCAT`.
- Quotations can be sent by email or WhatsApp from the CRM to a contact with consent.

## 10. Forecast for principal POs

- **Rule (pure function `ForecastMonth::for(documents, today)`):** take the most advanced live document on the opportunity:
  - Proforma Invoice → current month
  - latest Discounted Quote → next month
  - Budgetary Quote only → the month after next
  - none → not in the forecast
- Only the latest version per opportunity counts. Lines come from that document: item, part number, quantity, value, principal, customer/dealer, probability.
- The Sales Exec sets a **forecast status per line**: Expected, Likely, Not expected, Deferred, Cancelled.
- **Commit** = Expected + Likely. **Best case** = Commit + Not expected. Deferred and Cancelled are excluded. RM may override a line's status, with the override logged.
- **Principal Order Forecast:** by principal, item and month, quantity and value; Own, Team and National views. Purchase sees it netted against available stock (`OITW`) and open principal POs (`OPOR`) to give the quantity to order.
- The forecast is **snapshotted and locked on the 1st of each month** for forecast vs actual (`crm:forecast-snapshot`, 00:15 on the 1st).
- A line's status is kept per opportunity and item, so it carries over when a newer version of the document is issued.
- Netting (checked in HWPL's SAP): free stock = on hand − committed in the sales warehouses `STK-WH` and `HO - HYD` (`CRM_STOCK_WAREHOUSES`; demo, buy-back, FOC, defective and scrap stock never counts). Free stock can be below 0 when sales orders exceed stock; that shortfall is demand too, often already covered by an open principal PO. To order = commit − free stock − open principal PO quantity, never below 0.

## 11. Demos

### 11.1 Booking rules (pure function `DemoAvailability::check(unit, request, bookings, today)`)

- Demo units are booked **by serial number**.
- **Ultrasound:** the start date must be at least 3 days from today. Other products: no lead time.
- A booked unit is blocked from the start date to **end date + 7 days**. No overlap is allowed.
- An extension moves the end date; the block becomes new end + 7 days.
- When the unit is **returned to the warehouse**, it is released immediately.
- If a unit is not returned after end + 7, future bookings may be accepted but **dispatch is blocked** until it is back [decision D7].
- A clash shows who holds the unit, where it is, and the next free date.

### 11.2 Flow

`Requested → Approved → PCPNDT pending (ultrasound) → Dispatched → At site → Returned → Feedback done → Closed`; Requested or Approved → Cancelled.

1. Exec requests from the opportunity: product, serial, dates, site, BOM, reason.
2. Demo Approver approves or rejects, **allocates the Clinical Apps Engineer**, and may change the engineer or the BOM.
3. On approval, the requester, engineer, Logistics and Warehouse are notified by email and in the app.
4. **Ultrasound:** PCPNDT documents are mandatory before movement. Regulatory clears with attachments; all stakeholders are notified.
5. Warehouse dispatches: an inventory transfer to the customer-place demo warehouse is posted in SAP. Return posts the transfer back and releases the unit.
6. The engineer's report and the **customer feedback form** are mandatory to close.

Reports: demos scheduled and done by team member and model; demo-to-order conversion by product and branch; cost per demo.

## 12. Dealer sales and serial traceability

- Chain: **Principal → Healthware → Dealer → End User.** For a dealer sale, both the dealer and the end user are mandatory.
- Dealer order: multi-line, with the dealer's PO. Healthware approves, then it becomes a SAP sales order with dealer and end-user references.
- Record and link: dealer PO and end-user PO(s) with numbers, dates, quantities and files; dealer selling price and end-user selling price; item/part number; serials supplied; delivery; installation and installation report; related quotation and opportunity.
- One dealer order can serve many end-user POs, and one end-user PO can be served by several dealer orders. **Linked quantity can never exceed the dealer order quantity.**
- Serials come from the SAP delivery (`ODLN`, `OSRN`) and are allocated to end-user lines. The installation report is uploaded against the transaction and the equipment card (`OINS`) is updated.
- **Trace search** by dealer, end user, dealer PO, end-user PO, order, item/part number, serial or installation report shows the full chain `Opportunity → Quotation → Dealer PO → End-user PO → Order → Delivery → Serial → Installation` with both prices.
- **Dealer portal** (prototype): home, dealer price list (transfer price and MRP), orders and end-user POs, secondary sales, serial traceability, leads to Healthware, service requests, library (price lists and competitor sheets hidden from dealers).

As built (part 2a; serials, installation reports and trace search follow in 2b, the dealer portal in part 3):

- **Dealers** are SAP customers of HWPL's "Dealer" group (`CRM_SAP_DEALER_GROUP`, 104), from the hourly partner sync.
- **Dealer order** (menu "Dealer orders"; also from a dealer opportunity): the dealer, the dealer's PO with date, file and delivery date, and lines of any principal at the dealer price, with an optional end-user price. The dealer price cannot be above MRP and the end-user price cannot be below it. Raised by a Sales Exec, RM, NSM or Sales Support.
- **Approval** [D26]: the RM over the person who raised it; the NSM when a line is below MSP or when an RM or the NSM raised it. Nobody approves their own order. The approver approves, returns for correction or rejects, with remarks to return or reject. A returned order is corrected and sent again by the person who raised it. Every step is kept in the order's history.
- On approval the **credit check** of section 13 applies to the dealer (D25). The **sales order** is queued to the dealer. It carries the dealer PO (customer reference, document date, `U_DEALERPO`), the linked end-user PO numbers (`U_ENDUSERPO`) and, when the order serves one end user with a SAP code, that code (`U_ENDUSER`). Lines are at the dealer price, with GST by the dealer's state and the item's rate. Lines below MSP carry the approval id. An item with no GST rate stops the approval until Sales Support sets it.
- **End-user PO**: the dealer, the end user and organisation, address, the PO with date and file, and lines at the end-user price; recorded from a dealer opportunity (then it belongs to its account) or on its own.
- **Links**: each end-user PO line is linked to dealer order lines of the same dealer and item, in any combination. The linked quantity never exceeds the dealer order line or the end-user PO line, and linking is locked so two people cannot exceed it at once. Links can be made before approval, so the sales order carries them, and after, for a dealer's stock order. A rejected order cannot be linked. A link whose sales order is in SAP stays.
- **Stage F of a dealer opportunity**: the end user's PO, a dealer order linked to it, and that order's SAP sales order number.

As built (part 2b):

- **Serials are read live from SAP.** On a delivery, SAP creates an equipment card for each serial. The card names its delivery and the delivery line names its sales order, so each order (dealer or direct) shows its delivered units once its sales order is in SAP. Serials that look like placeholders (".-", "1", "1---") are flagged for correction in SAP.
- **Allocation** (dealer orders): each delivered serial is given to an end-user PO line that the order serves for that item. The serials given to a line never exceed the quantity linked between the order and that line. A unit has one end user, and it stays once installed.
- **Installation report**: the installation date (not before the delivery, not in the future), where it was installed, and the report file. It is recorded once per unit; for a dealer sale, after the serial has its end user. The queue then updates the unit's equipment card in SAP:
  - HWPL's own "installed" field (`U_INSTAL` = Y, never set so far);
  - the report number and date (`U_INSTREPORT`);
  - the install location;
  - for a dealer sale, the end user as the card's direct customer (SAP fills in the buyer, which for a dealer sale is the dealer), when the end user is a SAP business partner.
- **Trace search** (menu "Serial traceability") finds orders by dealer, end user or organisation, dealer PO, end-user PO, order (DO- reference or SAP order number), item or part number, serial (in SAP) or installation report (IR- reference). Each result shows the chain Opportunity → Quotation → Dealer PO → End-user PO → Order, then each unit with its delivery, end user, dealer price, end-user price and installation. Results are limited to the user's scope. A serial that came on no CRM order is shown to national roles only.

As built (part 3a, the dealer portal; library with the Library module):

- **Kept in the portal.** A dealer user reaches only the portal's screens and its own orders. Every other screen of the CRM is refused (HTTP 403), not merely shown empty. Home takes a dealer to the portal.
- **Dealer home**: counts of its orders (waiting for approval, returned, on credit hold, ordered), recent orders with their status and SAP order number, and quick actions. It also shows its account with Healthware read live from SAP: outstanding, overdue and open invoices with days overdue.
- **Price list**: MRP and the dealer's own price, read from its SAP price list only when that list is one HWPL names as a dealer price list [D27]. MSP, cost and every other list never reach a dealer.
- **Orders & end-user POs**: the dealer order and end-user PO screens of part 2a, limited to the dealer. A dealer's order is always for itself, priced from its SAP dealer price list; it cannot type a price, and an item with no dealer price cannot be ordered. It is approved by its RM. A dealer records its end users' POs and links them to its orders.
- **Serial traceability**: its own orders only. It gives delivered serials to its end users but does not record installations, and it never sees Healthware's opportunity or quotation behind an order.

As built (part 3b):

- **Leads to Healthware** (portal): the doctor, mobile, specialty, hospital, city, PIN, product interest and requirement. The lead becomes an ordinary CRM lead from the "Dealer" source, routed by PIN or city to its cluster, where the RM assigns it (section 7.1). Leads show which dealer referred them.
  - A contact Healthware already has is refused without saying whose it is.
  - The dealer sees its leads with a plain status ("With Healthware", the lead status, "Opportunity opened") and the Healthware owner, never Healthware's notes.
  - The referral payment in the prototype waits for HWPL's policy, like incentives [D13].
- **Secondary sales** (portal): hospital, city, item, quantity, value, date and, for a serial-tracked item, its serial. The serial must be one SAP delivered to this dealer, it is reported one unit at a time, and only once; a rejected report frees the unit for a corrected one. The RM over the dealer, the NSM or Sales Support verifies, or rejects with remarks the dealer sees.
- **Service requests** (portal): one of the dealer's units (its serials in SAP) or another item, the hospital and the issue. Healthware (the RM over the dealer, the NSM, Sales Support) assigns a person and moves it Open → In progress → Resolved, saying what was done; the dealer closes it, or reopens it saying what is still wrong. The response time is `CRM_SERVICE_RESPONSE_HOURS` (72), and an open request past it is flagged. Every step is kept.
- Healthware reaches dealers' secondary sales and service requests from the Dealer orders screen.

## 13. Order to cash (in SAP)

1. Customer PO uploaded. PO value must match the approved PI within a tolerance [setting]. Robotic: 10% advance also required.
2. BP must be a customer (type C); otherwise the customer creation request (8.2) starts.
3. Credit check on credit limit and overdue receivables. Over limit → Finance hold.
4. Sales order **copied from the approved PI** in SAP, so prices cannot drift. The SAP-side check rejects any line below MSP without an approval id.
5. Ultrasound: PCPNDT clearance before delivery.
6. Delivery with serials, installation, invoice and receipts happen in SAP. The CRM reads them back.
7. Dashboards update orders booked, billed, revenue, GM, AR and target achievement.

As built (direct sales; dealer orders follow with section 12):

- **Record customer PO** on the opportunity: the issued Proforma Invoice, PO number and date, PO value before GST, delivery date and the PO file. The PI's quotation must have reached SAP. The value must be within `CRM_PO_PI_TOLERANCE_PERCENT` of the PI's net. The PI becomes Accepted. One live PO per opportunity; a rejected one can be replaced.
- **Customer or not** is read live from SAP (the partner's type). A lead needs the customer creation request (8.2) in the same form; the order waits as "Waiting for customer creation".
- **Credit check** [D25]: HWPL keeps no credit limits in SAP (none of its customers has one), so the check is on overdue receivables: an open invoice more than `CRM_CREDIT_HOLD_OVERDUE_DAYS` (90) past due puts the order "On credit hold", with the invoices shown. Finance releases or rejects it, with remarks either way. If SAP cannot be read, nothing is recorded and the Exec is asked to try again.
- **Sales order**: queued copied from the PI's SAP quotation, line by line (base document, base line), so SAP copies item, quantity, price, discount, tax code and warehouse. The customer's PO number and date go in the customer reference and document date; lines approved below MSP carry the approval id; the header has the owner's sales employee. When the customer conversion has not posted yet, the order waits for it in the queue.
- **Stage F** needs the customer PO and the sales order number back from SAP.
- The **Orders** screen lists POs in the user's scope; Finance sees what waits for them: new customers and credit holds. The Robotic 10% advance comes with Phase 6.

## 14. Activities, reminders and follow-ups

- Calendar and list views for appointments, calls, meetings, follow-ups, demos, site visits and other activities. Each activity links to at least one of lead, opportunity, account, contact or doctor.
- Statuses: `Planned → Completed | Rescheduled | Cancelled`; a Planned activity past its date shows as **Overdue** on the manager's dashboard.
- Completing needs an outcome and, if the next action is not None, a follow-up date. Demos need the feedback form.
- **Pop-up reminders** in the app for next actions, plus email and WhatsApp reminders.
- **Visit check-in** on the field app records GPS and time; distance feeds travel expenditure [decision D12].
- **Week plan:** the Exec plans the week's visits by cluster; the RM approves before Monday; plan vs actual is reported.
- **Implicit follow-up:** a nightly job finds leads and opportunities with no activity for N days (setting per stage) and **drafts** an email, WhatsApp message, call reminder or meeting request using the last interaction, stage, latest quotation, requirement, pending action, expected close date and previous messages. The Exec reviews, edits and approves before anything is sent; dismissing needs a reason; an ignored draft escalates to the RM. Sending logs the activity and schedules the next follow-up.
- As built (implicit follow-up, Phase 9b, `/follow-ups`; on Home and Today as "follow-ups drafted for you"):
  - **Nightly** (`crm:draft-follow-ups`, 03:10): a draft for each open lead and opportunity with an owner, quiet for at least the set days since its last completed activity (or since it was made), with nothing planned from today and no draft already waiting.
    - Days (Admin settings): leads 7; early stages (A, B; robotic C1, C2) 14; late stages (C, D; robotic C3, C4) 7. Closed, won and converted records are not followed up. At most 300 a night, the quietest first.
    - The owner is told in the app (and by email or WhatsApp if they chose that).
  - **Kind:** a WhatsApp message when the opportunity's doctor agreed to WhatsApp and has a valid mobile; else an email on the same terms; else a meeting request once a quotation is issued or in negotiation; else a call reminder. Leads have no consent on file, so they get calls and meetings.
  - **Text** from the facts in section 17: the AI drafts it [D28] or, with no AI or no usable answer, a standard text. Each draft says "AI draft" or "Standard draft" and shows "Why this draft" (its facts).
  - **The owner decides**, only they can act on it:
    - edit, then **send**: from Healthware's number or address when the follow-up template is approved (message log, section 17), else it opens in the owner's own WhatsApp or email. Either way only with the doctor's consent. It logs a completed Follow-up activity with the text and plans the next follow-up on the day chosen (default a week);
    - or **plan** the call or meeting as an activity, with the talking points;
    - or **dismiss** it with a reason.
  - **Ignored drafts:** a draft waiting 2 days (setting) goes to the owner's manager once; RMs and the NSM see their team's waiting drafts ("Team").
- **Offline:** the field app keeps today's plan, Account 360 for planned accounts, pinned library items and new entries on the phone, and syncs when back online. Conflicts are shown to the user, never silently overwritten.

As built (Phase 8a, Visit plans, menu "Visit plans", `/visit-plans`):

- **Week plan.** Sales Execs and RMs plan Monday to Saturday: each visit is a hospital or clinic they see, a time and a purpose (lookup `visit_purpose`: Follow-up, Prospecting, Tender pre-bid, Consumables, Demo, Other). A planned visit is a Site visit activity carrying the plan, so it is completed like any activity. Each day shows the clusters it covers.
- **Approval.** Draft → Submitted → Approved, or Returned with a reason. The plan goes to the person's manager (an RM's to the NSM; the NSM may decide any plan; never the owner). Both are told in the app. A plan submitted or approved after Monday 00:00 is marked "after the week began". An approved plan is fixed; a visit outside it is an unplanned visit.
- **Check-in** on the spot, on the visit's day, by its owner only: the phone's GPS fix, its precision and the time. A fix worse than 250 m is refused. With no usable fix the visit is checked in without location and the reason is kept. Site visits and demos can be checked in from the activity page too.
- **Unplanned visit:** the account and a reason (lookup `unplanned_visit_reason`: Customer called, Nearby, Service lead, Manager asked, Other), checked in at once, then completed as an activity.
- **Plan vs actual.** A planned visit is visited when checked in or completed; missed when its day passed without either, or it was cancelled or rescheduled; unplanned visits are counted apart. "Visits due that were made" = visited ÷ (visited + missed).
- **Travel [D12]** is the straight-line distance between a person's GPS check-ins of the same day, in time order. The trip to the first visit and road distance are not known. The amount uses `CRM_TRAVEL_RATE_PER_KM`; unset, R23 shows km only.
- The RM and NSM see the team's plans of the week, those waiting for them first, and review each with coverage by cluster.

As built (Phase 8b, the field app):

- **Installable**: a web app manifest and icons, so "Add to Home Screen" installs Healthware CRM. A service worker keeps the app's built files on the phone. Pages always come from the network; only Today and Sync are kept, as last seen online. Without signal any other screen falls back to Today, or to a "No signal" page.
- **Phone navigation** as in `mobile.html`: bottom tabs (Sales: Today, Accounts, Pipeline, Demos; Clinical Apps: Desk, Demos, Accounts, Library; dealers: Home, Library) and **More** for the full menu. On a phone, signing out is under More.
- **Today** (`/today`): today's activities and tomorrow's visits, the overdue ones, and **Account 360** for each account planned today or tomorrow (address, doctors with a call link, open opportunities, the last five activities). It also holds the user's accounts, for an unplanned visit. All of it is kept on the phone, for the signed-in user only.
- **Without signal**: check in (GPS works offline), log an unplanned visit and log an outcome. Each change keeps the time it was made on the phone and waits in **Sync** (`/today/sync`).
- **Sync**: changes go one at a time, oldest first, when the phone is back online (and every minute while any wait). A change that needs an earlier one (the outcome of an unplanned visit made offline) waits for it. Sending a change twice is harmless.
- **Conflicts are shown, never overwritten**:
  - a visit checked in already keeps its first check-in;
  - a visit cancelled or rescheduled meanwhile is not checked in;
  - an outcome for an activity closed elsewhere is held: the user keeps theirs as a separate activity, done when it was done on the phone, or discards it.
- **Failures say why** and can be tried again:
  - the phone's clock more than 10 minutes ahead;
  - a change older than 7 days, which is entered on the activity instead;
  - a weak fix, or the wrong day;
  - an account or activity that is not the user's.
- **Signing out clears the phone** (the server sends Clear-Site-Data, and the app clears its copy). Unsent changes are warned about first.

As built (Phase 8c, mobile approvals):

- **Today** has **Waiting for you** for approvers: how many quotations wait for them (opening Approvals), and their team's submitted week plans in full (days, clusters, visits). It is kept on the phone.
- **Deciding without signal.** On Approvals (also kept on the phone) an approver can approve, forward, send back or reject. On Today an RM (or the NSM) can approve a week plan or return it with what to change. The same rules apply as online: remarks are needed to send back, reject or forward, and a reason to return a plan. The decision waits in Sync.
- **Applies only if unchanged** (as in the prototype): a quotation decision applies only if the version still waits at the step the approver saw; a plan decision only if the plan is still waiting for approval. Otherwise Sync says what it is now, and nothing is applied. Only the step's approver can decide, as online. Applied decisions notify the Sales Exec as usual, at the time they reach the server.
- **New lead without signal** (Today → "Add a lead"): the Leads page's fields (name, mobile or email, specialty or role, one of the person's accounts or a new hospital with city and PIN, product interest, source, requirement). It waits in Sync like other changes. When it arrives:
  - it is checked as on the Leads page, the **duplicate check** included: leads, doctors and SAP customers with the same mobile or email, and accounts with the same or a similar hospital name in the city;
  - a match holds it as a conflict showing the matches: "Save anyway" with a reason (kept on the lead, as online) or "Discard mine";
  - the cluster comes from the PIN or city, else the chosen account's, else the person's own first cluster; with none, it fails and says to enter it on the Leads page;
  - its remarks note when it was entered on the phone.
- **Site QR check-in.**
  - Each hospital's "Site QR" sheet (account page, for its owner, the RM, the NSM, Sales Support and Admin) is printed and put up at reception. The code is a link with a random 32-character key; "Issue a new code" replaces it, and the old sheet stops working (audited).
  - Scanning it with the phone camera opens the check-in page for that hospital. The person's planned visits there today can be checked in, or, with none open, an unplanned visit logged with its reason (only at the person's own accounts).
  - The check-in is recorded "by site QR". The phone's location is added when it gives a fix of 250 m or better; otherwise there is none, and none is needed: the code shows the person was there. Travel counts a QR check-in's location like a GPS one.
  - Scanning needs signal; without it, check in from Today as before.
- Dealer-order, demo and customer-creation approvals stay online-only.

## 15. Targets and incentives

- RM and NSM set targets per Sales Exec and period: value, and by principal by quantity and value. **Read-only for the Exec.**
- Achievement from SAP: revenue = AR invoices minus credit notes, net of GST, by posting date and sales employee (`OINV`, `ORIN`); orders booked from `ORDR`.
- Target vs booked vs billed by principal and model, in real time.
- Incentive accrued to date from the configured rules [decision D13].
- Targets, forecasts and accruals lock at month end (Finance).
- As built (checked in HWPL's SAP): targets are per Sales Exec and month, overall value plus value and quantity per principal, rolled up to quarters and the April–March year. Achievement is read live: a line's own sales employee counts, else the document's (about one invoice line in ten credits someone other than the header); values are line totals less any header discount, so net of GST; credit notes subtract; principal by the item's SAP manufacturer, items of no CRM principal under "Other". A Sales Exec's achievement needs their SAP sales employee code on their user. Incentives wait for HWPL's written policy [decision D13].

## 16. Reports and dashboards

Access: **I** = own data, **T** = RM's team, **N** = NSM sees all, by manager, drilling NSM → RM → Exec → transaction. All reports filter by period, Region, Cluster, principal and model; export to Excel and PDF; can be pushed to mobile daily, weekly or monthly. Every revenue figure reconciles to SAP B1. GM is shown to NSM only.

| # | Report | Access | Source |
|---|---|---|---|
| R01 | Target vs achievement (qty and value) | ITN | CRM targets; SAP OINV, ORIN, ORDR |
| R02 | Target by principal (qty and value) | ITN | CRM |
| R03 | Sales by model: booked, billed, advance prospects, lost | ITN | SAP ORDR, OINV; CRM |
| R04 | Revenue with item detail, net of tax | ITN | SAP OINV/INV1, ORIN/RIN1 |
| R05 | GM by invoiced transactions | N | SAP OINV/INV1 with cost |
| R06 | Open quotations at PI level (NSM also GM) | TN | CRM; SAP OQUT |
| R07 | Overall open quotations: PI + latest discounted (NSM also GM) | TN | CRM |
| R08 | MSP deviation | ITN | CRM approvals |
| R09 | Approvals pending and turnaround | TN | CRM approvals |
| R10 | Prospect staging A to F | ITN | CRM |
| R11 | Robotic opportunity report C1 to C5 | ITN | CRM |
| R12 | Prospect BOM tracker across versions | ITN | CRM |
| R13 | Principal order forecast | ITN | CRM; SAP OITW, OPOR |
| R14 | Forecast vs actual | TN | CRM snapshots; SAP |
| R15 | Lead funnel by source, conversion %, lost reasons, leads by source at every stage | ITN | CRM |
| R16 | Lead vs opportunities | ITN | CRM |
| R17 | Assigned leads by event, lead-to-order per event | ITN | CRM |
| R18 | Cold calls (drill-down) | ITN | CRM |
| R19 | Win and loss analysis | ITN | CRM |
| R20 | Demos scheduled and done, feedback, demo-to-order | ITN | CRM; SAP demo transfers |
| R21 | Events calendar | ITN | CRM |
| R22 | Activity report: planned vs done, overdue | ITN | CRM |
| R23 | Total travel expenditure | ITN | CRM visit log or expense system |
| R24 | AR due and ageing | ITN | SAP OINV, ORCT |
| R25 | Incentive accrued | IT | CRM rules on SAP actuals |
| R26 | Installations by BP code (age, warranty, AMC) | ITN | SAP OINS |
| R27 | AMC and warranty renewals due | ITN | SAP OINS |

**Dashboards:**
- **Sales Exec:** target vs achievement by principal; booked, billed, lost, advance prospects by model; pipeline by stage (A–F, C1–C5); open quotations and PIs; own MSP deviations; today's and overdue activities; demos; cold calls and lead-to-opportunity; AR due; travel; incentive.
- **RM:** team target vs achievement with drill to each Exec; open PI revenue with drill to PIs; overall open quotations; region MSP deviation with drill to transactions; approvals waiting; team pipeline and stage movement; lead funnel by source and leads by event; demos by member and model; cold calls; team AR and travel.
- **NSM:** national target vs achievement by manager; GM by invoiced transactions; open PI revenue and GM; overall open quotations revenue and GM; MSP deviation by all managers; principal order forecast; lead funnel by source and Region; robotic report; demos, cold calls, events, travel by manager; AR and renewals.

As built (Phase 7a; SAP reports and dashboards follow):

- **Reports** (menu "Reports", `/reports`): the catalogue R01–R27, grouped, showing only the reports the user's role may run (I own, T team, N national). Reports that live on their own screen link there (R01 and R02 Targets, R11 Robotic report, R13 Forecast); those not built yet say why.
- **Every report runs in the user's own scope** (section 3.2): it starts from the same visibility as the screens, and filters can only narrow it. The filters are period (month, quarter, financial year), Region, Cluster, principal and a person within the user's scope, as each report allows.
- **GM and cost are shown to the NSM only** (R06, R07).
- **Excel**: a real .xlsx file, with numbers as numbers and text never turned into a formula. **PDF**: a print view, landscape A4, to print or save as PDF.
- Built in 7a: R06 open PIs, R07 overall open quotations, R08 MSP deviation, R09 approvals pending and turnaround, R10 prospect staging, R12 BOM tracker, R15 lead funnel by source, R16 leads vs opportunities, R17 leads by event, R18 cold calls, R19 win and loss, R20 demos, R21 events calendar, R22 activities.
- R23 travel and visits (Phase 8a): per person and day, visits planned, visited, missed and unplanned, check-ins with and without location, km between check-ins and, when a rate is set, the amount (section 14). R25 incentive waits for HWPL's policy [D13].

As built (Phase 7b, the SAP reports; read live, read-only):

- **Scope.** Sales follow the SAP sales employee of each person in the user's scope (on the line, else the document, as in Targets); a person without one is named. Customers are the accounts the user sees. National roles read all of SAP. A principal is read through its SAP manufacturer.
- **Values** are net of GST and of the header discount; credit notes are subtracted.
- **R03** sales by model: booked (sales orders) and billed (invoices less credit notes) from SAP. Advance prospects are the live quotation lines of open opportunities at C, D, C3 or C4, and lost is the same for opportunities lost in the period.
- **R04** revenue: every invoice line, and every credit-note line as a negative, with the sales employee.
- **R05** GM per invoice and credit note, **NSM only** (not every national role). Cost is SAP's purchase price on the line, as SAP's own gross profit uses it. About half of HWPL's invoice lines have no cost in SAP, so GM % is over the revenue that has one, and the report says how much has none.
- **R14** forecast vs actual: each line of the forecast frozen on the 1st of a month for that month, against what SAP billed the same customer for the same item that month.
- **R24** AR due and ageing by customer (not due, 1–30, 31–60, 61–90, over 90 days, oldest).
- **R26** installations from SAP's equipment cards: delivery and age, installed, warranty and AMC end, the end user.
- **R27** warranty and AMC ends in the period, with days left.
- If SAP cannot be read, the report says so instead of showing zeros.


As built (Phase 7c):

- **Dashboards on Home**, by role as in the prototype: the Sales Exec, the RM (team), and the NSM (national; other national roles get it without GM). Each has:
  - a period (this month, quarter or financial year);
  - five figures: target, booked and billed (SAP), plus, by role, open quotes and demos to orders (90 days), approvals pending with the median time to decide, open PIs, and MSP deviation;
  - **target vs achievement to drill into**: the Exec by principal, the RM by Exec then principal, the NSM by RM's team then Exec;
  - the pipeline by stage (A–D, and C1–C4 when there are robotic deals) with the weighted value;
  - open quotations, MSP deviations of the period, the lead funnel by source, and receivables (outstanding and overdue).
- **SAP is read after the page shows** (a deferred load), so Home never waits for SAP. If SAP cannot be read, the CRM figures and targets still show and the SAP part says so.
- Clinical Apps have their clinical desk (section 23.7) and keep Home for today and overdue; Admin and dealers have none.
- **Plan vs actual visits** (Phase 8a) for the period: visited of planned, missed, unplanned and km, linked to R23. The tender pipeline is in Tenders and report T01; the NSM's dashboard figure stays open PIs.
- **Scheduled push.** On any report, "Send me this" daily, weekly (Monday) or monthly (the 1st), with the filters chosen. `crm:push-reports` runs at 07:10 and builds the report as an Excel file, as the person sees it that morning: daily and weekly cover this month so far, monthly the month that ended. The person gets an **in-app notification** with the file, kept 90 days, and by email or WhatsApp if they chose that on "My notifications" (section 17). A report the person's role no longer allows is not sent. "Sent to you" on Reports lists the subscriptions, each of which can be stopped.

## 17. Notifications, WhatsApp and AI

- Channels: in-app (pop-up and list), push on the field app, email, WhatsApp Business API [decision D14]. Every outbound message is logged with recipient, channel, template, time and delivery status.
- WhatsApp and email to customers only to contacts with consent for that channel; templates approved by HWPL.
- Notifications fire on: lead assigned, approval needed/decided, demo approved/PCPNDT, follow-up due, escalation, failed posting on your record.
- AI features (all drafts for human approval): follow-up message drafts (section 14), Account 360 summary, call note clean-up, "Ask TEKAI" question answering over the user's own scoped data. The AI sees only data the user may see.
- As built (daily digest, Phase 9c): each morning at `CRM_DIGEST_TIME` (07:30), `crm:send-digests` sends everyone except Admin and dealers "Your day · Tue 15 Dec":
  - today's planned activities (the first three with their times);
  - overdue ones;
  - what waits for them: quotations to approve, week plans to review, follow-up drafts;
  - for a manager, their direct reports' overdue activities;
  - yesterday: activities done, new leads assigned, their quotations decided by others.

  It comes in the app, and by email or WhatsApp as chosen on "My notifications". With nothing for today or waiting, nothing is sent (yesterday alone is not worth a message). It is on for everyone until switched off: "Daily digest · on/off" on Home (as in the prototype) and on My notifications.
- As built (Account 360 summary, Phase 9e): a "Summary" card at the top of an account's Overview, built from what the viewer may see:
  - the facts: kind, place, territory and owner, size and departments; doctors, KOLs and consents; open opportunities (stage, principal, close month); won and lost in 12 months; the latest issued quotation and its validity; last contact, next planned, overdue; the latest demo and its feedback; open tenders; whether it is a customer in SAP. Never amounts, MSP, cost or margin;
  - with no AI it shows them as short lines, made fresh each time, with a suggested next step from rules: overdue activities first, then a quotation expiring within 14 days, then "nothing planned" on open opportunities, then a prospecting visit when there is nothing open and no contact for 90 days;
  - with AI on [D28], "Summarise" has the AI write 3 to 5 sentences and one next step from the same facts. It is kept 24 hours for that viewer, "Write again" asks anew, and an unusable answer gives the standard summary. It is labelled "AI summary" with its time.
- As built (Ask TEKAI, Phase 9f): the question box in the top bar on a computer, and its own page under More on a phone (not for dealers). It answers set questions from the records the person may see, worked out by the CRM:
  - **follow-ups due**: drafts waiting, overdue and today's activities;
  - **waiting for my approval**: quotations and week plans the person decides;
  - **quotations below MSP** waiting for approval: the number of lines below MSP and the route, never MSP itself;
  - **demos without follow-up**: demos ended in the last 60 days with no activity on the opportunity since, other than the demo;
  - **quotations expiring** within 14 days, and those waiting for approval;
  - **my pipeline**: open opportunities by stage, their worth, those closing this month and those past their close date;
  - **AR outstanding** (report R24) and **revenue this month** (report R04), read from SAP, for the roles those reports allow.

  Each answer shows at most six lines, how many more, and a link to the screen with all of them. Word patterns recognise the question; an unrecognised question gets "What I can answer" with examples to tap. With AI on [D28], a question the patterns do not recognise is sent to the AI, which only chooses which set question it means: it sees the question, never the person's data. 30 questions a minute at most.
- As built (AI, Phase 9b): the AI is off by default (`AI_DRIVER=none`) [D28]. With `AI_DRIVER=anthropic`, follow-up drafts are written by Claude (`AI_MODEL`, default `claude-opus-5-5`, low effort, a JSON answer of subject and message; on a policy decline the API retries on its default fallback model). It receives only the draft's facts: follow-up type, the Exec's name, customer, hospital, city, record and stage, product, requirement, expected close, the issued quotation's number and validity, days without contact, the last interaction and its outcome, the pending action and up to three earlier follow-up messages. Never MSP, cost, margin or amounts. Any error, refusal, empty or over-long answer gives the standard draft. The AI never sends, approves, prices or routes anything.

As built (messaging):

- **One way out.** Every email and WhatsApp message goes through one service. It is checked, written to the message log ("queued"), then sent by the queue: tried three times, except a message the provider refuses outright, which fails at once with the provider's reason.
- **The log** keeps, for each message:
  - the recipient (doctor or staff member), channel and address;
  - the template and the text as sent;
  - who sent it and what it was about;
  - its status: waiting, sent, delivered, read or failed, with the time and any error.
- **WhatsApp [D14]** uses the WhatsApp Business Platform (Cloud API, `WHATSAPP_DRIVER=cloud`). The default `log` driver writes messages to the server log instead, until HWPL's account is connected.
  - Business-initiated WhatsApp messages must use templates approved in WhatsApp Business, so every WhatsApp message here is a template, its placeholders sent as the template's parameters in order.
  - Delivery statuses come back to `/webhooks/whatsapp`. Each callback is checked against the app secret's signature; a status only moves forward (sent, delivered, read), and "failed" does not undo a delivery.
- **Templates** are kept by Admin (Admin → Messages): code, title, channel, who they are for (customers or staff), subject for email, the name approved in WhatsApp Business, language and text with placeholders such as `{{doctor}}`.
  - A template is sent only once Admin approves it. Changing its text needs approving again. Code and channel never change.
  - "Send me a test" sends it to the Admin, with each placeholder's name as its value.
  - Every change is audited.
- **To customers:** only to a doctor whose latest consent for that channel is a grant (section 8), with a valid number or address, an approved customer template and every placeholder filled. Withdrawn consent stops the next message. The follow-up drafts (section 14) use this.
- **Checked again when it goes:** a message to a doctor is checked again by the queue just before it is sent: consent withdrawn or the template switched off since it was queued, and it fails with that reason.
- **Not set up is not "sent":** in production the `log` WhatsApp driver and the `log` mailer fail each message ("not connected yet") instead of marking it sent; the `log` SMS driver refuses, so no sign-in code is ever written to the log (unless `SMS_LOG_IN_PRODUCTION` is set for a trial).
- **To staff:** every in-app notification can also come by email and WhatsApp. Each person chooses on "My notifications" (in the menu), which also lists their recent notifications.
  - Email is sent as written; WhatsApp uses the `staff_notification` template (`{{title}}`, `{{body}}`, `{{link}}`), off until approved in WhatsApp Business and by Admin.
  - A channel needs a valid address on the user.
  - Pushed reports (section 16) arrive this way too, with a link to the file.

## 18. Open decisions (defaults assumed until HWPL decides)

| # | Decision | Default assumed | Owner |
|---|---|---|---|
| D1 | Custom build or off-the-shelf CRM with an SAP B1 connector | custom build (this spec) | Leadership |
| D2 | Region and Cluster master list and PIN mapping | Sales Ops publishes one list | Sales leadership |
| D3 | Which roles see MSP on screen | Sales Exec and above (as the accepted prototype shows) | NSM |
| D4 | RM's limit below MSP before NSM is needed | 5% below MSP (setting) | NSM |
| D5 | Who sees GM besides NSM | NSM only | NSM |
| D6 | Discount bands for principals other than Richard Wolf | collect from each product head; issue blocked until loaded | Sales Support |
| D7 | Demo unit not returned after end + 7 days | accept future bookings, block dispatch until returned | Demo Approver |
| D8 | Escalation timings | 24 h and 48 h as in 9.4 | NSM |
| D9 | Robotic C-stage default probabilities | C1 10%, C2 25%, C3 50%, C4 75%, C5 100% | NSM |
| D10 | DoI curve values | Innovator, Early adopter, Early majority, Late majority, Laggard | Marketing |
| D11 | Demo feedback form questions | 5–8 rated questions + remarks | Clinical Apps |
| D12 | Travel expense source | CRM visit log | Finance |
| D13 | Incentive policy rules | load the written policy; Finance validates | HR, Finance |
| D14 | WhatsApp provider | WhatsApp Business API with consent | IT |
| D15 | Second company (Theracis, shown by the company switch in the accepted prototype) | build the company switch; every record carries a company id; Theracis goes live once its SAP company name and masters are given | Leadership |
| D16 | "Basic customer profile" fields on a lead | to define with Dr Ramana | Sales |
| D17 | Hospital profile specialty list | the 16 specialties of the accepted prototype's Universe filter (seeded; Admin can add more) | Dr Ramana, Mr Umesh |
| D18 | Demo reports beyond R20 | to define | Clinical Apps |
| D19 | SMS provider for sign-in codes, with DLT registration of sender ID and template | none yet; codes go to the server log until chosen | HWPL IT |
| D20 | Cold-call reasons and lead closure reasons | proposed: No budget, No current requirement, Already has equipment, Not the decision maker, Could not reach, Other / Not interested, Duplicate lead, Wrong or invalid contact, Bought from someone else, No response after follow-ups, Other | Sales |
| D21 | Call / activity outcomes | proposed: Interested, Wants more information, Asked for a demo, Asked for a quotation, Not interested, No response, Asked to call back, Other | Sales |
| D22 | Codes of new lead business partners (HWPL types L-codes by hand; no series exists) | the SAP consultant creates an "L" numbering series after L13580; the CRM sends it (`CRM_SAP_LEAD_SERIES`). Nothing for a new customer posts until it exists | HWPL IT / SAP consultant |
| D23 | Where MSP lives (no item field; the per-principal MSP price lists are empty) | HWPL fills the existing MSP price lists; the CRM reads MSP from them | Sales Support |
| D24 | GST rate of a quotation line (not on SAP items; 91 items appear at two rates) | a rate per item in the CRM, seeded from the rate SAP used most (`crm:seed-gst-rates`), corrected by Sales Support; IGST or CGST + SGST by the customer's state (Telangana = CGST + SGST) | Sales Support / Finance |
| D25 | Credit check before an order (SAP has no credit limits for any customer) | an open invoice more than 90 days past due puts the order on Finance hold (`CRM_CREDIT_HOLD_OVERDUE_DAYS`); Finance releases or rejects with remarks | Finance |
| D26 | Who approves a dealer order | the RM over the person who raised it; the NSM when a line is below MSP or an RM or the NSM raised it | NSM |
| D27 | Dealer prices in the portal (SAP has no clear dealer list: most dealers are on "GI Equipment Buying Price", HWPL's own buying price, and on "RW Dealer PL" the dealer price is above the "GI Equipment MRP" list for the items priced on both) | only SAP price lists named in `CRM_DEALER_PRICE_LISTS` (default "RW Dealer PL"); a dealer on any other list sees no price and cannot order until HWPL sets one | Sales Support / Finance |
| D28 | AI provider for drafts, and what may be sent to it | off (`AI_DRIVER=none`: standard drafts and summaries) until HWPL agrees; then Claude (Anthropic API, processed outside India), sent only what the person may see: a follow-up's facts and an account summary's facts (customer, hospital and primary contact names, stage, issued quotation number, last interaction and earlier follow-up texts) and Ask TEKAI's question text. Never MSP, cost, margin, amounts, mobiles or emails | Leadership / IT |
| D29 | Keeping and erasing personal data (DPDP Act 2023) | to decide with HWPL's legal adviser: how long messages, follow-up drafts and merge records are kept; how a doctor asks to be erased (likely: anonymise the record, keeping the consent ledger as proof) | Leadership / Legal |

## 19. SAP-side prerequisites

Listed with types and sizes in `sap-setup/manifest.json`. Checked by `php artisan sap:preflight` (read-only); created in SAP by HWPL's SAP consultant from the manifest, never automatically on production.

| Object | Fields |
|---|---|
| OCRD | `U_REGION`, `U_CLUSTER`, `U_CRMUUID` |
| OITM | `U_PRINCIPAL`, `U_ISULTRASOUND` (MSP comes from price lists [D23]) |
| OQUT | `U_CRMUUID`, `U_CRMOPP`, `U_CRMVER`, `U_QCAT`, `U_APPROVALID` (header); `U_MSP`, `U_APPROVALID` (lines) |
| ORDR | `U_CRMUUID`, `U_CRMOPP`, `U_DEALERPO`, `U_ENDUSERPO`, `U_ENDUSER` |
| OWTR | `U_CRMUUID`; `U_DemoNo` (already in HWPL's SAP) |
| OINS | `U_INSTREPORT`, `U_CRMUUID`; the CRM also sets HWPL's own `U_INSTAL` (Y/N) on installation |
| UDT `@HW_RELITEM` | related items: `U_MAINITEM`, `U_RELITEM`, `U_RELTYPE`, `U_SORT` |
| `SBO_SP_TransactionNotification` | reject duplicate `U_CRMUUID` on OQUT, ORDR, OWTR, OCRD, OINS; reject ORDR lines below the item's MSP price-list price without `U_APPROVALID` |

Also needed: a numbering series for lead business partners [D22]; the MSP price lists filled [D23]; a demo warehouse per region, a read-only SQL login, a Service Layer user with rights to the documents in section 6, and (when available) a read replica for dashboards.

## 20. Repository, build and deployment

- One private repo, **Laravel + Inertia + Vue together**. `main` = production, `develop` = staging (test company, e.g. `HWPL_TEST`). Work on short feature branches, one module per branch, merged by pull request with green checks.
- In the repo: `docs/SPEC.md` (this file), `docs/source/` (HWPL's documents), `CLAUDE.md`, `.env.example`, `sap-setup/`.
- Never in the repo: `.env`, passwords, SQL logins, customer data, backups.
- Checks on every push: `composer install`, `npm ci`, `npm run build`; unit tests (mandatory suites in section 21); Pint and Larastan.
- Deploy on merge through a self-hosted runner on the app server (no inbound port): release folders, shared `.env` and storage, `migrate --force` (CRM_APP only), `sap:preflight`, switch, `queue:restart`, `/health`, automatic rollback on failure.
- `/health` checks: SQL read on `HWPL_Live`, Service Layer login, queue worker heartbeat, cache freshness, count of failed postings.
- Hosting [to confirm]: the same Windows server as SAP or a VM beside it. On Windows: Apache with PHP (no IIS) bound to 127.0.0.1, the queue worker and scheduler as Windows services, `cloudflared` for HTTPS access, and a self-hosted GitHub Actions runner for deploys. Assets and `vendor/` are built in CI, so the server needs PHP only.

## 21. Test gates

Mandatory unit test suites (pure functions in `app/Domain/`):

1. Discount band routing per principal, including the "no bands configured" case.
2. MSP routing: below MSP → RM; beyond RM's limit → NSM; combined with discount bands.
3. Forecast month: PI, latest discounted, budgetary only, none; month and year rollover.
4. Demo availability: ultrasound lead time, overlap, end + 7 block, extension, early return, unit not returned.
5. Stage gates for A–F and C1–C5: one test per missing item.
6. Status transitions for lead, opportunity, quotation version, demo and activity: every allowed and every refused move.
7. Duplicate matching: mobile, email, GSTIN, name + city normalisation.
8. Data scope: own, team, national, dealer; GM and cost stripped for non-NSM.
9. Dealer link quantity: linked ≤ dealer quantity.
10. Payload mappers: one snapshot test per SAP document.

Gate 1 (before UAT): all suites green; every SAP posting made in the test company; "Not yet posted" screen working.
Gate 2 (before go-live): reconciliation of quotations, orders and revenue between CRM and SAP for a full test month with zero unexplained differences.

## 22. Build order

One module per branch and pull request. Each phase is usable on its own.

| Phase | Modules |
|---|---|
| 0 Foundation | project setup, sign-in and 2FA, roles and hierarchy, data scope, masters and lookups, Region/Cluster, SAP SQL reader and cache sync, posting queue and "Not yet posted" screen, `sap-setup` manifest and preflight, audit log |
| 1 Core selling | accounts and doctors (Account 360 with SAP financials), leads and cold calls, events and lead routing, opportunities A–F with gates, activities and reminders |
| 2 Quotation | quotation versions and categories, related items, discount and MSP approval (web and mobile), print, post OQUT, BP creation and Finance approval |
| 3 Forecast and targets | item forecast, principal order forecast, monthly freeze, targets and incentives |
| 4 Demos | demo units, booking rules, approval, PCPNDT, dispatch/return, feedback |
| 5 Orders and dealers | win/loss, sales order from PI, dealer orders and end-user POs, serial traceability, installation reports, dealer portal |
| 6 Robotic | C1–C5 pipeline and R11 |
| 7 Reports | R01–R27 and the three dashboards, exports, scheduled push |
| 8 Field app | phone layouts, offline sync, visit check-in, week plan, mobile approvals |
| 9 Messaging and AI | WhatsApp, follow-up drafts, Account 360 summary, Ask TEKAI, daily digest, nightly reconciliation |

Modules from section 23 slot in as follows: Universe and Doctors in Phase 1; Library in Phase 1 (needed offline by the field app); Visit plans with activities in Phase 1; Tenders in Phase 2 (they feed opportunities and use tender templates); Toumai programme in Phase 6; dealer secondary sales and service requests in Phase 5; Admin screens grow with each phase.

UI wording follows the prototype and HWPL's terms ("Lead", "Opportunity", "Quotation", "Proforma Invoice", "Not yet posted"). No SAP object codes or field names on user screens.

## 23. Modules from the accepted prototype

These screens are in the accepted prototype but not in the written requirements. They are in scope.

### 23.1 Navigation by role (web)

| Role | Menu |
|---|---|
| Sales Exec | Home, Leads, Universe, Accounts, Doctors, Opportunities, Quotations, Approvals (own submissions, read-only), Demos, Toumai programme, Tenders, Events, Visit plans, Forecast, Targets, Serial traceability, Library, Reports |
| RM | as Sales Exec, plus Dealer orders; Approvals is the RM's queue |
| NSM | as RM, national scope |
| Dealer | Dealer home, Price list, Orders & end-user POs, Secondary sales, Serial traceability, Leads to Healthware, Service requests, Library |
| Admin | Admin, Dealer order approvals, Serial traceability, Reports, Library |
| Clinical Apps | My clinical desk, Demos & units, Clinical visit plans, Toumai programme, Accounts, Doctors, Library |

The top bar has the company switch (HWPL / Theracis, decision D15), notifications, Export, "Daily digest" on/off and "Ask TEKAI".

Field app screens: Sign-in, Today, Week plan, Log visit, New lead, Account 360, New quote, Approvals (RM), Demos, Demo request, Clinical Apps, Forecast, Targets, Library, Reports (NSM), Admin, Dealer portal, Sync.

### 23.2 Universe (market master)

- Every hospital and doctor in the market, not only SAP customers (prototype: 10,000 hospitals, 25,008 doctors).
- Filters combine with AND across groups: specialty, procedures per month, OT count, installed equipment (for example no IOUS, competitor ultrasound, Dornier owner), classification, beds, status (customer or prospect). A filter set can be saved as a segment.
- **Fit score** per hospital and principal, with the reasons listed (department fit, procedure volume, OT count, KOL on staff, no competing install). The scoring rule is a pure function in `app/Domain/`, configurable by Admin.
- Source and verification shown on each row: SAP BP, field profiling (verified), bought list (not verified).
- "+ Lead" creates a lead from a Universe row; "+ New account" must search the Universe first.
- Data scope: an Exec sees their clusters; RM their regions; NSM all.

As built (menu "Universe", `/universe`; Admin has it too, to set the fit rules):

- **The Universe is the accounts**: every hospital in the CRM, customer (it has a SAP card code) or prospect. Each record shows where it came from: **SAP BP**, **field profiling · verified** (someone marked it verified on its profile), **bought list · not verified** (imported), or entered in the CRM and not verified.
- **Market profile** on each hospital (`/universe/{id}`), kept by Sales Execs, RMs, the NSM, Marketing, Sales Support and Clinical Apps in their scope:
  - departments (from the account);
  - **procedures per month** (lookup `procedure`);
  - **installed equipment**, one of ours (principal) or a competitor's (lookup `competitor`), by category (lookup `equipment_category`), with model and year;
  - "Mark verified".
- **Filters**: specialty, procedures a month, OT count, installed (none of a kind, a competitor's, a principal's owner), classification, beds, status (customer or prospect), source, and fit (prospect, watch list). Options in a group are alternatives; groups combine with AND. A name or city search. A filter set is **saved as a segment** for the user.
- **Fit score** per hospital and principal, with the factors earned listed as reasons (pure, `App\Domain\Universe\FitScore`). A rule is factors with weights (at most 100 in all), of seven kinds:
  - a department in given specialties;
  - given procedures add up to a monthly minimum;
  - OT count or beds at least a minimum;
  - a KOL among its doctors;
  - nothing of a kind installed, or no competitor's of a kind installed.

  Prospect and watch-list marks are per rule (60 and 40 by default).
- **Admin sets the rules** (`/universe/fit-rules`), in versions; everyone may read them. A suggested rule per principal starts from the prototype's BK rule and the prototype's specialty fit per principal. Product heads should adjust the others.
- **Scores are stored** so the list sorts by fit: worked out again when a hospital's profile changes, when Admin saves a rule, and nightly (`crm:fit-scores`, 02:20) for changes made elsewhere (a doctor's KOL status, an account's departments). Rows also show the other principals for which the hospital is a prospect.
- **"+ Lead"** opens the new-lead form with the hospital chosen.
- **Bought lists** load with `crm:import-universe {file} [--apply] [--rejected=file]`, as not verified. Rows are left out, with the reason, when they are incomplete, outside the territory list, or look like a hospital already there (the account duplicate check).
- **Steward queue** (`/universe/steward`, linked from Universe for Admin, Sales Support and the NSM), as in the prototype:
  - possible duplicate hospitals (same GSTIN, same phone, or the same or a similar name in one city, as the duplicate check) and doctors (same mobile, same email, or the same or a similar name at a hospital they share; "Dr. K. Ramesh" matches "Dr. Ramesh Kumar"), each with why it matched;
  - **Merge · keep history**: the steward ticks which to keep. Everything linked to the other moves onto it: opportunities, activities, doctors and hospitals, departments, consents, demos, tenders, orders, messages and the rest. Where both have the same row (the same doctor at the hospital, the same department) the kept record's stays. Empty details are filled from the other and remarks are joined; then the other is removed, and what it held is kept with the merge. A test checks every table pointing at hospitals or doctors is covered. Two hospitals that are both SAP customers are merged in SAP first. Old links to the merged record go to the kept one. Every merge is audited;
  - **Consent**: merging two doctors never widens consent. The other record's consent entries move with it (the ledger is never edited), and where they would change the kept doctor's consent on a channel, a new entry restores what the kept doctor had, with a remark.
  - **Different**: the pair is not offered again.
- Not built yet: "→ Campaign" / "→ Lead batch" from a segment. "+ New account must search the Universe first" waits for the account form's change.

### 23.3 Doctors

- Doctor master, one doctor linked to many hospitals; primary hospital shown.
- Specialty, KOL level (national, regional, none), consent per channel (WhatsApp, email) with date, last contact.
- Doctor engagement / KOL report (prototype report tab).

### 23.4 Tenders

- Capture a tender (for example a GeM bid): portal reference, buyer, item and quantity, estimated value, product offered, owner, linked opportunity.
- **Go / No-go** decision.
- Key dates: published, pre-bid, query close, bid due, technical opening, financial opening. Reminders before each.
- **Compliance matrix** clause by clause: requirement, our response with source document, status (Complied, Deviation, Not complied) and the compliance %.
- Log of pre-bid queries, competitor representations and corrigenda, with status and response due date.
- EMD tracking: amount, instrument, submitted, refunded or forfeited.
- Views by region and RM. Tender win rate report.

As built (menu "Tenders", `/tenders`):

- **Capture**:
  - portal (lookup `tender_portal`: GeM, CPPP, state portals) and portal reference, unique per portal;
  - title, and the buyer (a hospital the user sees, from the Universe);
  - item, quantity, estimated value, principal, product offered;
  - owner (a Sales Exec or RM in the user's team), and a linked opportunity of that buyer;
  - the six key dates.
- **Stages** (pure, `TenderRules`):
  - Captured → Go / no-go with approver → Go · preparing bid → Bid submitted → Technical bid opened → Financial bid opened → Won or Lost;
  - or No-go, or Cancelled by buyer (with the reason) at any open stage.

  Bid submitted needs the bid due date, every clause answered, and the EMD submitted or exempt. Not qualified at the technical opening is Lost, with the reason. At the financial opening our price and rank, and the other bidders' prices and ranks, are recorded; only L1 wins.
- **Go / no-go**: the Sales Exec recommends go or no-go with the reason and answers the checklist (eligibility, EMD capacity, L1 realistic). The approver sees the full checklist, which adds compliance ≥ 80% and no clause not complied. The RM decides, or the NSM above `CRM_TENDER_NSM_ABOVE` (₹1 Cr, as in the prototype). The approver agrees, or sends it back to Captured with remarks; never the one who recommended. Both are told in the app.
- **Key dates** with reminders `CRM_TENDER_REMINDER_DAYS` (3, 1 and 0) days before each, once each, as pop-ups to the owner; the bid due date also to their manager (`crm:tender-reminders`, 08:05). A date moved by a corrigendum is reminded again.
- **Compliance matrix**: clauses pasted from the tender document ("number | requirement", one a line), each with our response, its source (a Library item, or a note) and status (Complied, Deviation, Not complied, or no answer yet). The compliance % counts complied clauses only.
- **Log** of pre-bid queries, competitor representations and corrigenda: date, clause, raised by, summary, response due (overdue shown), status (open, answered, closed) and the response.
- **EMD**: amount, instrument (bank guarantee, demand draft, online, FDR), reference, valid until; not issued → submitted → refunded or forfeited, or exempt.
- **Views**: open, closed or all, by bid due date, with a summary by region (NSM) or by person (RM); "waits for you" on those the user decides. Scope: owned within the user's team, or a buyer in their territory. A closed tender is read-only except for its linked opportunity.
- **T01 Tender win rate** (Reports): per person, won and lost in the period (by result date), win rate by count and by estimated value, no-go, open now.

### 23.5 Toumai programme (robotic, after sale)

- For each installed or contracted MicroPort Toumai site: programme id, opportunity, site, owner Exec and Clinical Apps engineer.
- Stages **R1 Site survey → R2 Case scheduling → R3 Surgeon training → R4 Theatre-team training → R5 Go-live**, with cases done and instruments.
- Section 24 explains how this relates to the C1–C5 robotic sales stages.

As built (Phase 6b):

- **A programme opens automatically** when a robotic opportunity reaches C5 Close, once per opportunity. It records the site (the account), the owning Sales Exec, and a Clinical Apps engineer whom the Exec, the RM or the NSM assigns.
- **Steps R1 to R5, in order** (pure, `ToumaiRules`). A step is marked done only when its rule is met:
  - R1: every site-survey item OK (items from the lookup list `toumai_survey_item`, which Clinical Apps refine);
  - R2: the first case date scheduled;
  - R3: surgeons trained;
  - R4: theatre staff trained;
  - R5: the first case done and logged.

  Then the site is **Live**. Each step keeps its date, who completed it and a note.
- **Cases** are logged from R3: date (not in the future), surgeon, procedure and the instruments used.
- **Instruments** are registered with their number of uses. Each case uses each instrument once. Ten uses left or fewer is flagged, and an instrument at the end of its life cannot be used.
- **Who**: the Exec and their team, the NSM, Sales Support, and the engineer assigned work on it; others do not see it. The list shows each site's step, cases (committed a month, or this month once live) and instruments near the end of their life. The opportunity links to its programme.

### 23.6 Library

- Items by type (brochure, spec sheet, clinical paper, competitor sheet, demo video, price list, training, tender template) and principal, with version, size, languages, update date and download count.
- Pin for offline use on the field app; share with a contact who has consent.
- Visibility by role: price lists with MRP and MSP visible to Sales Execs and above; dealer transfer prices only in the dealer portal; dealers never see price lists with MSP or competitor sheets. **Clinical Apps must see clinical papers, training, demo videos, spec sheets and brochures** (the prototype hides everything from them; that is a prototype bug, not the design).

As built (menu "Library", `/library`; also a phone tab for Clinical Apps and dealers):

- **Items** have a type (lookup `library_type`), title, principal, product, languages (lookup `language`) and **versions**. Everyone opens the newest version; earlier ones stay listed with who uploaded them and what changed. The list shows type, version, principal, size, languages, update date and **downloads**, with type chips, a principal filter and a title search. Pinned items come first.
- **Kept by Admin, Marketing and Sales Support**: add (PDF, Office, video or image, up to `CRM_LIBRARY_MAX_MB`, 50 MB), new version, retire (hidden from everyone else; its shared links stop) and bring back. Keeping the Library is not a sales write, so Admin may do it.
- **Who sees what** (pure rules in `LibraryAccess`):
  - Sales Execs, RMs, the NSM, Finance and Purchase: every type except dealer price lists.
  - Dealers: brochures, spec sheets, clinical papers, demo videos, training and **dealer price lists** (transfer prices). Never price lists with MSP, competitor sheets or tender templates.
  - Clinical Apps, Demo Approver, Warehouse and Regulatory: brochures, spec sheets, clinical papers, demo videos and training.
  - An item outside a role's types cannot be opened even by its address.
- **Downloads** count each opening by a user or through a shared link. The phone's offline copy is not counted.
- **Pin for offline**: per user. The field app keeps each pinned file on the phone, fetching it again only when a newer version comes out, and keeps the Library page. Without signal, pinned items open; the rest say they need signal. Signing out clears it.
- **Share with a doctor**: brochures, spec sheets, clinical papers and demo videos only, and only to a doctor the user may see who has **consent on file for that channel** (WhatsApp or email) and a number or email. Sharing makes a link to that version that works for `CRM_LIBRARY_SHARE_DAYS` (14) days without sign-in. The user sends it from their own WhatsApp or email (a ready message opens WhatsApp or the mail app); sending through the WhatsApp Business API comes with messaging [D14]. Each share is listed on the item with how often it was opened: to the sharer for their own, to those who keep the Library for all.

### 23.7 Visit plans, clinical desk and dealer extras

- **Visit plans:** weekly plan by cluster and day, RM approval before Monday, plan vs actual. Clinical Apps have their own visit plans.
- **My clinical desk** (Clinical Apps): demos, training, post-installation and utilisation visits.
- **Dealer secondary sales:** what the dealer sold to hospitals; verified entries count toward schemes.
- **Dealer service requests:** raised to the Healthware service app, with engineer assignment and SLA tracking (integration to be confirmed with the service app owner).
- **Leads to Healthware:** capital-equipment leads registered by a dealer are routed to the Healthware Exec for that cluster.

As built (Clinical Apps):

- **Clinical visit plans** (`/clinical/visit-plans`): the Visit plans module of section 14, for Clinical Apps engineers. Their purposes are the lookup `clinical_purpose`: demo support, installation and training, post-installation visit, application support, workshop / CME, case support (Toumai). The plan goes to their RM; check-in, offline use and plan vs actual are as for Sales.
- **My clinical desk** (`/clinical`), for the engineer; their RM and the NSM can open an engineer's desk.
  - **Four figures**:
    - demos this month (and awaiting approval);
    - trainings (and refreshers or follow-ups due);
    - post-installation visits overdue (and sites tracked);
    - sites under 60% of expected cases.
  - **Calendar**: the engineer's visits from three days ago to ten ahead (done, missed, planned), and the demos assigned to them.
  - **Skills & training**:
    - the engineer's level per principal (Basic, Trained, Expert, Certified, with a note);
    - training at customer sites: scheduled or done, people trained, certificates. A refresher is due `training_refresher_months` (12) after a training, and a scheduled training past its date is overdue.
  - **Post-install**:
    - which units: **SAP's equipment cards (OINS), read live and read-only**, for capital equipment delivered in the last `clinical_installed_months` (24) to customers in the engineer's clusters. Spares, accessories, consumables and AMCs, which also have cards, are left out by their item group's name (`clinical_not_equipment_groups`; checked in HWPL's SAP).
    - the date: the CRM's installation report where there is one, else SAP's delivery date. SAP has no installation date; `U_INSTAL` is never set.
    - the visits owed: at `post_install_visit_days` (30, 90, 180) after that date. Completed "post-installation visit" activities at the site count in order, and the most overdue show first.
  - **Utilisation**: per unit (keyed by its SAP equipment card), the engineer sets the cases expected a month and logs the cases each month. Under 60% is flagged. SAP's counter fields on the equipment card are not used by HWPL (41 of 33,850 cards), so cases are logged in the CRM.
  - **Toumai**: the programmes the engineer is assigned to.
  - If SAP cannot be read, the desk says so and shows the rest.
- The two new numbers are settings on Admin's Settings tab.

### 23.8 Admin

Tabs: Users & territory, Discount bands / MSP, Approval matrix, Product catalog, Picklists, Settings, Messages (section 17), Audit log. Header tiles: users, hospitals (and unverified), doctors (and consent %), last SAP sync, audit entries. Every change writes an audit row (who, when, old, new).

As built (part 1, menu "Admin", `/admin`, Admin role only):

- **Header tiles**: active users (and switched off), hospitals (and not verified), doctors (and % with consent on any channel), last SAP sync (and syncs with errors), audit entries in the last 30 days.
- **Users & territory**:
  - search and filter by role and status;
  - **create** a user with name, work email, mobile (sign-in codes), role, manager, SAP sales employee code (or a dealer's SAP code), and territory: regions for an RM, clusters for a Sales Exec or Clinical Apps;
  - a **temporary password shown once** to Admin;
  - **edit** any of it, **switch off** (signed out everywhere, cannot sign in), and **new password** (shown once, signed out everywhere).

  Rules:
  - the hierarchy's (`crm:create-user`): an Exec, Clinical Apps or dealer reports to an RM, an RM to the NSM;
  - mobile and email are unique;
  - a dealer needs an active SAP customer of the Dealer group;
  - Admin cannot switch themselves off or change their own role;
  - a manager with active people under them is not switched off, nor given a role that cannot manage, until they are moved.
- **Picklists**: every lookup list, with its active count. A value can be renamed, reordered, retired (kept on the records that use it, no longer offered) and restored; new values are added with a code made from the label. **Fixed lists** (lead status, qualification, quotation category, forecast status, Library types) take no new values and retire none. Values the CRM's own rules use (e.g. next action "None", the visit activity types, the "Dealer" lead source) cannot be retired. `crm:seed-lookups` never undoes Admin's edits.
- **Audit log**: every Admin change (users, territory, passwords, picklists), with who, when, the action, the target and only the fields that changed (old → new). It is filterable by kind and by person. Passwords are never written, only that they changed.

As built (part 2):

- **Discount bands / MSP**: each principal's bands [D6], edited in place:
  - ascending limits, the last one optional ("above");
  - each band approved by the Sales Exec (none), the RM, Sales Support or the NSM;
  - shown as the rule the quote builder applies.

  Saving applies to quotations submitted from then on; those waiting keep their route. The MSP rule is shown with the RM's limit [D4], which is a setting. MSP itself stays SAP's [D23].
- **Approval matrix**: who approves what, as the CRM applies it now, with the live limits, and a link to where each is set: quotations (bands, below MSP, beyond the RM's limit, forwarded), new customers, credit hold, dealer orders, demos, tender go / no-go, week plans. The routing follows the spec; only its limits are settings. The prototype let Admin pick any approver per document; the spec's routing is fixed.
- **Product catalog**: the SAP item copy with MRP, MSP (read-only; flagged when SAP has none) and the MSP gap. The **GST rate** (only rates SAP has a tax code for) and **product category**, which the CRM owns, are edited here. It filters to items without MSP, GST rate or category. Changes apply to new quotation versions.
- **Settings** (table `app_settings`): business values Admin may change without a deploy:
  - the RM's MSP limit;
  - quotation validity;
  - the credit-hold days and the PO / PI tolerance;
  - demo lead and cooling days;
  - the robotic advance;
  - the dealer service response time;
  - the tender NSM limit and reminder days;
  - the travel rate;
  - the Library share days and file size.

  Each overrides its `config/crm.php` default for every request (the queue worker picks it up when it restarts) and can be set back to the default. Connection settings (SAP, warehouses, price lists, customer groups) stay in the server's `.env`.
- Every change on these tabs is audited.

## 24. Where the prototype and the requirements differ

The prototype is accepted for screens and scope. Where it shows **less** than HWPL's written requirements, we build the requirement inside the prototype's layout. These are the known cases; each is listed in the pull request that builds it.

| # | Topic | Prototype | Requirements v3 | We build |
|---|---|---|---|---|
| G1 | Robotic stages | "Robotic R1–R5" are after-sale programme steps (section 23.5) | sales stages C1–C5 with the robotic report fields (section 7.4) | **both**: C1–C5 on the opportunity's robotic tab; R1–R5 in the Toumai programme once C5 is reached |
| G2 | Forecast | one status per opportunity; month chosen by the user | status per quotation line; month set by the latest document (section 10) | per-line status and the month rule, in the prototype's forecast screen (Exec commit, RM override, by month × status) |
| G3 | BOM per prospect | not shown | BOM lines with quantity on each opportunity, tracked across versions | BOM lines on the opportunity and report R12 |
| G4 | Customer creation | not shown | lead BP → customer BP with GSTIN, PAN and Finance approval (section 8.2) | as section 8.2 |
| G5 | Travel expenditure | not shown | in dashboards and reports | from visit check-in distance (decision D12), report R23 |
| G6 | AMC and warranty renewals | not shown | report R27 | report R27 |
| G7 | Reports | 8 report tabs (pipeline by stage/region, sales vs target, discount & approval TAT, demo conversion, tender win rate, doctor engagement/KOL, AR ageing, visit compliance) | 27 reports (section 16) | all 27 plus the prototype's tender win rate, doctor engagement and visit compliance |
| G8 | Robotic close | not shown | C5 needs PO and 10% advance in SAP | as section 7.4 |

Prototype bugs not to copy: Clinical Apps see an empty library (section 23.6); the field app requests a missing `hw-data.js`; numbers must always use Indian digit grouping (10,000 not 10000); singular/plural agreement ("1 installed site").
