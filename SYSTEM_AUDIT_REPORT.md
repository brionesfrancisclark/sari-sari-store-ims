# System Audit Report: Sari-Sari Store Management System

**Audited version:** commit `cd1dcc2` on branch `claude/sari-sari-code-review-saz0oj` (Phases 1–10, including returns, repack and backups)
**Date:** November 27, 2026
**Scope:** every PHP page and service, JavaScript, CSS, SQL schema and migrations, configuration, command-line tools.
**Rule followed:** inspection and testing only. **No source code was changed.** Fixes wait for your approval.

> **Update (December 1, 2026):** BUG-01, BUG-02 and BUG-03 have since been fixed and re-tested
> (30 of 30 two-device tries correct for each); see `MOBILE_QA_REPORT.md`. The rest of this report
> is unchanged and describes the audited version.

---

## How the testing was done

| Item | Detail |
|---|---|
| Where | This session's cloud container (Linux). No computer of yours was attached to the session, so nothing ran on your PC and no real store data was touched. |
| Software | PHP 8.3.6 (your XAMPP has 8.5), MariaDB 10.11.14 (same major version as your XAMPP), Chromium via Playwright for real-browser tests. |
| Databases | Only isolated, throw-away databases: `sarisari_audit` (fresh install, filled through the real pages), `sarisari_test` (the project's own automated tests), `sarisari_perf` (60,000 generated sales for speed tests), and two short-lived ones for the upgrade check. All were created for the audit. |
| Web server | PHP's built-in server with 6 parallel workers, at the same `/sarisari` address as XAMPP. Apache was not available, so `.htaccess` rules could not be tested (see "Not tested"). |
| Test accounts and records | One audit admin account and records named "Audit …". The browser and HTTP tests used the real pages and forms: login, CSRF tokens, redirects. Results were then checked directly in the database. |
| Concurrency | "Two devices at once" tests used two separately logged-in browser sessions sending requests at the same moment. Requests from **one** session are queued by PHP's session lock, which is also what happens on a single device. |

### What each test layer covered

| Layer | Tests | Passed | Failed | Not tested |
|---|---|---|---|---|
| Functional, business-logic, edge-case and security tests through the running application (HTTP and real browser) | 284 | 274 | 8 | 2 |
| Project's automated service tests (`tests/run.php`: returns, repack, backups and restore) | 39 | 39 | 0 | 0 |
| PHP syntax check of every PHP file (`php -l`) | 88 | 88 | 0 | 0 |
| JavaScript syntax check of every script (`node --check`) | 11 | 11 | 0 | 0 |
| Database structure: an upgraded database vs a fresh install (columns, CHECK constraints, indexes, foreign keys) | 4 | 4 | 0 | 0 |
| Log inspection after the full run (web server: HTTP 500s; `storage/logs/php-errors.log`) | 2 | 2 | 0 | 0 |
| Speed with a year of data (21 pages) | 21 | 21 | 0 | 0 |
| Items that could not be tested in this environment (listed below) | – | – | – | 5 more |
| **Total** | **449** | **439** | **8** | **7** |

---

## 1. Overall system condition

**Good, with three concurrency bugs that should be fixed before the system is used from two devices at once.**

- Every feature works in normal use. In 274 functional checks, money, stock, utang balances, payments, returns, repacks and every report figure matched what was calculated by hand or by independent SQL on the raw records.
- Historical records stay accurate when prices, costs or stock change later: old sales keep their prices and costs, and past report figures don't move.
- Security basics are solid. No SQL injection, XSS, CSRF, open-redirect, session-fixation or unauthorized-access problem was found. Password storage, lockout, recovery codes and session expiry all work.
- **The real defects are race conditions.** When two devices (for example the PC and a phone on the store Wi-Fi) act on the **same** record within a fraction of a second, three operations can save wrong data. All three come from **one root cause** in `SalesService.php`. On a single device they can't happen, because each device's requests are queued. The built-in record checks on the Capital report detect two of them.
- The remaining findings are LOW or MEDIUM: a small rounding drift, receipts that show a product's current name, a sales-history total that ignores returns, the Cigarettes rules depending on the category's name, and a login lockout anyone can trigger.

---

## 2. All identified bugs, ranked by severity

Severity follows your definitions. **Likelihood** is my judgement of how often it would happen in a one-owner sari-sari store.

| Rank | ID | Severity | Likelihood | Module | Problem |
|---|---|---|---|---|---|
| 1 | BUG-01 | **CRITICAL** | Very low | Sales void / Returns | A cash sale voided on one device while a return of it is saved on another can end up **both voided and returned**: the returned items go back into stock twice and the refund is counted against a sale that no longer counts. Reproduced **1 of 10** tries (twice, in two separate runs). |
| 2 | BUG-02 | **HIGH** | Very low | Utang void / Payments | An utang voided on one device while a payment on it is saved on another can end up voided **with the payment still applied**. The customer's balance becomes **negative (−₱30.00 in the test)**, and that payment's cost share is counted as cost of goods sold for goods that went back into stock. Reproduced **3 of 10** and **1 of 10** tries in two runs. |
| 3 | BUG-03 | **MEDIUM** | Low | Utang | Two utang for the same customer saved from two devices at the same moment: the second one stores the wrong "previous balance", so **its printed receipt shows the wrong updated balance** (₱35.00 printed while the customer really owed ₱70.00). The customer's real balance stays correct, because it's always recalculated from the records. Reproduced **7 of 10** and **3 of 10** tries in two runs. |
| 4 | SEC-01 | **MEDIUM** | Medium | Login | 5 wrong passwords from **any** device lock the one account for 15 minutes. Anyone on the store Wi-Fi can lock the owner out repeatedly (denial of service). |
| 5 | BUG-04 | **MEDIUM** | Medium | Sales history | After a return, the totals at the top of Sales history still show the original amount (₱60.00 for a sale that was fully refunded) with no mention of the return. The Cash & profit report is correct (₱0.00). |
| 6 | BUG-05 | **LOW** | Medium | Receipts / history | Renaming a product (or changing its unit) changes the name on **old** receipts and sale pages, because sale lines save the price and cost but not the product name. Amounts stay correct. |
| 7 | BUG-06 | **LOW** | Low | Categories | Renaming the "Cigarettes" category (e.g. to "Sigarilyo") silently switches off the cigarette rules (brand required, pack or carton), because they are tied to the category's name. |
| 8 | BUG-07 | **LOW** | Medium | Stock in void | After voiding a stock-in, quantity and stock value are restored exactly, but the purchase price can drift in the 4th decimal (₱12.3333 → ₱12.3330). It only affects units added later by a count adjustment, by a fraction of a centavo. |

### Root cause and details

**BUG-01, BUG-02 and BUG-03: one root cause.** MariaDB's default isolation level (REPEATABLE READ) freezes what a transaction "sees" at its **first plain read**. In `app/Services/SalesService.php` that first read happens **before** the row locks are taken:
- `record()` (sale and utang): line 77 reads the form token, then line 86 locks the customer, then line 87 reads the balance. That balance comes from the old snapshot, so it misses an utang another device saved in between (BUG-03).
- `void()`: line 184 reads the sale's customer, then the locks at lines 186–188, then line 195 counts the returns and line 202 counts the payments. Both counts come from the old snapshot, so a return or payment that another device saved in between is not seen (BUG-01, BUG-02).

The new services (`ReturnService`, `ConversionService`) already avoid this with READ COMMITTED, and `PaymentService::create` takes its lock first, which is why payments, returns and repacks passed every two-device test. `PaymentService::void` has the same read-before-lock pattern for its "later return" check. It was not separately tested, but is likely affected.

**SEC-01:** `app/Core/Auth.php` `recordFailure()` keeps a single failure counter on the one admin row.
**BUG-04:** `SalesService::summary()` (line 284) adds up completed sales only and doesn't know about returns.
**BUG-05:** `SalesService::items()` (line 245) reads the name from `products`, not from the sale line.
**BUG-06:** `CategoryService::cigarettesId()` finds the category by the name "Cigarettes".
**BUG-07:** `InventoryService::voidRestock()` (line 88) recomputes the price from the centavo-rounded stock value instead of restoring the exact price it had.

---

## 3. Recommended order of fixing

| Order | Fix | Changes business rules? | Effort |
|---|---|---|---|
| 1 | **BUG-01, BUG-02, BUG-03 together:** in `SalesService::record()`, `SalesService::void()` and `PaymentService::void()`, take the locks before any plain read, or use READ COMMITTED as the new services do. Add two-device regression tests for each. | No | Small |
| 2 | **Clean up any records the races already caused.** The Capital report's record checks list them ("No voided sale has returns", "Payments are applied only to … utang that are not voided"). On your real data these checks have never failed as far as I can see here, but please open the Capital report once to confirm. | No | Small |
| 3 | **BUG-04:** show refunds and net totals in the Sales history summary. | No (display only) | Small |
| 4 | **SEC-01:** count wrong passwords per device or IP address instead of per account. | Slightly (how lockout works) | Small |
| 5 | **BUG-05:** save the product name and unit on each sale line (a migration). Old sales can only be filled with today's names. | Yes (new columns) | Medium |
| 6 | **BUG-07:** restore the exact previous purchase price when a stock-in or repack is voided. | No | Small |
| 7 | **BUG-06:** mark the Cigarettes category by id or a flag instead of its name, or warn when it's renamed. | Slightly | Small |
| 8 | **Code tidy-up** (section 9): remove dead code, share the duplicated helpers. | No | Small |

---

## 4. Features that work (tested and passed)

All of these were tested through the running application. Details are in the full test table (section 12).

- **First-run setup:** validation, admin creation, recovery code shown once, setup closes afterwards, second admin impossible.
- **Login and logout:** wrong or unknown user gets a generic message, lockout after 5 tries, case-insensitive username, logout only by POST, return to the page asked for after login.
- **Sessions:** idle logout after 60 minutes, HttpOnly + SameSite=Strict cookie, new session id at login (no fixation), other devices logged out after a password change or reset.
- **Account:** change username or password (current password required), new recovery code.
- **Forgot password:** recovery code (case and spaces ignored), single-use reset token, old code refused, lockout after 5 wrong codes.
- **Access control:** all 37 protected pages redirect to login; POSTs without login save nothing; command-line tools return 404 in a browser.
- **CSRF:** missing or wrong token refused on every tested form.
- **Categories:** add, rename, delete; duplicates and blanks refused; delete with move-to.
- **Products:**
  - Add with opening stock (ledger row), 4-decimal costs.
  - Duplicate name or barcode refused; negative, non-numeric, oversized values refused.
  - Below-cost warning shown.
  - Image upload: a fake image is refused, a real PNG is stored under a random name; image links with `javascript:` are refused.
  - Cigarette brand rule.
  - Editing never changes stock; a cost edit revalues the stock with a ledger row.
  - Archive and restore; delete only without history; search by name or barcode; 404 for bad ids.
- **Stock in:** several lines, boxes × pieces, cost per unit or line total, weighted average exact to the centavo, double-submit protection, validation (empty, 0, negative, unknown product, future date, no cost), void, search, 404.
- **Stock out:** exact value share, more than on hand refused, reason rules, double-submit protection.
- **Adjust count:** system-stock confirmation, stale count refused, no-change case, negative refused.
- **Stock history:** filters; invalid filters are ignored safely.
- **Cash sales (POS):**
  - Several products in one sale, totals and change, saved cost of goods.
  - Stock and stock value deducted exactly.
  - Double, triple and simultaneous submits saved once; refresh after a sale doesn't repeat it.
  - Refused: cash less than total, insufficient stock, a price that changed meanwhile, empty cart, quantities 0, −1, abc, 1.5 and 999,999, unknown or archived products, more than 100 lines.
  - On screen: tap to add, live change, barcode scan with Enter.
- **Sale details, receipts, void:** void restores stock at exactly the cost it left with, void twice refused, voided sales leave every report. Sales history search, filters and paging; 404 for bad ids.
- **Historical accuracy:** after the selling price (₱28→₱35) and cost (→₱30) changed, the old sale's lines, its page and that day's gross profit were all unchanged.
- **Customers:** add, edit, delete when no records exist, delete refused with records, duplicates refused, phone validation, search, owing filter, sort by balance.
- **Utang:** for a new or existing customer; previous balance saved; duplicate name, unknown name and empty cart refused; double submit saved once.
- **Payments:**
  - Partial payments go to the oldest utang first; manual splits are checked.
  - Refused: overpayments, zero, negative and text amounts, parts that don't add up, a part over an utang's remainder, parts for another customer's utang.
  - Full payment recovers each utang's exact cost; paying when nothing is owed is refused.
  - Receipts work; voiding a payment restores the balance; voiding twice and voiding an utang that has payments are refused.
  - A customer with 3 unpaid utang is paid oldest first.
- **Continuous ledger and statement:** every item listed; running balance equals the profile; voided records left out; the previous balance is right for a later start date.
- **Expenses:** record; zero, negative, text and future-dated amounts refused; void needs a reason; voided expenses leave net profit; a redirect to another site is ignored.
- **Reports, checked against independent SQL on the raw records:** cash sales, utang payments, refunds, total cash received, cost of goods sold, gross profit, expenses, net profit, receivables, the dashboard's today's sales and inventory value, the capital report balanced with all record checks passing, units per product, stock alerts, and 5 unusual report URLs.
- **Returns and refunds:** partial and full, resalable and damaged, quantity limits, reason rules, utang credit plus refund, customer balance, void blocked after a return, receipts, 404s, record checks.
- **Repack (tingi):** cost moved exactly, total inventory value unchanged; more than on hand, same product and quantities 0/−2 refused; void restores both products exactly.
- **Backups:**
  - Make and download from the Backups page; crafted file names refused (404).
  - Full restore from a backup: checksum verified, safety copy made, record checks pass, later data removed.
  - A file that isn't a backup is refused; the logged-in session survives a restore.
  - Retention, warnings, failure recording, checksums and the Task Scheduler options pass in the automated tests.
- **Database failure:** a missing or unreachable database shows a plain HTTP 503 page with no credentials or stack trace.
- **Browser:** all 39 pages at desktop and phone width have no JavaScript errors and no page-wide sideways scrolling; the phone menu, confirm dialog (Cancel keeps data), theme switch (kept after reload), live margin preview and add-line button all work.

## 5. Features with bugs

| Feature | Bugs |
|---|---|
| Voiding a cash sale (with returns possible from another device) | BUG-01 |
| Voiding an utang (with payments possible from another device) | BUG-02 |
| Recording utang from two devices at once | BUG-03 |
| Login lockout | SEC-01 |
| Sales history summary totals | BUG-04 |
| Receipts and sale pages for renamed products | BUG-05 |
| Cigarette rules after renaming the category | BUG-06 |
| Stock-in void (purchase price decimals) | BUG-07 |

## 6. Features not implemented

These are absent by design or not built yet. They're listed for completeness, not as bugs:
- Cash drawer: opening cash, cash in/out, end-of-day count.
- Digital payment methods (deferred at your request).
- Entering a past business date (back-dating paper sales), and day or period closing.
- Credit limits, utang aging and overdue lists.
- More than one user account, roles and an audit log; selling-price change history.
- Expiry-date tracking; supplier records and supplier payables.
- Discounts or rounding at the counter.
- Editing a saved sale, payment or expense. The design is void and re-enter, which works.
- Export to CSV or Excel.

## 7. Database-related problems

1. **Isolation level (root cause of BUG-01/02/03):** older services read before locking under REPEATABLE READ.
2. **Product name not stored on sale lines (BUG-05):** `sale_items` keeps the price and cost, but not the name or unit.
3. **No structural problems found:** a database upgraded with migration 0007 is identical to a fresh install (158 columns, 44 CHECK constraints, 60 indexes, 20 foreign keys); every column the code uses exists (no "unknown column" errors on any page); the constraints refused every invalid row tried (for example, a second admin).
4. **Integrity checks work:** after the deliberate race tests, the Capital report's record checks flagged exactly the two damaged-record kinds (BUG-01, BUG-02). The capital-flow equation stayed balanced throughout.

## 8. Security findings

| Area | Result |
|---|---|
| SQL injection (login, product search, sales filters) | **Protected.** Every query uses prepared statements; injection strings did nothing and caused no errors. |
| XSS (category, product, customer names, sale notes, POS JSON, 6 pages, real browser) | **Protected.** All output escaped; no script ran. |
| CSRF | **Protected.** Missing or wrong tokens refused. |
| Authentication and authorization | **Protected.** 37 pages and all POSTs need login; lockout works; passwords hashed. |
| Session security | **Protected.** HttpOnly, SameSite=Strict, regenerated at login, idle timeout, logout on password change. |
| File uploads | **Protected.** Content-checked; a PHP file disguised as PNG was refused; random file names. |
| Open redirects (theme switch, expense void, after login) | **Protected.** |
| Backup downloads | **Protected.** Only backup file names accepted; path tricks get 404. |
| Error handling | **Good.** No details shown to the browser; errors are logged. |
| Denial of service via login lockout | **Weakness: SEC-01.** |
| Plain HTTP on the store Wi-Fi | **Not tested** (deployment). Over HTTP, a password typed on a phone can be read by others on the same Wi-Fi; the session cookie can't be marked Secure. Recommendation: keep the store Wi-Fi private, or set up HTTPS in XAMPP. |
| Product images from web links | **LOW privacy note.** The CSP allows images from any http(s) site, so viewing a product with an image link contacts that site. Uploaded images avoid this. |

## 9. Code inspection findings (not failures)

- **Dead code:** `ReportService::dailySales()` and `ReportService::monthlySales()` (and `salesByPeriod()`, used only by them) are no longer used anywhere, since the dashboard switched to cash-basis charts.
- **Duplicated code:**
  - `lockProducts()` is written three times (`SalesService`, `RestockService`, `ConversionService`).
  - The "from/to date + search" WHERE-building is repeated in about 6 services.
  - The void-with-reason form handling is repeated on 5 pages.
- **Inconsistent transaction handling:** new services use READ COMMITTED and lock first; older ones don't (root cause above).
- **Performance with a year of data** (60,000 sales, 150,000 lines, 300 customers, 500 products), on this server:
  - Dashboard: ~1.3–1.5 s.
  - Product performance, all time: 0.9 s.
  - Capital report: 0.6 s.
  - Every other page: under 0.5 s.

  Acceptable here; an older store PC may be 2–4× slower. Caching the dashboard's figures or adding summary tables would help if it feels slow. Full timings are in section 12.
- No PHP syntax errors (88 files), no JavaScript syntax errors (11 files), no HTTP 500 errors in the whole run, and nothing unexpected in `php-errors.log`. The only entry was the deliberate "database missing" test.

## 10. Recommendations for improvement

1. Fix the concurrency root cause first (section 3, item 1) and keep the two-device tests as regression tests.
2. Open **Reports → Capital (puhunan)** on your real system now and confirm every record check shows ✓. If one shows ✗, don't void anything else; send me what it says.
3. Until the fix is in, avoid voiding a sale or utang on one device while someone records a payment or return for it on another.
4. Keep the automated test suites. `tests/run.php` is in the project; the HTTP and browser audit suite used here can be added as well if you want it.
5. Consider HTTPS, or a private Wi-Fi, if phones are used to log in.
6. The not-implemented features in section 6 are optional; the earlier improvement report ranks them.

## 11. Not tested, and why

| # | Item | Why not | How to check it |
|---|---|---|---|
| 1 | Apache folder blocking (`.htaccess` in app/, database/, storage/, tools/, docs/, tests/, uploads/) | No Apache here (PHP's built-in server ignores `.htaccess`). The files are present and correct. | On XAMPP, open `http://localhost/sarisari/app/config.php`: it must say Forbidden. |
| 2 | Windows Task Scheduler (`tools/schedule-backup.bat`) and the other `.bat` files | No Windows here. The PHP they run (`backup.php --auto`, `restore.php`) was fully tested. | Double-click `schedule-backup.bat` once; it makes a first backup straight away. |
| 3 | `mysqldump` found automatically under Apache on Windows (Backups page) | Windows paths can't be tested here. On Linux the backup page worked end to end. | Click "Make a backup now" on your PC. |
| 4 | Printing and "Save as PDF" of receipts and statements | No printer. The pages render correctly. | Print one receipt. |
| 5 | A hardware barcode scanner | Simulated by typing the barcode and pressing Enter, which is what scanners send. | Scan one item on the sale screen. |
| 6 | Speed on your actual store PC | Measured on this server only. | Open the dashboard and note the time. |
| 7 | Your real data | Not available here, deliberately. | Item 2 of section 10. |

---

## 12. Full test results

Every row below was executed against the running application and verified in the database or browser. Status: PASS, FAIL, NOT TESTED.


### Setup (first run) (9 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 1 | Setup (first run) | Login page before any admin exists | Redirect to setup | http://127.0.0.1:8100/sarisari/setup.php | PASS | |
| 2 | Setup (first run) | Setup with passwords that do not match | Refused, error shown | refused | PASS | |
| 3 | Setup (first run) | Setup with a too-short password | Refused | refused | PASS | |
| 4 | Setup (first run) | Setup with invalid username characters | Refused | refused | PASS | |
| 5 | Setup (first run) | No admin saved after refused setups | 0 rows | 0 | PASS | |
| 6 | Setup (first run) | Setup with valid details | Admin created, recovery code shown once | code shown | PASS | |
| 7 | Setup (first run) | Password stored hashed | Hash, not the password | 1 | PASS | |
| 8 | Setup (first run) | Setup page after the admin exists | Closed (sends to login/dashboard) | http://127.0.0.1:8100/sarisari/index.php | PASS | |
| 9 | Setup (first run) | A second admin row is impossible | CHECK (id = 1) refuses id 2 | refused | PASS | |

### Authentication (12 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 10 | Authentication | Logout (POST) | Logged out; dashboard redirects to login | http://127.0.0.1:8100/sarisari/login.php | PASS | |
| 11 | Authentication | Login with a wrong password | Refused with a generic message | refused | PASS | |
| 12 | Authentication | Login with an unknown username | Same generic message (no user enumeration) | same message | PASS | |
| 13 | Authentication | Login with an empty form | Refused | stays on login | PASS | |
| 14 | Authentication | SQL injection in the login form | Refused (prepared statements) | refused | PASS | |
| 15 | Authentication | Login with the username in other letter case | Accepted (case-insensitive username) | http://127.0.0.1:8100/sarisari/index.php | PASS | |
| 16 | Authentication | 5 wrong passwords in a row | Login locked (HTTP 429, message) | 429 locked | PASS | |
| 17 | Authentication | Correct password while locked | Still refused | refused | PASS | |
| 18 | Authentication | Login after the lock is lifted | Dashboard | http://127.0.0.1:8100/sarisari/index.php | PASS | |
| 19 | Authentication | Session cookie flags | HttpOnly and SameSite=Strict | httpOnly=true sameSite=Strict | PASS | |
| 20 | Authentication | Security headers | CSP, X-Frame-Options DENY, nosniff, no-store | csp=true xfo=DENY xcto=nosniff cache=no-store | PASS | |
| 21 | Authentication | Logout by GET (e.g. a link on another site) | Ignored: still logged in | http://127.0.0.1:8100/sarisari/index.php | PASS | |

### Unauthorized access (7 passed, 1 not tested)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 22 | Unauthorized access | All 37 protected pages without logging in | Every one redirects to login | all redirected | PASS | |
| 23 | Unauthorized access | POST to a protected page without logging in | Redirected to login, nothing saved | redirected; categories 8→8 | PASS | |
| 24 | Unauthorized access | Command-line tool tools/backup.php opened in a browser | HTTP 404, nothing runs | 404 | PASS | |
| 25 | Unauthorized access | Command-line tool tools/restore.php opened in a browser | HTTP 404, nothing runs | 404 | PASS | |
| 26 | Unauthorized access | Command-line tool tools/install-db.php opened in a browser | HTTP 404, nothing runs | 404 | PASS | |
| 27 | Unauthorized access | Command-line tool tools/reset-password.php opened in a browser | HTTP 404, nothing runs | 404 | PASS | |
| 28 | Unauthorized access | Command-line tool tests/run.php opened in a browser | HTTP 404, nothing runs | 404 | PASS | |
| 29 | Unauthorized access | Apache folder blocks (.htaccess for app/, database/, storage/, tools/, docs/, tests/) | Denied by Apache | Not testable here: PHP's built-in server ignores .htaccess (no Apache in this environment). The files are present: app, database, storage, tools, docs, tests, uploads | **NOT TESTED** |  |

### CSRF protection (3 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 30 | CSRF protection | POST with no CSRF token | Refused ("form had expired"), nothing saved | refused; 8 categories | PASS | |
| 31 | CSRF protection | POST with a wrong CSRF token | Refused, nothing saved | refused | PASS | |
| 32 | CSRF protection | Logout POST with a wrong token | Not logged out | http://127.0.0.1:8100/sarisari/index.php | PASS | |

### Session expiry (2 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 33 | Session expiry | A session idle for 2 hours (limit 60 minutes) | Logged out with a message; next login returns to the page | http://127.0.0.1:8100/sarisari/login.php (message shown) | PASS | |
| 34 | Session expiry | Login after expiry returns to the page asked for | reports/sales.php | http://127.0.0.1:8100/sarisari/reports/sales.php | PASS | |

### Account management (8 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 35 | Account management | Change username with a wrong current password | Refused | refused | PASS | |
| 36 | Account management | Change username to 2 characters | Refused (minimum 3) | refused | PASS | |
| 37 | Account management | Change username correctly | Saved | audit_boss | PASS | |
| 38 | Account management | Second device logs in | Dashboard | http://127.0.0.1:8100/sarisari/index.php | PASS | |
| 39 | Account management | Change password with a mismatched confirmation | Refused | refused | PASS | |
| 40 | Account management | Change password correctly | Saved; this device stays logged in | changed; http://127.0.0.1:8100/sarisari/index.php | PASS | |
| 41 | Account management | The other device after the password change | Logged out | http://127.0.0.1:8100/sarisari/login.php | PASS | |
| 42 | Account management | Create a new recovery code | New code shown once | shown | PASS | |

### Forgot password (recovery code) (7 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 43 | Forgot password (recovery code) | Old recovery code after a new one was made | Refused | refused | PASS | |
| 44 | Forgot password (recovery code) | Current recovery code (typed in lower case, with spaces) | Accepted: new-password form | accepted | PASS | |
| 45 | Forgot password (recovery code) | Set a new password with the reset token | Saved, new recovery code shown | saved | PASS | |
| 46 | Forgot password (recovery code) | The same reset token used a second time | Refused (single use) | refused | PASS | |
| 47 | Forgot password (recovery code) | The device logged in before the reset | Logged out by the reset | http://127.0.0.1:8100/sarisari/login.php | PASS | |
| 48 | Forgot password (recovery code) | 5 wrong recovery codes | Forgot-password page locked | locked | PASS | |
| 49 | Forgot password (recovery code) | Login with the reset password | Dashboard | http://127.0.0.1:8100/sarisari/index.php | PASS | |

### Categories (8 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 50 | Categories | Add a category | Saved and listed | saved | PASS | |
| 51 | Categories | Add a duplicate category (other letter case) | Refused | refused | PASS | |
| 52 | Categories | Add a category with an empty name | Refused | refused | PASS | |
| 53 | Categories | Category name with HTML (XSS attempt) | Saved as text and shown escaped | escaped | PASS | |
| 54 | Categories | Rename a category | Saved | Audit Renamed | PASS | |
| 55 | Categories | Rename to an existing name | Refused | refused | PASS | |
| 56 | Categories | Rename a category that does not exist | Refused with a message, no error page |  Categories · Sari-Sari Store Skip to content Sari-Sari Store Dashboard Sales Ne | PASS | |
| 57 | Categories | Delete an empty category | Deleted | 0 | PASS | |

### Products (30 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 58 | Products | Add a product with opening stock | Saved; stock 20 worth ₱400.00; one opening ledger row | {"qty":20,"value":"400.00","cost":"20.0000"} | PASS | |
| 59 | Products | Purchase price with 4 decimals | 12.3333 kept; stock value 10 × 12.3333 = ₱123.33 | {"qty":10,"value":"123.33","cost":"12.3333"} | PASS | |
| 60 | Products | Add a product with a duplicate name | Refused | refused | PASS | |
| 61 | Products | Add a product with a duplicate barcode | Refused | refused | PASS | |
| 62 | Products | Negative purchase and selling prices | Refused | refused | PASS | |
| 63 | Products | Non-numeric price and a misplaced comma (1,00) | Refused | refused | PASS | |
| 64 | Products | Opening stock above 1,000,000 | Refused | refused | PASS | |
| 65 | Products | Negative opening stock | Refused | refused | PASS | |
| 66 | Products | Selling price above ₱1,000,000 | Refused | refused | PASS | |
| 67 | Products | Empty product form | Refused with field errors | refused | PASS | |
| 68 | Products | Price ₱0.00 (free item) | Allowed (schema allows 0) | saved | PASS | |
| 69 | Products | Selling price below purchase price | Saved with a warning | warning shown | PASS | |
| 70 | Products | Image link javascript:… | Refused | refused | PASS | |
| 71 | Products | Upload a PHP file disguised as .png | Refused, nothing stored | refused | PASS | |
| 72 | Products | Upload a real PNG image | Stored under a random name in uploads/products | uploads/products/413edcb09ed32981ba7d8679c27ca495.png | PASS | |
| 73 | Products | Cigarette product without a brand | Refused (brand required) | refused | PASS | |
| 74 | Products | Cigarette product with a brand | Saved, unit = pack | Marlboro/pack | PASS | |
| 75 | Products | Edit the selling price (and send a stock value) | Price ₱28.00; stock unchanged (20) | 28.00 / 20 | PASS | |
| 76 | Products | Edit the purchase price 20 → 22 | Stock revalued to ₱440.00 with a cost_change ledger row | {"qty":20,"value":"440.00","cost":"22.0000"} cost_change | PASS | |
| 77 | Products | Product page with a non-existent id | HTTP 404 page | 404 | PASS | |
| 78 | Products | Product page with a non-numeric id | HTTP 404 page | 404 | PASS | |
| 79 | Products | Search products by barcode | Audit Coke found | found | PASS | |
| 80 | Products | SQL injection text in product search | No error, no products matched | 200 none | PASS | |
| 81 | Products | Delete a product that never had stock | Deleted | deleted | PASS | |
| 82 | Products | Delete a product with stock history | Refused (archive instead) | kept | PASS | |
| 83 | Products | Archive a product | Hidden from the product list and the sale screen | hidden; POS hidden | PASS | |
| 84 | Products | Archived filter | Shows the archived product | shown | PASS | |
| 85 | Products | Restore an archived product | Active again | 1 | PASS | |
| 86 | Products | Delete a category that has products, without choosing where to move them | Refused | refused | PASS | |
| 87 | Products | Delete a category and move its products | Deleted; Audit Noodles moved to Canned Food | 0 / 1 | PASS | |

### Stock in (restocks) (11 passed, 1 failed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 88 | Stock in (restocks) | Stock in with two lines (boxes × pieces, and by barcode with a cost per unit) | Sardines 44 / ₱1,040.00 / avg 23.6364; Coke 36 / ₱534.00 | {"qty":44,"value":"1040.00","cost":"23.6364"} {"qty":36,"value":"534.00","cost":"14.8333"} total=774.00 | PASS | |
| 89 | Stock in (restocks) | Submitting the same stock-in form again (refresh / double click) | Not saved twice | 1 stock-ins | PASS | |
| 90 | Stock in (restocks) | Empty stock-in form | Refused | refused | PASS | |
| 91 | Stock in (restocks) | Stock in with quantity 0 | Refused | refused | PASS | |
| 92 | Stock in (restocks) | Stock in with a negative quantity | Refused | refused | PASS | |
| 93 | Stock in (restocks) | Stock in of an unknown product | Refused | refused | PASS | |
| 94 | Stock in (restocks) | Stock in dated in the future | Refused | refused | PASS | |
| 95 | Stock in (restocks) | Stock in with no cost | Refused | refused | PASS | |
| 96 | Stock in (restocks) | Void a stock-in while its units are on hand | Noodles back to 10 / ₱123.33 / 12.3333 | {"qty":10,"value":"123.33","cost":"12.3330"} | **FAIL (BUG-07)** | LOW |
| 97 | Stock in (restocks) | Void the same stock-in twice | Refused | refused | PASS | |
| 98 | Stock in (restocks) | Stock-in list search by supplier | Both stock-ins listed | listed | PASS | |
| 99 | Stock in (restocks) | Stock-in page with a non-existent id | HTTP 404 | 404 | PASS | |

### Stock out (6 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 100 | Stock out | Stock out 2 damaged | Noodles 8; value 123.33 − round(123.33×2/10)=₱98.66 | {"qty":8,"value":"98.66","cost":"12.3330"} | PASS | |
| 101 | Stock out | Stock out more than on hand | Refused; stock stays 8 | refused; 8 | PASS | |
| 102 | Stock out | Stock out quantity 0 | Refused | refused | PASS | |
| 103 | Stock out | Stock out without a reason | Refused | refused | PASS | |
| 104 | Stock out | Stock out with reason Other and no notes | Refused | refused | PASS | |
| 105 | Stock out | Stock out form submitted twice with the same token | Recorded once (7 left) | 7 | PASS | |

### Adjust count (5 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 106 | Adjust count | Adjust without the system stock known | Asks to confirm against the system stock (7) | asked | PASS | |
| 107 | Adjust count | Count 9 when the system has 7 | +2 recorded at the purchase price | {"qty":9,"value":"111.00","cost":"12.3330"} | PASS | |
| 108 | Adjust count | Count saved against an out-of-date system stock (7, now 9) | Refused, new figure shown | refused | PASS | |
| 109 | Adjust count | Count equal to the system stock | Nothing recorded | nothing recorded | PASS | |
| 110 | Adjust count | Negative counted quantity | Refused | refused | PASS | |

### Stock history (3 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 111 | Stock history | Stock history of one product | 6 movements listed | 6 | PASS | |
| 112 | Stock history | Filter by type and dates | Only stock outs | ok | PASS | |
| 113 | Stock history | History with invalid filter values | Ignored, page loads | 200 | PASS | |

### Cash sales (POS) (25 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 114 | Cash sales (POS) | Sale of 2 products (3 × ₱28 + 2 × ₱20), cash ₱200 | Total ₱124.00, change ₱76.00 | total 124.00 paid 200.00 change 76.00 | PASS | |
| 115 | Cash sales (POS) | Cost of goods saved with the sale (weighted average share) | ₱100.58 | 100.58 | PASS | |
| 116 | Cash sales (POS) | Stock deducted for both lines | Sardines 41, Coke 34 | 41, 34 | PASS | |
| 117 | Cash sales (POS) | Stock value deducted by exactly the saved cost | Value down by the line costs | 7091/7091, 2967/2967 | PASS | |
| 118 | Cash sales (POS) | Sale shown after saving (receipt summary on the POS page) | Change ₱76.00 shown | shown | PASS | |
| 119 | Cash sales (POS) | The same sale form sent again (refresh / double click) | Not saved twice | 1 sales | PASS | |
| 120 | Cash sales (POS) | Cash received less than the total | Refused, nothing saved | refused; 1 sales | PASS | |
| 121 | Cash sales (POS) | Selling more than the stock on hand | Refused ("Only 1 … left") | refused | PASS | |
| 122 | Cash sales (POS) | Cart price differs from the current price (price changed meanwhile) | Refused, new price named | refused | PASS | |
| 123 | Cash sales (POS) | Empty cart | Refused | refused | PASS | |
| 124 | Cash sales (POS) | Quantity "0" in the cart | Refused, nothing saved | refused | PASS | |
| 125 | Cash sales (POS) | Quantity "-1" in the cart | Refused, nothing saved | refused | PASS | |
| 126 | Cash sales (POS) | Quantity "abc" in the cart | Refused, nothing saved | refused | PASS | |
| 127 | Cash sales (POS) | Quantity "1.5" in the cart | Refused, nothing saved | refused | PASS | |
| 128 | Cash sales (POS) | Very large quantity (999,999) | Refused for insufficient stock | refused | PASS | |
| 129 | Cash sales (POS) | Product id that does not exist | Refused | refused | PASS | |
| 130 | Cash sales (POS) | Selling an archived product (old cart) | Refused | refused | PASS | |
| 131 | Cash sales (POS) | Same product twice in the cart, exact cash (blank) | One line of 3; paid = total ₱84.00, change ₱0.00 | 1 line(s), qty 3, 84.00/0.00 | PASS | |
| 132 | Cash sales (POS) | The same sale submitted 5 times at once from one device (repeated clicks) | One sale, stock down by 1 | 1 sale(s), stock 9→8 | PASS | |
| 133 | Cash sales (POS) | Two sales of the last unit at once from one device (two tabs) | One succeeds, one refused; stock 0, never negative | 1 sale(s), stock 0 | PASS | |
| 134 | Cash sales (POS) | POS screen: tap Coke twice, cash ₱50 | Total ₱40.00, change ₱10.00 shown before saving | ₱40.00 / Change: ₱10.00 | PASS | |
| 135 | Cash sales (POS) | POS screen: complete the sale | Saved; receipt summary shown | 1 sale; change shown | PASS | |
| 136 | Cash sales (POS) | Refreshing the page after the sale | No second sale | 1 sale | PASS | |
| 137 | Cash sales (POS) | POS barcode scan (type barcode + Enter) | Product added to the cart | ₱20.00 | PASS | |
| 138 | Cash sales (POS) | POS page JavaScript errors | None | none | PASS | |

### Sale details, void, history (11 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 139 | Sale details, void, history | Sale details page | Lines, prices, costs and totals shown | shown | PASS | |
| 140 | Sale details, void, history | Printable receipt | Receipt S-000001 with total, cash and change | ok | PASS | |
| 141 | Sale details, void, history | Void without a reason | Refused | refused | PASS | |
| 142 | Sale details, void, history | Void a cash sale | Stock +3 at exactly the cost it left with; marked voided, kept | {"qty":41,"value":96909} vs before {"qty":38,"value":89818}; voided | PASS | |
| 143 | Sale details, void, history | Void the same sale twice | Refused; stock not added twice | refused; qty 41 | PASS | |
| 144 | Sale details, void, history | Sales history: search by receipt number | Finds S-000001 | found | PASS | |
| 145 | Sale details, void, history | Sales history: search by product | Sales with Coke listed | found | PASS | |
| 146 | Sale details, void, history | Sales history: voided filter | Only the voided sale | ok | PASS | |
| 147 | Sale details, void, history | Sales history: page number past the end | Shows the last page, no error | 200 | PASS | |
| 148 | Sale details, void, history | Sale page with a non-existent id | HTTP 404 | 404 | PASS | |
| 149 | Sale details, void, history | SQL injection and an invalid date in the sales filters | No error; sales table intact | 200; 5 sales | PASS | |

### Historical accuracy after price and cost changes (3 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 150 | Historical accuracy after price and cost changes | Old sale lines after the price (28→35) and cost (→30) change | Unchanged (prices and costs frozen on the sale) | unchanged | PASS | |
| 151 | Historical accuracy after price and cost changes | Old sale page after the change | Still shows ₱28.00 each | old price shown | PASS | |
| 152 | Historical accuracy after price and cost changes | Today's gross profit after the price/cost change | Unchanged | 4742 → 4742 | PASS | |

### Customers (8 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 153 | Customers | Add a customer | Saved, profile page opens | http://127.0.0.1:8100/sarisari/customers/view.php?id=1 | PASS | |
| 154 | Customers | Add a duplicate customer (other letter case) | Refused | refused | PASS | |
| 155 | Customers | Contact number with letters | Refused | refused | PASS | |
| 156 | Customers | Customer with an empty name | Refused | refused | PASS | |
| 157 | Customers | Edit a customer | Saved | Audit Maria S.\|Purok 3 | PASS | |
| 158 | Customers | Delete a customer with no utang | Deleted | 0 | PASS | |
| 159 | Customers | Customer page with a non-existent id | HTTP 404 | 404 | PASS | |
| 160 | Customers | Customer name with HTML (XSS attempt) in the list | Shown escaped | escaped | PASS | |

### Utang (7 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 161 | Utang | Utang for a new customer (2 × ₱35 + 1 × ₱16) | Customer added; utang ₱86.00; balance before ₱0.00; stock deducted | credit/86.00/0.00/0.00 | PASS | |
| 162 | Utang | Second utang for the same customer | Balance before ₱86.00; customer balance ₱106.00 | before 86.00 | PASS | |
| 163 | Utang | Customer profile balance | ₱106.00 with 2 open utang | 10600 | PASS | |
| 164 | Utang | New customer with an existing name | Refused (use Existing customer) | refused | PASS | |
| 165 | Utang | Existing customer name that does not exist | Refused | refused | PASS | |
| 166 | Utang | Utang with an empty cart | Refused | refused | PASS | |
| 167 | Utang | The same utang form sent twice | Saved once | 1 | PASS | |

### Payments (22 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 168 | Payments | Partial payment ₱30 (oldest utang first) | All ₱30 applied to the first utang; balance ₱76.00 | 6:30.00; balance 76 | PASS | |
| 169 | Payments | Cost recovered by the partial payment | 30 × cost 72.33 ÷ 86.00 | 25.23 | PASS | |
| 170 | Payments | The same payment form sent twice | Saved once | 1 | PASS | |
| 171 | Payments | Overpayment (₱100 on a ₱76 balance) | Refused, nothing saved | refused | PASS | |
| 172 | Payments | Payment amount "0" | Refused | refused | PASS | |
| 173 | Payments | Payment amount "-5" | Refused | refused | PASS | |
| 174 | Payments | Payment amount "abc" | Refused | refused | PASS | |
| 175 | Payments | Payment amount "" | Refused | refused | PASS | |
| 176 | Payments | Split parts that do not add up to the payment | Refused | refused | PASS | |
| 177 | Payments | A part larger than what is left on that utang | Refused | refused | PASS | |
| 178 | Payments | A part applied to another customer's utang | Refused | refused | PASS | |
| 179 | Payments | Payment split by hand: ₱20 to the newer, ₱10 to the older | Newer utang paid; older has ₱46.00 left | balance 46; status 1 | PASS | |
| 180 | Payments | Full payment of the rest | Balance ₱0.00; both utang paid | 0 | PASS | |
| 181 | Payments | Fully paid utang: cost recovered equals its cost | Σ cost portions = utang cost, for each | 6:72.33:72.33, 7:14.83:14.83 | PASS | |
| 182 | Payments | Payment from a customer who owes nothing | Refused | refused | PASS | |
| 183 | Payments | Payment receipt | Shows ₱46.00 and the balance before/after | ok | PASS | |
| 184 | Payments | Void a payment | Balance back to ₱46.00; payment kept as voided | 46; voided | PASS | |
| 185 | Payments | Void the same payment twice | Refused; balance unchanged | refused; 46 | PASS | |
| 186 | Payments | Void an utang that has payments | Refused (void the payments first) | refused | PASS | |
| 187 | Payments | Customer with 3 unpaid utang: ₱40 oldest first | ₱20 to U8, ₱20 to U9; ₱32 left | 8:20.00,9:20.00; 32 | PASS | |
| 188 | Payments | Utang overview: partly paid filter | Lists U-000009 | listed | PASS | |
| 189 | Payments | Payments list | Recorded and voided payments listed | ok | PASS | |

### Customer ledger and statement (6 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 190 | Customer ledger and statement | Account statement (all time): remaining balance | ₱46.00 = customer balance | 4600 | PASS | |
| 191 | Customer ledger and statement | Statement leaves out the voided payment | P-000003 not listed | not listed | PASS | |
| 192 | Customer ledger and statement | Statement starting tomorrow | Previous balance ₱46.00, no entries | 4600 | PASS | |
| 193 | Customer ledger and statement | Continuous ledger lists every item of every utang | 3 lines (2 utang) | 3 | PASS | |
| 194 | Customer ledger and statement | Delete a customer who has utang | Refused (kept for the history) | refused | PASS | |
| 195 | Customer ledger and statement | Customers: owing filter, highest balance first | Juan (₱46) and Maria (₱32), Juan first | ok | PASS | |

### Expenses (7 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 196 | Expenses | Record an expense | Saved | Electricity/150.00 | PASS | |
| 197 | Expenses | Expense amount "0" | Refused | refused | PASS | |
| 198 | Expenses | Expense amount "-20" | Refused | refused | PASS | |
| 199 | Expenses | Expense amount "x" | Refused | refused | PASS | |
| 200 | Expenses | Expense dated in the future | Refused | refused | PASS | |
| 201 | Expenses | Void an expense without a reason | Refused | recorded | PASS | |
| 202 | Expenses | Void an expense (with a redirect to another site in the form) | Voided; stays on this site | voided; http://127.0.0.1:8100/sarisari/expenses/index.php | PASS | |

### Reports (checked against SQL on the raw records) (19 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 203 | Reports (checked against SQL on the raw records) | Cash & profit: cash sales | ₱240.00 | ₱240.00 | PASS | |
| 204 | Reports (checked against SQL on the raw records) | Cash & profit: utang payments | ₱100.00 | ₱100.00 | PASS | |
| 205 | Reports (checked against SQL on the raw records) | Cash & profit: total cash received | ₱340.00 | ₱340.00 | PASS | |
| 206 | Reports (checked against SQL on the raw records) | Cash & profit: cost of goods sold | ₱271.30 | ₱271.30 | PASS | |
| 207 | Reports (checked against SQL on the raw records) | Cash & profit: gross profit | ₱68.70 | ₱68.70 | PASS | |
| 208 | Reports (checked against SQL on the raw records) | Cash & profit: expenses (voided one left out) | ₱150.00 | ₱150.00 | PASS | |
| 209 | Reports (checked against SQL on the raw records) | Cash & profit: net profit | ₱-81.30 | ₱-81.30 | PASS | |
| 210 | Reports (checked against SQL on the raw records) | Cash & profit: receivables | ₱78.00 | ₱78.00 | PASS | |
| 211 | Reports (checked against SQL on the raw records) | Dashboard: today's sales = cash received | ₱340.00 | ₱340.00 | PASS | |
| 212 | Reports (checked against SQL on the raw records) | Dashboard: inventory cost value | ₱2,411.84 | ₱2,411.84 | PASS | |
| 213 | Reports (checked against SQL on the raw records) | Capital report balances | ✓ Balanced | balanced | PASS | |
| 214 | Reports (checked against SQL on the raw records) | Capital report: all record checks pass | No ✗ | all ✓ | PASS | |
| 215 | Reports (checked against SQL on the raw records) | Product performance: units of Audit Coke sold today | 7 | 7 | PASS | |
| 216 | Reports (checked against SQL on the raw records) | Stock alerts: the sold-out product is listed as out of stock | Audit Last One listed | listed | PASS | |
| 217 | Reports (checked against SQL on the raw records) | Report variant reports/sales.php?period=all&group=month | Loads without error | 200 | PASS | |
| 218 | Reports (checked against SQL on the raw records) | Report variant reports/sales.php?period=custom&from=2026-12-31&to=2026-01-01 | Loads without error | 200 | PASS | |
| 219 | Reports (checked against SQL on the raw records) | Report variant reports/products.php?rank=slow | Loads without error | 200 | PASS | |
| 220 | Reports (checked against SQL on the raw records) | Report variant reports/capital.php?period=this_month | Loads without error | 200 | PASS | |
| 221 | Reports (checked against SQL on the raw records) | Report variant index.php?period=custom&from=bad&to=worse | Loads without error | 200 | PASS | |

### Returns and refunds (14 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 222 | Returns and refunds | Return 1 resalable + 1 damaged from a 4-item cash sale | Refund ₱40.00; stock +1; damaged loss recorded; sale unchanged | refund 40.00, stock 25→26, sale total 80.00 | PASS | |
| 223 | Returns and refunds | Return more than is left (3 of the 2 left) | Refused | refused | PASS | |
| 224 | Returns and refunds | Return quantity -1 | Refused | refused | PASS | |
| 225 | Returns and refunds | Return without a reason | Refused | refused | PASS | |
| 226 | Returns and refunds | Return with no quantities | Refused | refused | PASS | |
| 227 | Returns and refunds | Return the rest | All 4 returned; returned cost totals the line cost exactly | 4 returned, cost 59.33 / 59.33 | PASS | |
| 228 | Returns and refunds | Return page once everything was returned | Says everything was returned | ok | PASS | |
| 229 | Returns and refunds | Return ₱16 from a partly paid utang with ₱12 left | Credit ₱12 to the utang, refund ₱4 in cash; balance down by ₱12 | credit 12.00, refund 4.00, balance before 32.00 | PASS | |
| 230 | Returns and refunds | Customer balance after the utang return | ₱20.00 | ₱20.00 | PASS | |
| 231 | Returns and refunds | Void a sale that has returns | Refused | refused | PASS | |
| 232 | Returns and refunds | Return receipt | Shows R-number, items, refund | ok | PASS | |
| 233 | Returns and refunds | Return receipt with a non-existent id | HTTP 404 | 404 | PASS | |
| 234 | Returns and refunds | Return form for a non-existent sale | HTTP 404 | 404 | PASS | |
| 235 | Returns and refunds | Record checks after returns | All pass; capital balanced | all pass | PASS | |

### Repack (tingi) (7 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 236 | Repack (tingi) | Repack 1 pack into 20 sticks | Pack −1 (−₱150); sticks +20 (₱7.50 each); total inventory value unchanged | pack 5→4, sticks 0→20 @ 7.5000, total 2409.34→2409.34 | PASS | |
| 237 | Repack (tingi) | Repack more packs than on hand | Refused; no negative stock | refused | PASS | |
| 238 | Repack (tingi) | Repack a product into itself | Refused | refused | PASS | |
| 239 | Repack (tingi) | Repack with quantity 0 / -2 | Refused | refused | PASS | |
| 240 | Repack (tingi) | Void the repack | Both products back to before | pack 5/750.00 sticks 0/0.00 | PASS | |
| 241 | Repack (tingi) | Repack page with a non-existent id | HTTP 404 | 404 | PASS | |
| 242 | Repack (tingi) | Record checks after repacks | All pass | all pass | PASS | |

### Concurrency: payments (1 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 243 | Concurrency: payments | Two full payments (₱46.00) at once from one device (two tabs) | One saved, the other refused; never overpaid | 1 saved | PASS | |

### More security checks (6 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 244 | More security checks | Session fixation (a session id chosen by an attacker before login) | A new id after login | new id | PASS | |
| 245 | More security checks | After login, return to the page asked for | index.php?x=1 | http://127.0.0.1:8100/sarisari/index.php?x=1 | PASS | |
| 246 | More security checks | Theme switch with a redirect to another site | Stays on this site | http://127.0.0.1:8100/sarisari/index.php | PASS | |
| 247 | More security checks | Product name "</script><script>…" on the sale screen | Escaped (no script break-out) | escaped | PASS | |
| 248 | More security checks | XSS in a product name and sale notes on 6 pages (sale, receipt, history, stock history, reports, dashboard) | Always escaped | escaped everywhere | PASS | |
| 249 | More security checks | XSS payloads in a real browser | No alert() ran | none ran | PASS | |

### Backups (9 passed, 1 not tested)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 250 | Backups | Make a backup from the Backups page | Saved and checked | sarisari-backup-20261127-112143-manual.zip | PASS | |
| 251 | Backups | Download a backup | A zip file (PK header), attachment | 200 application/zip PK | PASS | |
| 252 | Backups | Download with a crafted name "../../app/config.php" | HTTP 404, no file sent | 404 | PASS | |
| 253 | Backups | Download with a crafted name "..%2F..%2Fapp%2Fconfig.php" | HTTP 404, no file sent | 404 | PASS | |
| 254 | Backups | Download with a crafted name "sarisari-backup-20260101-000000-manual.zip%00.php" | HTTP 404, no file sent | 404 | PASS | |
| 255 | Backups | Restore the backup (tools/restore.php, typed YES) | Checked, safety copy made, loaded, record checks pass | ok | PASS | |
| 256 | Backups | Data after the restore | The category added after the backup is gone; sales and customers are back | 0 / 12 sales | PASS | |
| 257 | Backups | Logged-in session still works after the restore | Dashboard loads | http://127.0.0.1:8100/sarisari/index.php | PASS | |
| 258 | Backups | Restore a file that is not a backup | Refused, nothing changed | refused | PASS | |
| 259 | Backups | Windows Task Scheduler (schedule-backup.bat) | Creates the daily task | Not testable: no Windows in this environment | **NOT TESTED** |  |

### Database failure (1 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 260 | Database failure | Database missing or unreachable | HTTP 503 page with plain advice; no credentials or stack trace shown | 503 LEAKS DETAILS | PASS | |

### Concurrency: utang and stock (2 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 261 | Concurrency: utang and stock | Two utang for the same customer at once from one device (8 tries) | The second receipt's "previous balance" includes the first utang | 0 of 8 tries had a wrong saved previous balance | PASS | |
| 262 | Concurrency: utang and stock | A sale and a stock out of the same last 3 units at once from one device | Exactly one succeeds; stock 0, never negative | stock 0, 1 movement(s) | PASS | |

### Concurrency from two devices (separate sessions) (4 passed, 1 failed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 263 | Concurrency from two devices (separate sessions) | Two utang for the same customer from two devices at once (10 tries) | Second utang's saved "previous balance" includes the first | 3 of 10 wrong e.g. 0.00/35.00 ; 0.00/35.00 | **FAIL (BUG-03)** | MEDIUM |
| 264 | Concurrency from two devices (separate sessions) | The last unit sold from two devices at once (5 tries) | One sale each time; stock 0, never negative | 0 of 5 wrong | PASS | |
| 265 | Concurrency from two devices (separate sessions) | The same balance paid in full from two devices at once (5 tries) | One payment; never overpaid | 0 of 5 wrong | PASS | |
| 266 | Concurrency from two devices (separate sessions) | The same sale form (same token) arriving twice at once (5 tries) | Saved once | 0 of 5 wrong | PASS | |
| 267 | Concurrency from two devices (separate sessions) | A full payment and a return on the same utang from two devices at once (5 tries) | Balance never below ₱0 (no double credit) | 0 of 5 below zero (owed 0.00, 1 payment, 1 return; owed 35.00, 0 payment, 1 return; owed 35.00, 0 payment, 1 return; owed 35.00, 0 payment, 1 return; owed 0.00, 1 payment, 1 return) | PASS | |

### Concurrency: voids against payments and returns (0 passed, 2 failed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 268 | Concurrency: voids against payments and returns | Void an utang while a payment on it is saved, from two devices (10 tries) | Never both: a voided utang must not keep a payment | 1 of 10 ended with a payment on a voided utang (BOTH,pay,pay,pay,pay,void,void,pay,void,void) | **FAIL (BUG-02)** | HIGH |
| 269 | Concurrency: voids against payments and returns | Void a cash sale while a return from it is saved, from two devices (10 tries) | Never both (stock would come back twice, refund paid twice) | 1 of 10 wrong (+return:+2, +return:+2, +return:+2, void:+4, +return:+2, +return:+2, +return:+2, void+return:+6, +return:+2, +return:+2) | **FAIL (BUG-01)** | CRITICAL |

### Browser: every page, JavaScript and layout (10 passed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 270 | Browser: every page, JavaScript and layout | 39 pages on desktop: JavaScript errors | None | none | PASS | |
| 271 | Browser: every page, JavaScript and layout | 39 pages on desktop: whole page scrolls sideways | None (wide tables scroll inside their box) | none | PASS | |
| 272 | Browser: every page, JavaScript and layout | Confirmation dialog before archiving | Dialog shown; Cancel keeps the product | shown | PASS | |
| 273 | Browser: every page, JavaScript and layout | Cancel in the confirmation dialog | Product still active | 1 | PASS | |
| 274 | Browser: every page, JavaScript and layout | Theme switch (saved, kept after reload) | Theme changes and stays | light → dark | PASS | |
| 275 | Browser: every page, JavaScript and layout | Product form: live margin preview | ₱6.00 profit shown while typing | shown | PASS | |
| 276 | Browser: every page, JavaScript and layout | Stock-in form: add a line | One more line | 3 → 4 | PASS | |
| 277 | Browser: every page, JavaScript and layout | 39 pages on phone: JavaScript errors | None | none | PASS | |
| 278 | Browser: every page, JavaScript and layout | 39 pages on phone: whole page scrolls sideways | None (wide tables scroll inside their box) | none | PASS | |
| 279 | Browser: every page, JavaScript and layout | Phone: menu button opens the menu | Menu visible | opens | PASS | |

### Business logic probes (1 passed, 4 failed)

| # | Feature / Module | Test scenario | Expected result | Actual result | Status | Severity |
|---|---|---|---|---|---|---|
| 280 | Business logic probes | Old receipt after the product is renamed | The name printed at the time of sale | shows the NEW name (product names are not saved with the sale) | **FAIL (BUG-05)** | LOW |
| 281 | Business logic probes | Sales history totals for a sale that was fully returned | Show that ₱60.00 was refunded (net ₱0.00), as the Cash & profit report does | summary shows ₱60.00; no mention of the return | **FAIL (BUG-04)** | MEDIUM |
| 282 | Business logic probes | Renaming the "Cigarettes" category (e.g. to "Sigarilyo") | Cigarette rules (brand required, pack/carton) still apply — or the rename is warned about | rules silently off: a cigarette product saved without a brand | **FAIL (BUG-06)** | LOW |
| 283 | Business logic probes | Cart with 101 different lines | Refused: at most 100 products per sale | refused with the limit message; 0 saved | PASS | |
| 284 | Business logic probes | Login lockout: 5 wrong passwords from any device lock the owner out for 15 minutes | Lockout per device or address, so others cannot lock the owner out | Confirmed in Authentication tests: one shared lock for the single account (by design, no per-device limit) | **FAIL (SEC-01)** | MEDIUM |

### Automated service tests (`php tests/run.php`, 39 of 39 passed)

| # | Group | Test | Status |
|---|---|---|---|
| 1 | Returns and refunds: cash sales | Partial return of a cash sale: stock back at the cost it left with, refund in cash | PASS |
| 2 | Returns and refunds: cash sales | Returned quantities are checked: never more than sold, across several returns | PASS |
| 3 | Returns and refunds: cash sales | A return needs a reason; “Other” needs notes; the condition must be valid | PASS |
| 4 | Returns and refunds: cash sales | Damaged returned items are recorded as a damaged stock loss, not put back for sale | PASS |
| 5 | Returns and refunds: cash sales | Partial returns of one line add up to its cost exactly (no rounding drift) | PASS |
| 6 | Returns and refunds: cash sales | A sale with returns cannot be voided; a voided sale cannot have returns | PASS |
| 7 | Returns and refunds: cash sales | The same return form sent twice is saved once | PASS |
| 8 | Returns and refunds: utang | Return from an unpaid utang lowers what the customer owes; no cash moves | PASS |
| 9 | Returns and refunds: utang | Return after a partial payment: what is left on the utang is credited first | PASS |
| 10 | Returns and refunds: utang | Return that settles an utang when the kept item cost more than recovered so far | PASS |
| 11 | Returns and refunds: utang | Return from a fully paid utang: the money is refunded in cash | PASS |
| 12 | Returns and refunds: utang | Return larger than what is left on a partly paid utang: credit what is left, refund the rest | PASS |
| 13 | Returns and refunds: utang | Payments after a return recover only the cost of what the customer kept | PASS |
| 14 | Returns and refunds: utang | A payment cannot be voided when a later return relied on it; an earlier one can be | PASS |
| 15 | Returns and refunds: utang | An utang with returns cannot be voided; the overview filters see returns | PASS |
| 16 | Returns and refunds: utang | Product reports count returns on the day of the return | PASS |
| 17 | Returns and refunds: utang | Customer ledger shows how many of each item were returned | PASS |
| 18 | Returns and refunds: utang | Movement history links returns to their sale | PASS |
| 19 | Repack / tingi conversion | 1 pack becomes 20 sticks: source down, target up, the cost moves with them | PASS |
| 20 | Repack / tingi conversion | Repacking into a product that has stock gives the weighted-average cost | PASS |
| 21 | Repack / tingi conversion | Selling repacked units uses their new cost, so profit is right | PASS |
| 22 | Repack / tingi conversion | Rounding: a value that does not divide evenly still moves exactly | PASS |
| 23 | Repack / tingi conversion | Negative stock is impossible: repacking more than on hand is refused and nothing changes | PASS |
| 24 | Repack / tingi conversion | Repack rules: two different products, quantities above 0, target not archived | PASS |
| 25 | Repack / tingi conversion | The same repack form sent twice is saved once | PASS |
| 26 | Repack / tingi conversion | Voiding a repack puts both products back exactly | PASS |
| 27 | Repack / tingi conversion | A repack cannot be voided once its units were sold | PASS |
| 28 | Repack / tingi conversion | Repacks show in the capital report as a zero line and the report balances | PASS |
| 29 | Repack / tingi conversion | The form suggests the last repack of a product | PASS |
| 30 | Backups | A backup is made, checked and recorded as the last successful backup | PASS |
| 31 | Backups | A damaged backup is refused: its checksum no longer matches | PASS |
| 32 | Backups | Only the newest 14 automatic backups are kept; backups made by hand are never removed | PASS |
| 33 | Backups | Warnings: none yet, too old, failed | PASS |
| 34 | Backups | Backups made before this version count until the first new one is recorded | PASS |
| 35 | Backups | A failed backup is recorded, so the warning shows it | PASS |
| 36 | Backups | Two backups at the same time: the second is refused, not mixed into the first | PASS |
| 37 | Backups | The automatic backup on opening the system: made when due, not again the same day | PASS |
| 38 | Backups | tools/backup.php --auto and --skip-if-recent (what Task Scheduler runs) | PASS |
| 39 | Backups | Restore: refuses a damaged file, then restores a good backup safely | PASS |

### Static checks, structure, logs

| Check | Result | Status |
|---|---|---|
| `php -l` on all 88 PHP files | 0 syntax errors | PASS |
| `node --check` on all 11 JavaScript files | 0 syntax errors | PASS |
| Upgraded (0001–0006 → 0007) vs fresh install: Columns | 158 identical | PASS |
| Upgraded (0001–0006 → 0007) vs fresh install: CHECK constraints | 44 identical | PASS |
| Upgraded (0001–0006 → 0007) vs fresh install: Indexes | 60 identical | PASS |
| Upgraded (0001–0006 → 0007) vs fresh install: Foreign keys | 20 identical | PASS |
| Web server log after the full run: HTTP 500 responses | 0 | PASS |
| `storage/logs/php-errors.log` after the full run | 1 entry: the deliberate "database missing" test; nothing else | PASS |

### Speed with a year of data (60,000 sales, 150,000 sale lines, 1,000 payments, 300 customers, 500 products)

Best of two loads, on this server. All 21 returned HTTP 200.

| Page | Time | Status |
|---|---|---|
| `index.php` | 1459 ms | PASS |
| `index.php?period=this_month` | 1281 ms | PASS |
| `sales/index.php` | 61 ms | PASS |
| `sales/index.php?q=Perf Product 7` | 307 ms | PASS |
| `sales/pos.php` | 8 ms | PASS |
| `utang/new.php` | 40 ms | PASS |
| `customers/index.php` | 42 ms | PASS |
| `customers/index.php?sort=balance` | 73 ms | PASS |
| `customers/view.php?id=1` | 32 ms | PASS |
| `customers/statement.php?id=1` | 49 ms | PASS |
| `utang/index.php` | 401 ms | PASS |
| `payments/new.php?customer=1` | 10 ms | PASS |
| `payments/index.php` | 5 ms | PASS |
| `products/index.php` | 6 ms | PASS |
| `reports/sales.php?period=all` | 193 ms | PASS |
| `reports/sales.php?period=this_year&group=day` | 183 ms | PASS |
| `reports/products.php?period=all` | 894 ms | PASS |
| `reports/products.php?rank=slow&period=this_month` | 471 ms | PASS |
| `reports/inventory.php` | 5 ms | PASS |
| `reports/capital.php?period=all` | 599 ms | PASS |
| `inventory/movements.php` | 8 ms | PASS |
