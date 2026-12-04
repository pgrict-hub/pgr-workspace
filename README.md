# OG Workspace — Office of the Governor

PHP 8.1+ · SQL Server (SQLSRV extension) · Vue 3 (bundled, no build step) · IIS.

## Deployment policy
Drop the folder directly into wwwroot. **No IIS, web.config or php.ini changes.** All settings live in `connection.php`.
- Letters and attachments are stored **in SQL Server**, not on disk — no folders or permissions to set up.
- Large scans are sent by the browser in small parts that fit the server's existing upload limit, so letters up to 15 MB work on default PHP settings.

## Install / update
0. **Coming from OG_5?** If the database already has Assistance tables from the first version, run `database/000_reset_assistance.sql` first (pre-launch only — it deletes the old test Assistance data, not users).
   **Fresh start (clear all Assistance records):** run `database/000_clear_assistance_records.sql`. It deletes every request, item, voucher, letter/file, Assistance activity entry and the running reference numbers (the next request becomes OG-AR-YYYY-0001). Users, roles and signatories are kept. Budgets are kept too, unless you change `@ClearBudgets = 0` to `1` at the top. This cannot be undone — back up first if unsure.
1. **Database** — in SQL Server Management Studio, on the OG database, run in order:
   - `database/001_og_core.sql` — users, sign-in limits, audit log
   - `database/002_og_assistance.sql` — Assistance Requests (requests, vouchers, budget, letters, settings)
   Both are safe to re-run, and 002 upgrades tables created by an earlier OG_6 build.
2. **Connection** — copy `connection.sample.php` to `connection.php` and fill in the values. Never share `connection.php`.
3. **Copy the files** into wwwroot (replace the old OG files; keep your `connection.php`).
4. **Check** — open `setup_check.php` (as a Super Admin, or on the server via `http://localhost/…/setup_check.php`). Everything should show ✓.
5. **First sign-in** — HRMIS account `pgr.gov.admin` becomes the first Super Admin. Then, in **Users & access**, give people their Assistance role:
   - **Staff** — receives letters, records requests, issues vouchers, prints forms, marks releases
   - **Approver** — the Governor, or her Executive Assistant approving *for the Governor*
   - **Viewer** — read-only
6. In **Budget & vouchers**, enter this year's budget. In **Forms & signatories**, type the signatory names.

## How the assistance budget works
- One lump-sum budget per fiscal year (+ recorded adjustments).
- **Approval does not deduct.** It shows as "approved, no voucher yet".
- **Issuing a voucher deducts** its amount from the budget of the year it was issued — whether or not it has been processed.
- **Cancelling a voucher returns** its amount to the budget.
- **Released** is marked from the Treasurer's list; it does not change the remaining budget.
- A voucher can never exceed the approved amount left, or the remaining budget.

## Forms
The **Obligation Request (Annex A)**, **Disbursement Voucher (Appendix 31)** and **Purchase Request (SF No. 59)** follow the Office's own formats (redrawn: one font, seal on each, one A4 page). The market scoping sheet is still generic. (Approval memo and PPMP were removed — not needed.)
The **Payee / recipient** on the request (blank = the requesting party) is the name printed on the forms and pre-filled on vouchers.
Signatories: box **A** of the ObR and DV is the **Governor**; the **Received Payment** name on the DV is left blank (the person receiving signs and prints their name).
**Purpose / event** on the request is for the record. **Particulars** (below it) is what prints on the ObR and DV: the grey opening words are fixed and change with the type —
financial: *"To obligate the amount for financial assistance to …"* (ObR) / *"Payment of financial assistance to …"* (DV);
in-kind: *"To obligate the amount for the purchase of in-kind assistance for …"* / *"Payment for the purchase of in-kind assistance for …"* — staff type the rest.
**In-kind: the payee is always blank** — on the request, the vouchers, the ObR and the DV (the supplier is written in by hand). The payee box is hidden for in-kind requests.
**Editing the forms** (request → Print forms → *Edit form details*, before or after printing):
- ObR — staff: payee, office, address, particulars · DV — staff: payee, address, particulars · approver only: the amount (not lower than the vouchers already issued).
- PR — staff: item no., unit, description · approver only: quantity and unit cost (the total is computed). Rows staff add start at 1 × ₱0.00 until the approver prices them.
- Every change is recorded in the request's history; clearing a field returns it to the default.
Layouts live in `assistance/templates/` — one file per form (`obr.php`, `dv.php`, `pr.php`, `market.php`). ObR, DV and PR numbers are left blank.

## Staff tabs
**Approved** (badge = approved requests still waiting for a voucher): issue the voucher and open the forms from the row. **Processing**: vouchers issued — see DV nos., issue dates and what is not yet released; **Mark released** from the row. **Completed**: released and closed.
Each tab sorts by any column title (click again to reverse) or the *Sort* menu; **Export** downloads exactly what the tab shows, in the same order.

## Troubleshooting
- **Updates add their own database columns.** On first use after an update, OG adds any missing column/table itself. If the database account is not allowed to (no ALTER permission), OG says exactly what is missing — then run `database/002_og_assistance.sql` again.
- **"The database operation could not be completed. Reference …"** — open `setup_check.php` (as a Super Admin, or on the server via `http://localhost/…/setup_check.php`). It lists every missing table, column or permission with the fix.
- To see SQL Server's exact message on screen while testing, add `'show_database_errors' => true,` to `connection.php`. Turn it off before going live.
- The same message is always written to the PHP error log with the reference number.

## Tests
`php tests/assistance_test.php` — money, reference numbers, repeat-requester matching, amount in words, voucher limits, status rules, and the home-page summary. No database needed.

## Import (existing records)
**Assistance → Import records** reads an .xlsx or .csv with the OG import columns (the converted file's sheet "Import"). The file is read in the browser — no server settings needed (current Chrome/Edge).
- Each row is checked like a normal form. Good rows are saved; the others are listed with the reason (downloadable).
- Importing the same file again skips rows already imported — fix the listed rows and re-import.
- Completed rows with an approved amount get one voucher marked released, deducted from that year's budget, so **enter the budget before importing**.
- An "Approved" row without an amount is imported as "For approval".

## Export
**Requests → Export** (and the Export on the Approved / Processing / Completed tabs) downloads the requests shown — same filters and same sort as the screen — as a CSV file that opens in Excel. **Budget & vouchers → Export** does the same for vouchers. Every export is recorded in Activity.

## Deleting a request (Super Admin only)
Open the request → **Delete**. Type the reference number and a reason. The request, its items, files and vouchers are removed permanently (any issued voucher amounts return to the budget). Activity keeps a record of what was deleted, by whom and why.

## Tracking number
Typed by staff for now (New request form, or **Add / Edit** on any request). It is searchable, printed on the forms next to the OG reference, and each number can be used on only one request.

## Look, type and reading preferences (v3.7)
- **One token file** — `assets/tokens.css` holds every colour, size, radius and motion value. It is loaded first on every page (workspace, sign-in, setup check, public booking, DMTS tracking); `workspace.css`, `book/book.css` and `compat/track.css` only use the variables. Change a colour once, it changes everywhere.
- **Official colours** — teal is the only action colour; baby blue is for surfaces (sidebar, selected rows, available days on calendars); grays are warmed toward teal so text, lines and panels read as one material.
- **Typeface** — Atkinson Hyperlegible Next (Braille Institute, SIL OFL), self-hosted in `assets/fonts/` and served by `assets/font.php` (no web.config change). Falls back to Segoe UI. Base text is 15 px; all numbers, codes and amounts use tabular figures. Secondary text now meets WCAG AA (4.5:1) on every surface.
- **Reading preferences** — *My profile → Reading preferences*: Standard / Comfortable (larger) text and Atkinson / Segoe UI / System typeface. Saved per device (browser), applied before the page paints.
- **Motion** — one duration/easing for the whole system; everything respects the operating system's *reduce motion* setting.

## Home = feed + checklist (v3.8)
The home page is a **feed**: one post per request that is moving, newest action first, with the actions right on the post (*Issue voucher*, *Review and decide*, *Approve*, *Mark released*…). Under each post a **step strip** shows where the request is — Letter received → Approval (Governor) → Issue voucher → Released (Treasurer); done steps are teal, the next step is baby blue and names who it is waiting on ("Issue voucher · you", "Approval · Governor"). Posts that are yours to act on have a teal outline.
- **Needs me / Everything / Facilities** filter the feed. *Everything* also shows recent activity.
- The right rail is **Your lists today** (steps left, split into yours and waiting-on-others; each row opens the matching list), the **budget**, *New request*, *Record a booking* and the public-page state.
- **Top bar, upper right**: the signed-in person (click = My profile) and **Sign out**. **Sidebar**: *Feed* and *My lists* come first, then the modules. On phones a bottom tab bar (Feed · Donations · Facilities · Menu) replaces the sidebar.
- The old home KPIs and charts moved: budget and monthly vouchers → *Budget & vouchers*; municipalities → *All requests* filters; facility counts → the feed and lists.

## Job Orders — several names, typed offices (v3.10.1)
- **New job order** takes several names at once (pick from Personnel, or type a new name and press Enter). Everyone gets the same position, offices, period and remarks, but **one job order each** — separate temporary numbers, control numbers and PDFs. A typed new name gets a basic profile, completed later in Personnel (an existing person with the same name is reused).
- Before saving, anyone who already has a draft, pending or signed order overlapping the dates is listed; remove the name or tick "Create anyway".
- **Position**: Support Staff and Laborer are one click; any other position can still be typed. Same position for the whole batch.
- **Charged to (fund office)** and **Report to (office)** are typed. What you type is what prints. When the text is an office name or starts with its code ("OG MOOE"), the order stays linked to that office (filters, DTR & AR, codes in lists); otherwise it shows "Not linked to an office" and prints as typed. Station / unit and Specific fund stay as before.
- Database: OG adds the two text fields itself the first time Job Orders opens; `database/006_og_joborders_typed_offices.sql` does the same by hand if needed.

## Job Orders (v3.9)
A third module: the job orders of the whole Provincial Government, numbered by the Office of the Governor in one series per year.
- **Roles** (Users & access → Job Orders): *JO staff* draft orders, keep personnel profiles and the DTR / AR record, manage offices and the import; *Approver* (the Governor, or the EA on her instructions) approves — approval assigns the next control number, generates the PDF from the Office's letter layout and signs it; *Viewer* reads.
- **Flow**: Draft (`TMP-2026-00001`) → *For approval* → **Approve** (one or a batch; the date on the order can be changed before approving) → *Signed*. Cancel / end early / renew afterwards; reasons go in confidential remarks (staff, approvers and Super Admins only).
- **PNPKI**: Settings → upload the Governor's `.p12` and its password (Super Admin). Stored encrypted (key derived from connection.php; add `'jo_secret' => '…'` there for an independent key *before* uploading). Approving then signs automatically — no PIN, as decided; every signing is logged with the certificate serial. Without a certificate, orders are numbered and generated with the signature *pending*; one button signs them once the certificate is in. A `.p12` packed with legacy ciphers is refused with re-export instructions; a PEM bundle is also accepted. Optional PNG of the handwritten signature is drawn above the name.
- **Offices** come from `MasterList.dbo.OfficeMainCat` (Settings → Sync); stations/units and specific funds are editable lists under each office. Positions grow from issued orders. Addresses use the PSGC tables of the `philippines` database when reachable (`masterlist_database` / `psgc_database` in connection.php override the names).
- **Personnel**: one profile per person across years; Landbank account encrypted, shown masked, reveal logged (JO staff, approvers, Super Admins). Photo and ID scan stored in SQL.
- **DTR & AR**: on the 1st, every OG-charged person with an active signed order gets a row; staff tap *Received*, the date and name are recorded. Opens itself on first use in a new month; `joborders/cron.php?key=…` (Settings) for a scheduled run.
- **Import**: Settings → upload `JO_Database.xlsx`, choose the year, *Check the file*, then *Import*. Reads every sheet, fixes `01000`-style numbers, flags duplicates, maps REMARKS to status / signature mode, keeps OFFICE text as station under the matched office, imports DTR "ok" marks for OG-charged rows. Once per year, on an empty year.
- Tables `dbo.OGJO_*` are created automatically the first time a Job Orders role is granted or the module is opened. `lib/tcpdf/` (TCPDF 6.11.4, LGPL) is bundled for the PDF and the signature.

## Facility Scheduler — payment first (v3.10)
- **Private events** (Civic, Religious, Sports): *New requests* → staff check the schedule and **Endorse for payment** (they type the amount) → the requester gets the booking slip and pays at the Treasurer within the payment hours (unpaid → released) → staff **Record payment** (OR no., OR date, amount paid) → *For approval* → the **EA approves the use** → Approved · confirmed, permit emailed.
- **Government functions**: *New requests* → the EA approves directly (no payment).
- The EA can decline at any step before approval; a booking declined after payment is flagged for refund (handled by the Treasurer's Office).
- The public calendar shows "On hold" until the EA approves; "Not available" after.
- Database: OG adds the new status and columns itself the first time the Facility Scheduler opens. If it says it could not, run `database/005_og_facilities_payment_first.sql`.

## Facility Scheduler — same-day booking
Public requests (and reschedule requests) may start **the same day**, as long as the start time has not passed yet; the old one-day lead time is gone. The booking page offers today as the first bookable day and, when today is picked, suggests the next quarter hour as the start. Cancellation / reschedule requests still close the day before the event.

## Facility Scheduler — opening the public booking page
The public page (`book/`) is **closed by default**. Staff, Approvers and Super Admins open it in **Facility Scheduler → Settings → "Accept bookings from the public"**, then **Save settings**.
- **Closed** — visitors see "Bookings are not open online yet" with the office contact; the server refuses new requests and letter uploads (HTTP 403). **Tracking, emailed confirmation links and cancellation / reschedule requests keep working**, and staff can still record bookings over the counter.
- **Open** — the page works as before.
- Every change is written to the Facility Scheduler activity log (*Opened / Closed the public booking page*, by whom, when). The current state shows as a *Public page: Open / Closed* pill in the sidebar and on the calendar.
- Stored as the `public_open` row of `dbo.OGFB_Settings` — created automatically on first save; no SQL script to run.

## Phase 2
- Fill the tracking number automatically from the document tracking system.
