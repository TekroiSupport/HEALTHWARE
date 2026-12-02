# Rules for every Claude Code session in this repository

Read `docs/SPEC.md` before writing code. The section numbers below refer to it. HWPL's own documents are in `docs/source/`.

1. **Reads are SQL, writes are Service Layer.** Never write to a SAP table. Never call Service Layer from a controller: every posting is a job inserted into `crm_queue` (section 6) and only the queue worker talks to Service Layer.
2. **Bind every SQL parameter.** No string concatenation into SQL, ever. Every SAP table read uses `WITH (NOLOCK)`. Every list has `TOP`.
3. **Data scope and roles live in the API.** Scope comes from the logged-in user, never from the request (section 3.2). GM and item cost are removed from responses for every role except NSM. MSP never appears on a printed quotation. Every sales write endpoint rejects the Admin role with 403 before validation (section 3.4).
4. **Business rules are pure functions** in `app/Domain/` with unit tests covering every branch: discount bands, MSP routing, forecast month, demo availability, stage gates, status transitions, duplicate matching, data scope (section 21). No SAP or database access inside them.
5. **One payload mapper per SAP document** in `app/Sap/Payloads/`, each with a snapshot test. Screens never build payloads.
6. **Every document carries `U_CRMUUID`**; check for it by SQL before posting.
7. **New UDF/UDT needed?** Add it to `sap-setup/manifest.json` and section 19. Never assume it exists.
8. **Dropdowns, not free text.** Standardised fields use the lookup master (section 4.4). Free text only in Remarks.
9. **AI drafts, people decide.** No AI output approves, prices, routes or posts anything (section 1).
10. **One module per branch, one pull request per module** (section 22). Do not touch files outside your module except routes and the navigation entry. Do not change `deploy/`, `.github/`, `docs/source/` or `CLAUDE.md` unless the task says so.
11. The pull request description lists exactly the files changed and the tests added. Do not claim work that is not in the diff.
12. No secrets in the repo. New settings go to `.env.example` with a dummy value.
13. UI wording follows HWPL's terms and the prototype: "Lead", "Opportunity", "Quotation", "Proforma Invoice", "Not yet posted". No SAP object codes or field names on user screens.
14. A decision marked **[decision]** in the spec follows the default in section 18. If your work depends on one, say so in the pull request.
