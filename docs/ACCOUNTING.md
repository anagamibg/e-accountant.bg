# Accounting rules and source formats

What the dashboards mean, and what the uploaded files look like. Read this
before changing anything in `DashboardMetrics`, `ActiveDataQuery` or the
parsers.

---

## The source reports

The first three are exports from Плюс Минус, saved as BIFF `.xls`. Each begins
with a header block naming the report, the period, the currency, the company
and its identifier. The fourth is a PDF print-out, which states much less.

### Оборотна ведомост — синтетична (trial balance)

One row per account, with opening balance, turnover and closing balance on
both sides, and a closing `Общо за периода` row.

```
Оборотна ведомост - Синтетична
Период: 01.01.2026 - 30.06.2026
Валута: Евро (€)
Фирма: ДЕМО ФИРМА ЕООД
ЕИК:999999999
Сметка        | Салдо в началото | Обороти       | Салдо в края
Код    Име    | Дебит   Кредит   | Дебит  Кредит | Дебит  Кредит
401  Доставчици         1611.94  1644.36          32.42
```

### Оборотна ведомост — за сметка (analytic trial balance)

The same figures broken down by analytic dimension. The sheet is a sequence
of blocks: a bare account code, then one row per analytic value, then a
subtotal row.

```
Сметка: 401,411,499,503,602,604,605,609,703
Аналитичен признак | Дебит Кредит | Дебит Кредит | Дебит Кредит
401
ДОСТАВЧИЦИ:АААкаунтинг Плюс ЕООД    962.32  962.32
Обороти за периода за сметка 401:  1611.94 1644.36
```

Analytic values are colon separated and can nest more than two levels deep.
`Без АП` holds postings booked without an analytic value.

This report is normally exported for a hand-picked set of accounts, so its
debit and credit columns are **not** expected to agree. That is why the
balance check is skipped for it and the row-sum check carries the weight.

### Синтетична хронологична ведомост (chronological ledger)

Fourteen columns, one row per posting line, grouped into per-account blocks.

```
401 - Доставчици
Начално салдо
05.01.2026 +ФЕ 1000013159  602  РАЗХОДИ:...  ДОСТАВЧИЦИ:...       204.52
Обороти през периода                                     1611.94 1644.36
Крайно салдо                                                       -32.42
```

Only dated rows become ledger entries. Opening, turnover and closing rows are
kept as the report's own per-account totals, which is what the reconciliation
check compares against.

### Оборотна ведомост, отпечатана в PDF (printed trial balance)

Some packages give the accountant a print-out and nothing else. The layout is
a trial balance with one row per account, but the account carries its analytic
level in the code and a long name wraps over several printed lines.

```
                 Оборотна ведомост на ПРИМЕРНА ФИРМА ЕООД
                        от 01.01.2026 до 31.01.2026

   Сметка              Начални салда      Обороти       Крайни салда
 Номер      Име       Дебит   Кредит   Дебит   Кредит  Дебит   Кредит
 401/1   В ЛЕВА         0.00 23 796.03 26 023.34 2 770.46  0.00  543.15
 503     Разплащателна 414 631.07 0.00 33 571.59 30 930.67 417 271.99 0.00
         сметка в основна
         валута
                Общо: 492 501.25 492 501.25 124 845.56 124 845.56 …
```

Two families of the same report are in use, and both are supported:

- **the month on its own** — `от 01.02.2026 до 28.02.2026`;
- **cumulative from the start of the year** — `от 01.01.2026 до 28.02.2026`.
  A single month is then the difference between two consecutive files, which
  `ActiveDataQuery::snapshotTurnovers()` works out.

What the print-out does not say:

| Missing                | What the portal does                                                              |
| ---------------------- | --------------------------------------------------------------------------------- |
| Company identifier     | Warns on the preview; the accountant confirms the company                         |
| Currency               | Taken from the period against `accounting.euro_from`, and the assumption is shown |
| The accounting package | Recorded as `other`; several packages print through the same writer               |

The report's own `Общо:` line is kept and the parsed rows are checked against
it, on all six columns. That check is the reason the geometry can be trusted:
a column read one place to the left would not add up.

---

## Quirks the parsers handle

| What the file does                                            | What the parser does                                                              |
| ------------------------------------------------------------- | --------------------------------------------------------------------------------- |
| Document numbers arrive as floats (`1000013159.0`)            | Rendered as plain text, never in scientific notation                              |
| Balances carry floating point noise (`-2.8e-14`)              | Anything under half a cent becomes zero                                           |
| Amounts sometimes use a comma decimal and non-breaking spaces | Normalised before parsing                                                         |
| Dates are sometimes text, sometimes Excel serials             | Both accepted; a value the format merely tolerated is rejected                    |
| Column order varies between exports                           | Columns are matched by header label, and the resolved map is stored on the import |
| Every posting appears in two account blocks                   | Aggregates group by the block's account code, never both sides                    |
| Corrections appear as negative amounts                        | Kept signed, since a reversal is real                                             |
| A print-out has no cells, only strings at coordinates         | Lines are clustered by baseline, columns measured from the table's own shape      |
| An account name wraps onto lines of its own                   | Joined onto the account above; a line with no figures is never a row              |
| Page numbers and signature lines look like table rows         | Ignored: a row needs an account code in the first column                          |
| The analytic level is part of the code (`401/1`, `601/2/2`)   | Stored as printed; the separator is dropped only when matching the national chart |

---

## How the figures are derived

### Revenue and expenses

**Revenue** is the net credit turnover of group 70. **Expenses** are the net
debit turnover of group 60 plus the financial expenses of group 62, so the
expenses card and the result card agree on screen:

```
revenue − expenses = result
```

Splitting financial expenses out of the headline figure would leave a client
staring at three numbers that do not add up.

### Economic elements

The third digit of an expense code says what the money was spent on: 601
materials, 602 external services, 603 depreciation, 604 wages, 605 social
security. Revenue splits the same way inside group 70: 701 production, 702
goods, 703 services. `Turnovers::byElement()` folds every sub-account and
analytic level onto that synthetic account — `602/4`, `6021` and `602` are one
figure — under the same rule as the total it is a split of, so the bars add up
to the card above them.

This is the breakdown a reader without an accountant beside them usually
means. A month can look as if it earned nothing while the expense that took it
is the owner's own salary, and a depreciation charge is an expense no document
ever passed through their hands; neither is legible as a list of analytic
values such as `СОФТ.УСЛУГИ`.

The names on the chart are short by design (`config/accounting.php`,
`elements`). The national chart's own wording — "Разходи за социални
осигуровки и надбавки" — is written to be unambiguous in a ledger, not to fit
beside a bar.

### Which source, and how its two sides are read

A trial balance published for the period is preferred over the ledger, because
it is the figure the accountant signed off on, and because some companies have
no ledger at all. `ActiveDataQuery::snapshotTurnovers()` returns one when a
report covers the period exactly, or when two cumulative reports with the same
start can be differenced; otherwise the ledger is aggregated.

The two sources are added up differently, which `App\Support\Turnovers`
owns:

| Source        | Rule                  | Why                                                                                                                                                           |
| ------------- | --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Ledger        | Net of both sides     | Closing entries are already excluded by contra account, so what is left on the opposite side is a real correction and must reduce the figure                  |
| Trial balance | The natural side only | There are no contra accounts to filter by, so a closing entry and a correction look identical; netting would cancel a December or full-year report to nothing |

For any period without closing entries the two rules give the same answer,
which is every period an accountant looks at during the year.

### Closing entries

Postings whose contra account starts with a closing prefix are excluded from
revenue and expenses. The default is `12`, covering the retained earnings and
current-year result accounts, and it is configurable per company through
`companies.closing_account_prefixes`.

Without this, closing revenue into retained earnings at the year end would
cancel the year's revenue to zero. A trial balance cannot be filtered this
way, which is what the natural-side rule above is for.

### Account codes and the national chart

Codes are stored as the report prints them, analytic level included. Matching
against the national chart drops the separator, so `453/1` and `4531` are the
same account — one package writes the sub-account with a slash and another
without, and a company's VAT position must not depend on which. All matching
goes through `App\Support\AccountGroups`.

### Balances

Balances come from the trial balance snapshot when one covers the requested
month, because that is the figure the accountant signed off on. When none
does, they are accumulated from the ledger up to the end of the period and
the screen says which date they are as of.

The VAT position is a single signed number: input VAT and the refund account
on the debit side, output VAT and the payable account on the credit side.
Positive means recoverable, negative means payable.

### Account groups

Configured in `config/accounting.php` by code prefix, with the side the group
naturally sits on:

| Group              | Prefixes           | Side   |
| ------------------ | ------------------ | ------ |
| Revenue            | 70                 | Credit |
| Expenses           | 60                 | Debit  |
| Financial expenses | 62                 | Debit  |
| Cash and bank      | 50                 | Debit  |
| Receivables        | 41                 | Debit  |
| Payables           | 40                 | Credit |
| Payroll            | 604, 605, 42, 46   | Debit  |
| VAT                | 453                | Debit  |
| Taxes              | 452, 454, 455, 459 | Credit |
| Equity             | 10, 11, 12         | Credit |

Account names come from the company's own trial balance. Codes that appear
only in the ledger fall back to the national chart of accounts in
`config/chart_of_accounts_bg.php`, walking up to the parent account
(`4531` → `453` → `45`) when the exact code is not listed.

That fallback list had groups 62 and 72 numbered one place out until a
customer's own report settled it: 624 is currency operations and 625 the
revaluation of financial assets, and the same on the revenue side with 724 and 725. A fallback name that is wrong is worse than no name at all, because
nothing on the screen says it was a guess.

### Currency

Bulgaria adopted the euro on 1 January 2026, so reports for earlier periods
are denominated in leva. Currency belongs to the import, not to the company,
and figures are never summed across currencies. The fixed rate in
`config/accounting.php` is for display only, where a chart spans the
changeover.

---

## Worked example

The demo files describe ДЕМО ФИРМА ЕООД for 01.01.2026 – 30.06.2026. After
importing all three, the dashboard shows:

|                             |                    |
| --------------------------- | ------------------ |
| Revenue                     | 41 295.83          |
| Expenses                    | 36 838.87          |
| Result                      | 4 456.96           |
| Cash and bank               | 6 162.52           |
| Receivables                 | 7 590.00           |
| Payables                    | 32.42              |
| Payroll and social security | 34 908.68          |
| VAT position                | 166.02 recoverable |

Monthly revenue runs 6 900.00, 6 210.00, 7 140.83, 7 590.00, 5 865.00 and
7 590.00, which is the invoice schedule in the ledger.

Expenses are 602 (1 015.41), 604 (32 498.84), 605 (2 409.84), 609 (840.26)
and 629 (74.52). The January closing entry of 145.61 between accounts 122 and
123 is excluded, as it should be.

---

## Adding another accounting package

Implement `App\Imports\Contracts\ReportParser`:

```php
public function supports(Grid $head): bool;   // recognise from the first rows
public function meta(Grid $head): ReportMeta; // company, period, currency
public function parse(Grid $grid): ParseResult;
```

Register it in `ParserRegistry::defaults()`, most specific first. Add fixtures
to `tests/Support/ReportFixture.php` and the pipeline needs no other change.

Микроинвест is not supported yet, pending sample exports. The reader already
copes with the shapes that package tends to produce: HTML tables saved with
an `.xls` extension, and Windows-1251 CSV.

Payroll sheets (`ReportType::Payroll`) are declared but not parsed, also
waiting on a sample.
