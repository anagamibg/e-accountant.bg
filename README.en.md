# e-accountant.bg

A client portal for the accounting firm Anagami. Accountants keep working in
Плюс Минус and Микроинвест, export the usual reports to Excel, and upload
them here. Customers sign in and read their own figures as dashboards,
around the clock, without anyone keeping a second set of books.

Customers can only read. Every number on screen traces back to a file an
accountant uploaded and explicitly published.

---

## Contents

- [What the product does](#what-the-product-does)
- [Getting started](#getting-started)
- [Architecture](#architecture)
- [Database](#database)
- [The import pipeline](#the-import-pipeline)
- [The document folder](#the-document-folder)
- [How the figures are calculated](#how-the-figures-are-calculated)
- [Roles and access](#roles-and-access)
- [Finding your way around](#finding-your-way-around)
- [Languages](#languages)
- [Email](#email)
- [The commercial register](#the-commercial-register)
- [Platform settings](#platform-settings)
- [Scheduled work](#scheduled-work)
- [Testing](#testing)
- [Deployment](#deployment)
- [Further reading](#further-reading)

---

## What the product does

Three kinds of account use the portal.

**Clients** open one of their companies and see an overview with headline
figures and charts, the trial balance down to the analytic level, a
searchable list of individual postings, their customers and suppliers, and
the reports behind it all. They also have a folder of their own: the month's
invoices, till reports and contracts go up there for the accountant, with a
note attached where one is needed.

**Accountants** see the companies assigned to them, how complete each one's
data is month by month, and the upload workflow: drop up to three files,
pick the reporting month, review what the portal read, publish. They read the
customer's document folder from the same screen the customer files it on, and
take a month out of it as one archive. A new company is entered by its
identifier alone — the name, seat and representative are read from the
commercial register and stay editable.

**The superadmin** administers the platform: accounts, companies, who may
see which figures, usage statistics, the audit trail, the mail log and the
platform settings.

Nothing is published by accident. An upload is parsed into staging rows and
checked before anybody outside the firm can see it.

---

## Getting started

Requirements: PHP 8.4 or newer with `bcmath`, `gd`, `intl`, `mbstring` and
`zip`; Node 22; Composer; MySQL 8 or MariaDB 11.

```bash
git clone https://github.com/anagamibg/e-accountant.bg.git
cd e-accountant.bg
composer install
npm install
cp .env.example .env
php artisan key:generate
mysql -uroot -e "CREATE DATABASE e_accountant CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php artisan migrate
npm run build
```

Create the first account and print its password link:

```bash
php artisan app:make-superadmin you@example.com --print-link
```

Run the application:

```bash
composer dev
```

To try the import pipeline against real exports, point the development-only
demo command at a folder of spreadsheets. It creates a company, an accountant
and a client, then uploads and publishes everything in the folder:

```bash
php artisan demo:import "./демо импорт" --company="ДЕМО ФИРМА ЕООД" --eik=999999999 --year=2026 --month=6
```

---

## Architecture

| Layer              | Choice                            | Why                                                                            |
| ------------------ | --------------------------------- | ------------------------------------------------------------------------------ |
| Framework          | Laravel 13                        | The hosting is PHP and MariaDB, and the team already runs Laravel elsewhere    |
| Auth               | Laravel Fortify                   | Sign-in, password reset and TOTP two-factor without writing them again         |
| Frontend           | Inertia 3 + React 19 + TypeScript | Single-page feel with no separate API or Node process in production            |
| Styling            | Tailwind CSS 4 + shadcn/ui, Onest | Brand colour `#1760d9` as a design token, light and dark                       |
| Charts             | Recharts                          | Responsive, and the same components serve every screen size                    |
| Spreadsheets       | PhpSpreadsheet 5                  | Reads the BIFF `.xls` the Bulgarian packages still emit                        |
| Print-outs         | smalot/pdfparser 2                | Pure PHP; the host has no poppler and cannot get one                           |
| Audit              | spatie/laravel-activitylog        | Who did what, without hand-rolled logging                                      |
| Queue and sessions | `database` driver                 | The host has cron but no supervised worker                                     |
| Cache              | `file` driver                     | A dozen reads to draw one dashboard, off a database shared with other sites    |
| Tests              | PHPUnit against MariaDB           | Decimals and the date and string functions the aggregates use differ on sqlite |

### Where things live

```
app/
├── Enums/                 UserRole, CompanyRole, ReportType, ImportStatus, SourceSystem, DocumentType
├── Imports/
│   ├── Contracts/         ReportParser — the seam for another accounting package
│   ├── Parsers/PlusMinus/ TrialBalance, AnalyticalBalance, Ledger
│   ├── Parsers/Printed/   TrialBalance, from a PDF print-out
│   ├── Support/           Grid, ReportReader, SpreadsheetReader, PdfReader, Value
│   ├── Validation/        ImportChecks — what the preview screen shows
│   └── ParserRegistry     Recognises a file from its first rows
├── Services/
│   ├── ActiveDataQuery    The only way published data is read
│   ├── CommercialRegister Fills a new company in from its identifier
│   ├── DashboardMetrics   Every figure on a client dashboard
│   ├── DocumentLibrary    The customer's own documents, filed by month
│   ├── ImportService      store → parse → confirm, and delete
│   └── SupersedeService   Keeps one version of each period live
├── Support/               Period, AccountGroups, Turnovers, Platform, Emails, Area
├── Policies/              Company, Import, Document, User
└── Http/Controllers/
    ├── Client/            The customer's screens
    ├── Staff/             Company and upload screens, in both staff areas
    └── Superadmin/        Platform administration

resources/js/
├── pages/{client,staff,superadmin,auth,settings}/
├── components/dashboard/  Metric cards, charts, period picker, coverage grid
└── lib/                   i18n and number/date formatting

lang/{en,bg}.json          One dictionary, read by both PHP and React
```

### Two rules worth knowing before changing anything

**Published data is read through `ActiveDataQuery` only.** It is what keeps
superseded rows, unconfirmed uploads and failed parses out of a client's
figures. A query that reaches around it will eventually show someone the
wrong number.

**Aggregates are cached under `companies.data_version`.** Publishing or
deleting an import increments that counter, which invalidates everything
derived from the old data without any explicit cache clearing.

---

## Database

```
users                     id, name, email, password, role, locale, is_active,
                          two_factor_*, invited_at, last_login_at, last_login_ip,
                          soft deletes
companies                 id, name, eik (unique), vat_number, city, address, mol,
                          notes, is_active, data_version, closing_account_prefixes,
                          soft deletes
company_user              company_id, user_id, role_in_company (client|accountant)

imports                   id, company_id, uploaded_by, source_system, report_type,
                          status, period_year, period_month, period_from, period_to,
                          detected_company_name, detected_eik, currency,
                          original_filename, file_path, file_size, file_hash,
                          parser_version, row_count, summary, header_map,
                          error_message, superseded_by_id, imported_at

accounts                  id, company_id, code, name, class — unique(company, code)
trial_balance_lines       import_id, company_id, account_code, account_name,
                          opening/turnover/closing debit and credit
analytical_balance_lines  the same, plus analytic_path, analytic_levels,
                          analytic_group, analytic_name
ledger_entries            import_id, company_id, superseded_by_import_id,
                          account_code, entry_date, doc_type, doc_number,
                          qty_*, contra_account_code, contra_analytic,
                          leading_analytic, comment, debit, credit,
                          running_balance, row_no

documents                 id, company_id, uploaded_by, type, period_year,
                          period_month, original_filename, file_path, file_size,
                          file_hash, mime_type, note

notification_logs         who was mailed what, and whether it went out
settings                  key/value platform settings
activity_log              the audit trail
```

Money is `decimal(16,2)` and quantities `decimal(16,3)`. `ledger_entries`
carries composite indexes on `(company_id, entry_date, account_code)`,
`(company_id, account_code, entry_date)` and `(company_id, doc_type)`. The
search box is not one of them: it matches with a leading wildcard, which no
index can serve, and it is already narrowed to one company and one date range
before it runs.

### Periods, and why they are the hard part

The two shapes of data behave differently and the difference decides most of
the code.

A **trial balance is a snapshot**. It states balances as of the end of the
period printed in its header, so it is only meaningful for the month it
actually covers. Uploading a newer file for the same period retires the old
one wholesale.

The **chronological ledger carries a date on every row**, so any date range
can be aggregated from it directly. A six-month file may partly overlap an
earlier upload, so the ledger is retired row by row: rows inside the new
file's range get `superseded_by_import_id` and stop counting, while staying
in the database so the original upload remains downloadable and auditable.

Deleting an import is only allowed for the newest one in its chain, which
restores the previous state exactly.

---

## The import pipeline

```
upload ──► sniff (first 30 rows)  ──► parse ──► preview ──► publish
           recognises the report        stages       checks     supersedes,
           and reads its header         rows                    notifies
```

**Sniff** reads only the first rows behind a read filter, so identifying a
file is cheap enough to run while the accountant waits. It yields the report
type, the company name and identifier, the period and the currency.

A report arrives as a spreadsheet (`.xls`, `.xlsx`, `.csv`) or as a PDF
print-out, and which one is decided by the file's own signature rather than by
its extension — packages are known to save an HTML table as `.xls`. Either way
the reader hands the parsers the same rectangular grid, so no parser knows or
cares which it was. See [Reading a PDF](#reading-a-pdf).

**Parse** reads the whole sheet. Files under 2 MB are parsed inline; anything
larger goes to the queue, where the CLI memory limit applies and the preview
screen polls until it is ready. Re-parsing is safe: rows for the import are
removed first, so fixing a parser and re-running is a single command.

**Preview** shows what the portal read next to what the report prints about
itself, plus these checks:

| Check                                         | Effect                                |
| --------------------------------------------- | ------------------------------------- |
| Company identifier matches the company        | Blocking                              |
| Debit equals credit                           | Blocking, except for analytic reports |
| Rows add up to the printed total              | Blocking                              |
| Company name matches                          | Warning                               |
| An identical file was already published       | Warning                               |
| The file's period matches the reporting month | Warning                               |
| A ledger covers whole months                  | Warning                               |
| The report states no currency                 | Warning                               |
| Ledger reconciles with the trial balance      | Warning                               |
| Which accounts an analytic export covers      | Informational                         |

The analytic trial balance is exempt from the balance check because it is
normally exported for a hand-picked set of accounts, so its two sides are not
expected to agree.

**Publish** is a short transaction: flip the status, retire what it replaces,
record any new accounts, bump the data version, and queue the client's email.

### Supporting another accounting package

Implement `App\Imports\Contracts\ReportParser` and register it in
`ParserRegistry`. The interface takes the first rows for recognition and the
whole grid for parsing, and returns rows plus the totals the report prints
itself. Nothing else in the pipeline changes.

Микроинвест parsers are not written yet: they are waiting on sample exports.
The reader already handles the shapes that package tends to produce, namely
HTML tables saved with an `.xls` extension and Windows-1251 CSV.

### Reading a PDF

Some packages give the accountant a print-out and nothing else. A PDF has no
cells: it is a list of strings, each placed at a coordinate.
`App\Imports\Support\PdfReader` rebuilds the table from those coordinates,
and each step leans on a property of printed reports rather than on anything
specific to one program:

1. **Lines.** Strings whose baselines are within three points of each other
   are on the same printed line. They are not identical — a report writer
   nudges each column's baseline, so one row arrives spread over about a
   point.
2. **Cells.** Strings placed by the same text operator are one cell. That is
   how a wrapped column heading arrives as several words at one coordinate.
3. **Columns.** Amounts are printed right-aligned, so a column cannot be
   recognised from where its text begins. Instead the shape that accounts for
   the most text on the page is taken to be the table's, its columns are
   measured from the lines that have it, and every other string is assigned to
   the nearest. Counting lines rather than text would not do: a report with
   many long account names has more wrapped lines than data rows, and would be
   read as a single-column document.

What the reader cannot supply, the parser must handle: a printed line is not a
row, because a long account name wraps onto lines that carry nothing else, and
a page number or the space left for signatures looks much like a line of the
table. `App\Imports\Parsers\Printed\TrialBalanceParser` joins the wrapped
names and ignores the furniture.

Two things a print-out does not state, and the preview says so rather than
guessing quietly:

- **No company identifier.** The upload warns, and the accountant confirms the
  company themselves.
- **No currency.** It is taken from the period against
  `accounting.euro_from`, and the upload says which was assumed.

The source system of such a report is recorded as `other`, shown as "Друга
програма". Several Bulgarian packages print the same trial balance through the
same report writer, so naming one of them on the evidence of a layout would be
a guess put in front of the accountant.

A PDF with no text layer — a scan — is refused with a message saying so,
which is more use than reporting the report as unrecognised.

---

## The document folder

The other direction: the customer's own paperwork, on its way in. A client
uploads invoices, till reports, receipts, contracts and employment contracts
for a month; the accountant reads them from the same screen, takes one file
or a whole month as a zip, and both sides see one folder.

Nothing here is parsed. A document is a file kept for the accountant to work
from, which is why it is a table of its own rather than another kind of
import: an import has a lifecycle — parsed, published, superseded, and
figures that depend on it — and a document has none of that.

- **Filed by month, on disk as well as in the database.**
  `companies/{id}/documents/{year}/{month}/` holds the files, so a folder
  lifted off the server is still organised without the portal to read it.
- **Colour says what the paperwork is** — an invoice is blue, a contract
  green, a till report violet — while the icon's shape says what the file
  is, so the two never compete for the same glyph. A folder carries the same
  colours as dots, which is how a month of invoices and a mixed one are told
  apart before either is opened. The map is `resources/js/lib/tone.ts`.
- **Reading and filing are two screens.** The folder is for finding a file,
  which is what most visits are for; the upload form lives behind a button
  and carries the open folder with it, so filing something while looking at
  August files it for August.
- **Read as folders**: a year, then a month, then the documents. The open
  folder is a query string rather than page state, so a month can be linked
  to and reloaded, and only that month's rows are sent — the folders
  themselves come from one grouped count. A folder exists because documents
  are in it, so an empty one is never drawn, and deleting the last file in a
  month moves the reader up to the nearest folder that still holds
  something.
- **The stored name is random; the customer's name is kept in the row** and
  put back on download. A filename arrives from a browser and must never
  decide a path.
- **Who may do what** is `CompanyPolicy::uploadDocuments` — anyone attached
  to the company, customer or accountant, unlike `upload`, which is only for
  the accountant, because what becomes figures is their responsibility. A
  customer may delete what they filed themselves, since the usual reason is
  that the wrong file went up a minute ago; the accountant may delete any.
- **One mail per upload**, to the company's accountants, not one per file.
- **An archive of a single month is flat** — the month is already in the
  file's name — and a wider one keeps a directory per month. Two files of the
  same name both survive it, the second as `invoice (2).pdf`.

Limits live in `config/accounting.php` under `documents`. `max_total_kb` is
checked in the browser before anything is sent: PHP rejects a request over
`post_max_size` before the application sees it, and what comes back then is an
empty form and no explanation.

The years both upload forms offer — this one and the accountant's — come from
`Period::selectableYears()`, counted from today under `accounting.periods`:
four ahead, because a lease or an employment contract is filed for a year that
has not started, and five back, because a new customer arrives with the last
few years of paperwork. The validation rules accept exactly what the forms
offer, so the two can never disagree.

---

## How the figures are calculated

Two sources, in this order: the trial balance the accountant published for the
period, because it is the figure they signed off on; then the ledger, which
carries a date on every row and so answers any date range. Some customers have
nothing but trial balances, and the dashboards work from those alone.

- **Revenue** is the credit turnover of group 70, **expenses** the debit
  turnover of groups 60 and 62. The expenses card includes financial expenses,
  so revenue minus expenses equals the result exactly as printed.
- **The two sources are added up differently**, and `App\Support\Turnovers`
  is where that lives. A ledger posting carries its contra account, so closing
  entries are filtered out by the query and the two sides are netted — a
  correction posted on the opposite side must reduce the figure. A trial
  balance has no contra accounts: closing the year's revenue into the result
  appears there as a debit turnover on a revenue account, indistinguishable
  from a correction, so only the side the group naturally sits on is counted.
  Netting would cancel a December or full-year report down to nothing. For any
  period without closing entries the two rules agree.
- **Both are also shown split by economic element**, which is the third digit
  of the code: materials, external services, depreciation, wages, social
  security on one side; production, goods and services on the other. Every
  sub-account folds onto it, so the bars add up to the card above them. It is
  the answer to "where did the money go" that a list of analytic values such
  as `СОФТ.УСЛУГИ` does not give — a month can look as if it earned nothing
  while the expense that took it is the owner's own salary or a depreciation
  charge no document ever passed through their hands.
- **Closing entries are excluded from the ledger.** Postings whose contra
  account starts with a closing prefix (`12` by default, configurable per
  company) are left out, otherwise booking revenue to retained earnings would
  erase the year.
- **Every posting appears twice** in the source report, once under its own
  account and once under the contra account, so aggregates always group by
  the block's account code.
- **A month can be differenced out of two cumulative reports.** Accountants
  often export a report from the start of the year to the end of each month;
  February's own turnover is the February report minus the January one, and
  `ActiveDataQuery::snapshotTurnovers()` does that when no report covers the
  month exactly.
- **An analytic level is part of the account code.** Packages print `401/1`
  and `601/2/2`, and the code is stored as printed so that two sub-accounts
  never collapse into one. For matching against the national chart the
  separator is dropped, because one package prints `4531` where another prints
  `453/1` and it is the same VAT account — see `App\Support\AccountGroups`.
- **Balances** come from the trial balance snapshot when one covers the
  requested month. Otherwise they are accumulated from the ledger and the
  screen says plainly which date they are as of.
- **Currency belongs to the import.** Bulgaria adopted the euro on 1 January
  2026, so older periods are in leva. Figures are never summed across
  currencies.
- Floating point noise below half a cent is treated as zero. Exports routinely
  contain values such as `-2.8e-14` where the correct figure is zero.

---

## Roles and access

Each account has one global role, and access to individual companies is
granted separately.

|                                       | Superadmin | Accountant | Client   |
| ------------------------------------- | ---------- | ---------- | -------- |
| Administer accounts and assignments   | ✓          |            |          |
| Usage statistics, audit log, mail log | ✓          |            |          |
| See a company                         | any        | assigned   | assigned |
| Upload and publish                    | ✓          | assigned   |          |
| Read the dashboards                   | ✓          | assigned   | assigned |
| Sign in as another user               | ✓          |            |          |

`Company::visibleTo()` is the single entry point for company visibility, and
policies guard every route that takes a company or an import. A superadmin
passes through `Gate::before`, but a deactivated account never passes
anything and is signed out of any open session.

Uploaded files live outside the web root and are streamed through a
controller that checks the policy. Signed URLs are deliberately not used for
them: a leaked link would work without a session. No disk carries `serve`
either — the framework answers that with an unauthenticated `GET` and `PUT`
on `storage/{path}`, and a test asserts that no such route exists.

Impersonation is superadmin-only, never targets another superadmin, keeps the
original identity in the session, and shows a banner with one click back.

A superadmin passes `Gate::before`, which makes a policy the wrong place for
a rule that is not about permission. `Import::isNewestInChain()` is the
example: only the newest upload of a period may be deleted, whoever is
asking, or the chain that decides which figures are live is left pointing at
a row that no longer exists.

Deleting a company is permanent and takes its uploads, its postings and its
stored files with it. The name has to be typed back first; there is nothing
to restore afterwards, and leaving a former customer's books on disk is not
something to do by accident.

Every response carries `noindex`, `X-Frame-Options: DENY` and a strict
referrer policy, and `robots.txt` disallows everything.

---

## Finding your way around

One area per role, and the URL says which one you are in.

| Area           | URL                 | Who                              | What you do there                        |
| -------------- | ------------------- | -------------------------------- | ---------------------------------------- |
| **Superadmin** | `/superadmin`       | superadmins                      | Every company, every account, the portal |
| **Accountant** | `/accountant`       | accountants                      | The companies assigned to you            |
| **Client**     | `/client/{company}` | clients, and staff who choose to | The dashboards, exactly as a client sees |

They used to be one flat menu, which is how "Companies" came to mean two
different screens at once: the companies assigned to you, and every company
on the platform. Now a narrow rail on the left switches areas and the panel
next to it lists only that area's screens — the two-level arrangement every
cloud console arrives at.

**An area appears when there is something to do in it.** A superadmin is
offered the accountant area only when companies are actually assigned to
them; otherwise it would be a second, emptier list of companies next to the
first, which is the confusion this replaced. A client has one area and never
sees the rail.

The company and upload screens are the same work under either staff hat, so
they are registered under both prefixes from `routes/staff.php` and served by
`App\Http\Controllers\Staff`. `App\Support\Area` reads the area off the
current route name, and every link and redirect a screen is given comes from
it — a page opened as a superadmin never hands the reader a link into the
accountant area. What differs between the two is the scope of the list (every
company, or the ones assigned to you) and which cards the company page shows;
both are stated on the screen rather than left to the URL.

### One company, read from where you already are

Reading a company — the overview, the trial balance, the ledger, the
partners, the reports and the customer's documents — is the same work for
everybody, so `routes/company.php` is mounted three times:

| Area       | Address                                     |
| ---------- | ------------------------------------------- |
| Client     | `/client/{company}/documents`               |
| Accountant | `/accountant/companies/{company}/documents` |
| Superadmin | `/superadmin/companies/{company}/documents` |

The route **names** are the same in all three — `client.documents`,
`accountant.documents`, `superadmin.documents` — which is what lets one
controller hand its screen every link it needs through `Area::route()`
without knowing who is reading. An accountant pressing "documents" therefore
stays in `/accountant`, with their own sidebar and their own way back; before
this they were dropped into the customer's copy of the portal, which is how a
reader loses track of what they are acting as.

Only the overview differs in where it sits: a customer's company _is_ its
overview (`/client/{company}`), while a staff area already keeps the
company's own record at that address, so the figures live at
`…/companies/{company}/overview`. One screen is client-only — the saved
arrangement of the overview, which belongs to the person whose overview it
is. Staff are handed `save_url: null` rather than an address that would
refuse them.

`/client` is still open to staff, and it is now a step they take on purpose:
the **view as client** button, on the company page and at the foot of the
company's menu. While they are there a banner says whose figures are on
screen and offers the way back into their own area.

`resources/js/lib/navigation.tsx` is the single description of the menus. The
sidebar, the area rail and the breadcrumb are all derived from it, so a
screen cannot advertise itself as living somewhere it does not. A page may
still pass its own `breadcrumbs` when it needs to.

### The area has a colour

The three areas share nearly every screen and differ entirely in what may be
done there, so each one paints its sidebar: the customer keeps the brand's
blue, an accountant works in green, and administering the portal is drawn in
graphite — a dark rail and controls with the colour taken out of them.

`useAreaTheme()` writes `data-area` on the root element, beside the
light/dark class, and the palettes are in `resources/css/app.css`. The
attribute goes that high because a phone draws the sidebar in a portal
outside the app tree, which a variable set on an ancestor would not reach.

What is _not_ tinted is the figures. Colour on top of data already means
something — a status, a kind of document — and that map
(`resources/js/lib/tone.ts`) is the same in every area.

---

## Languages

`lang/en.json` and `lang/bg.json` are the single source of truth. PHP reads
them through `__()` for mails and validation; the frontend bundles the same
files and looks up the same keys through `useTrans()`. Nothing is shipped
with every Inertia response.

The active locale is the signed-in user's preference, then a session
override, then `Accept-Language`, then the application default. A user who
switches language keeps that choice on their account, and their emails follow
it because `User` implements `HasLocalePreference`.

Adding a string means adding the key to both files. A missing key renders as
the key itself, which is easy to spot.

### Light and dark

Both are supported, and the choice sits next to the language in the header —
on every signed-in screen and on the sign-in page. It has three settings:
light, dark, and follow the system. The button shows what is in effect rather
than what was chosen, so under "follow the system" it shows the sun or the
moon the system resolved to.

The setting is kept in `localStorage` and mirrored into a cookie, applied by
`initializeTheme()` before the app renders so no screen flashes the wrong way
round. `resources/css/app.css` carries both palettes as tokens; nothing
hard-codes a colour, chart series included. The same control also lives on the
appearance settings page, but a reader who finds a screen too bright will not
go looking for it in their settings.

---

## Email

Mail goes out through the queue and every message is written to
`notification_logs`, so "did the client get told?" is answerable without
reading mail server logs.

| Message                       | Goes to                     | When                                        |
| ----------------------------- | --------------------------- | ------------------------------------------- |
| Invitation                    | The new account             | Created or re-invited by a superadmin       |
| New data available            | The company's clients       | An upload is published with notification on |
| Could not read the file       | The uploader                | A parse fails                               |
| Companies without recent data | Accountants and superadmins | Weekly                                      |
| Background work failed        | Superadmins                 | A queued job gives up                       |

Production uses the SMTP mailbox created for the domain. Set up SPF and DKIM
for `e-accountant.bg`, or invitations will land in spam.

**The mail switch.** `email_enabled` in the superadmin settings stops every
outgoing message, which is how the portal is tried out without writing to
real inboxes. It is enforced by a listener on `NotificationSending` and
`MessageSending`, so nothing is half-sent and the delivery log keeps meaning
what it says. With it off, an account has no way in through an invitation
link: the superadmin sets a password on the account page instead, and the
screens say so rather than reporting an invitation that never left.

Email confirmation (`require_email_verification`) is off by default and is
ignored entirely while the switch is off — a requirement that cannot be met
would lock every new account out.

---

## The commercial register

A new company is entered by its nine-digit identifier. `CommercialRegister`
asks the registry agency's portal for the deed behind it and reads back the
name, the seat and the person who represents the company; the form fills
itself in and everything stays editable.

The endpoint is the one the register's own search page uses: no key, no
published contract, and an empty 200 body for a company it does not hold. The
service therefore treats every field as optional — a missing one leaves the
form to the accountant — and tells a throttled or unreachable register apart
from an unknown company, because those call for different reactions. Answers
are cached for a day, and our own route is rate limited so one form cannot
hammer a public service.

VAT registration is not published there, so that field is always entered by
hand.

---

## Platform settings

`/superadmin/settings` holds the handful of choices that apply to the whole
firm. `App\Support\Platform` and `App\Support\Emails` read them, each
falling back to what `config/accounting.php` ships.

| Key                             | Default  | What reads it                                                          |
| ------------------------------- | -------- | ---------------------------------------------------------------------- |
| `email_enabled`                 | `true`   | `SuppressMailWhenDisabled`, the account screens                        |
| `require_email_verification`    | `false`  | `EnsureEmailIsVerifiedIfRequired`                                      |
| `require_two_factor_for_admins` | `false`  | `EnsureTwoFactorWhenRequired` on the staff areas and the client area   |
| `default_locale`                | `bg`     | New accounts and the signed-out screens                                |
| `stale_after_days`              | `45`     | The accountant's list, the superadmin dashboard, the weekly report     |
| `closing_account_prefixes`      | `['12']` | `Company::closingAccountPrefixes()`, unless the company states its own |

A browser leaves an unchecked box out of a submission entirely, so every
checkbox here is read with `$request->boolean()` rather than from the
validated data. Reading it the other way makes a switch impossible to turn
off, which is exactly what happened before.

---

## The overview, as the customer arranges it

The client overview is not a fixed page. Every block on it — each headline
figure, each chart, the coverage grid — is named in two places that have to
agree: `App\Support\DashboardModules` on the server and
`resources/js/lib/dashboard-modules.tsx` in the browser. The first decides
what has to be computed, the second how it is drawn.

A customer presses **Arrange**, drags blocks into the order they want, sets
how wide each one is (a quarter, a third, a half or the whole row), takes off
the ones they never read and adds them back from the library. It is saved per
person and per company in `dashboard_layouts`; deleting that row is what
"back to the default" means, and the default is also what staff see when they
open the client view. Nothing moves outside arrange mode, which is the
pattern Xero and QuickBooks both settled on — free-form canvases are for
people who build dashboards for a living.

Blocks that end up on the same row are drawn to the same height, whatever
their content: the row stretches and each block's card fills the frame it was
given. A figure card that ends higher than the chart beside it makes a row of
cards read as a broken grid, and an empty chart that stops short of its
neighbour looks like a rendering fault rather than an answer. A figure stays
packed at the top of its card so that the numbers on a row line up with each
other; the space a stretched card gains is at the bottom.

A block that is switched off is not computed: the controller asks
`DashboardModules::sourcesFor()` which figures the visible blocks need. While
somebody is arranging, the screen sends `X-Customising` and everything is
computed, so a block dragged in from the library shows real numbers straight
away rather than after the next save.

A saved layout is normalised on the way in and on the way out: unknown keys
are dropped, widths are clamped, and any block added in a later release is put
in beside the block it follows in the default arrangement, so that it appears,
and appears where it belongs — a new chart dropped at the bottom of the page
reads as an afterthought, and the readers least likely to scroll down and find
it are the ones who have arranged their overview and know what is on it.
Renaming a key would silently lose it from everybody's layout.

One block reads differently from the rest. **Month by month** always covers
the whole calendar year, not the period on screen: picking a single month
would otherwise leave a comparison with one row in it. Each month shows
revenue, expenses, the result, the change in the result against the last month
that has data, and the running result, with a total for the year. A month
nothing has been uploaded for shows a dash rather than 0.00 — that the company
did no business is a different claim from not knowing yet.

---

## System

`/superadmin/system` answers the questions that otherwise need an SSH
session: which build is live (`VERSION` plus the commit the checkout sits
on), what PHP, Laravel and the database are running, whether mail is really
being sent or written to a file, how much is left on the disk, and what is
waiting or failed on the queue. It is read-only.

The update check is a button rather than part of the page: it asks Packagist
and the npm registry about every package this application requires by name —
about sixty requests — and caches the answer for six hours. Transitive
dependencies are left out on purpose; being told that something three levels
down is one patch behind is not a decision anyone can act on.

---

## Passwords

Eight characters and a check against known breaches, and nothing else.
Demanding an upper case letter, a digit and a symbol is what makes people
write the password on a note next to the screen; NIST dropped composition
rules for that reason. The breach check asks haveibeenpwned for a hash
prefix and passes when the service cannot be reached, so it can never lock
anyone out. Outside production it is off.

Laravel ships English validation messages only, so `lang/bg/validation.php`
carries the Bulgarian ones together with the field names — without it a
Bulgarian form answered in English the moment anything was wrong.

---

## Scheduled work

One cron entry drives everything:

```
* * * * * cd ~/e-accountant && /usr/bin/php85 artisan schedule:run >> /dev/null 2>&1
```

| Schedule     | Work                                                              |
| ------------ | ----------------------------------------------------------------- |
| Every minute | Drain the queue (`--stop-when-empty`, finishes inside the minute) |
| Hourly       | Retry failed jobs                                                 |
| 02:30 daily  | Back up the database and the uploaded files, keeping 14 days      |
| 03:15 daily  | Remove uploads that were never published                          |
| Monday 08:00 | Email the list of companies without recent data                   |
| Sunday 03:45 | Trim the audit log to a year                                      |
| Daily        | Clear expired password reset tokens                               |

The queue drains from the scheduler because the host has no process manager.
`QUEUE_RETRY_AFTER` must stay above the job timeout, otherwise a long parse
would be released back to the queue while it is still running.

---

## Testing

```bash
composer test        # formatting, static analysis and the test suite
php artisan test     # the test suite alone
```

Tests run against MariaDB rather than sqlite: the aggregates are built in SQL
out of decimal arithmetic and date and string functions that sqlite does not
share, so a green sqlite suite would say nothing about production.

Fixtures are synthetic. `tests/Support/ReportFixture.php` writes real `.xls`
files with the same structure as the customer exports — header block, two-line
column header, per-account blocks, subtotal rows — describing four
transactions that reconcile across all three reports.
`tests/Support/PrintedReportFixture.php` writes a real PDF the same way, by
hand, reproducing what makes a print-out hard to read rather than only its
words: strings placed one at a time, right-aligned amounts, baselines that
differ slightly across a row, wrapped account names, a page break, page
numbers and space for signatures. Real customer files never enter the
repository.

The suite covers the parsers, the access matrix role by role, the import
pipeline including supersede and delete-restore, and the dashboard figures.
`TrialBalanceOnlyTest` is the one to read first when changing how figures are
sourced: it takes a company whose accountant has nothing but print-outs
through upload, publish and every headline number.

---

## Deployment

The application runs on a ScalaHosting sPanel VPS with OpenLiteSpeed, PHP 8.5
for the web and 8.4 on the command line, alongside other sites.

```bash
./deploy.sh
```

The script runs the tests, builds the assets locally, pushes, then on the
server pulls, installs, migrates, refreshes the document root, caches and
restarts the queue. Assets are built here rather than there because the box
shares 4 GB of RAM between several sites.

The application lives in `~/e-accountant-app`, outside the document root at
`~/e-accountant.bg`, which holds only the front controller and the static
assets. The panel will not point the document root at `public/`, and this host
does not reliably honour `.htaccess`, so nothing sensitive may depend on
rewrite rules staying in force.

See `deploy/` for the host-specific files that live outside version control.

---

## Further reading

- [docs/ADMIN-GUIDE.bg.md](docs/ADMIN-GUIDE.bg.md) — ръководство за
  счетоводители и администратори, на български
- [docs/ACCOUNTING.md](docs/ACCOUNTING.md) — the accounting rules the
  dashboards implement, and the source report formats
- [docs/DATABASE.md](docs/DATABASE.md) — every table, column and index, and
  why each is shaped the way it is
