# Mobile QA Report: Sari-Sari Store IMS

**Tested version:** branch `claude/sari-sari-code-review-saz0oj`, the commit that adds this report (on top of `bd201ed`)
**Date:** December 1, 2026
**Scope:** the system on phones (320 to 430 px wide) and on desktop and laptop, the same admin account on
several devices at once, phone ↔ computer sync, the installable app (PWA), security through the remote
access path, and speed. Every reproducible issue that could be fixed safely was fixed and re-tested.

---

## Final result

| Category | Result | Issues |
|---|---|---|
| Mobile Responsiveness | **PASS** | 324 page/state checks at 6 phone sizes. Fixed: cart total drawn over the "+" button at 320 px, 258 touch targets under 44 px, 252 texts under 12 px, 7 places hidden behind the bottom bar, 27 fields covered by the on-screen keyboard (keyboard not detected on small phones). Left as designed: the category chip rows on the sale and utang screens scroll sideways (24 findings, 4 screens × 6 sizes). |
| Admin Login | **PASS** | Same admin on desktop 1920, laptop 1366 and phone at once; still exactly one admin account. Logout, 60-minute idle logout and password change end only the right sessions. Wrong passwords lock the login. |
| Mobile Navigation | **PASS** | Bottom bar (Home, Sell, Utang, Stock, Menu), full menu, back links, all 41 admin pages open on every device. |
| Dashboard | **PASS** | Figures match the database; a sale on the computer shows on the phone at the next load or auto-refresh (2 minutes). |
| Inventory | **PASS** | Add product, edit price, stock in (2 lines), stock out, count adjustment, stock history, weighted average cost, all by touch and checked in the database. |
| POS | **PASS** | Search, tap, quantity +/−, totals, change, complete sale; a double tap saves one sale; stock and sale cost recorded correctly. |
| Customer Utang | **PASS** | New customer with utang, balance, customer page, statement. |
| Payment Collection | **PASS** | Partial payment, "Pay the full balance", zero balance refuses a payment; profit counts the money when received (cash basis). |
| Database Synchronization | **PASS** | One database for computer and phone. Fixed: three two-device race conditions (BUG-01 to BUG-03 of the audit) and a stale edit form undoing another device's change. 30 of 30 tries correct for each race. |
| PWA Installation | **PASS** | Chrome reports the app installable; manifest, icons (192, 512, maskable), service worker, splash colours, iPhone tags; only static files cached; updates replace the old cache; offline page instead of old figures. Not done: a real install on a physical phone (see "Not tested"). |
| Security | **PASS** | HTTPS cookie flags, HSTS, CSP, no framing, CSRF, SQL injection (29 inputs), stored and reflected XSS, session fixation, locked login, 20 private paths and phpMyAdmin blocked through the tunnel, uploads cannot run PHP. Still open from the audit (needs your decision): SEC-01, one shared lockout for the single account. |
| Performance | **PASS** | Fixed: stock history query (dashboard 1,253 → 454 ms, stock history 613 → 26 ms with 48,000 sales). Added page compression for XAMPP and cache headers. Phone pages load in under 0.4 s on emulated slow 3G. |
| Desktop Compatibility | **PASS** | No regressions: desktop audit suite 277 pass, 2 not testable here; its 5 failures are the open audit items SEC-01 and BUG-04 to BUG-07, unchanged by this work. |

**Final assessment:** the mobile version is reliable and secure for daily store use: selling, utang,
payments, stock and monitoring from a phone, with the computer and phones on one database. All issues
found in this QA that could be fixed without changing business rules were fixed and pass regression.
Five older audit items remain and need your approval because they change rules or the security
design (see "Remaining issues").

---

## Counts

| | Test cases | Passed | Failed | Not tested |
|---|---:|---:|---:|---:|
| Phase 1: responsiveness (6 sizes × 54 checks) + cart overlap check (7 sizes × 2 screens) | 338 | 338 | 0 | 0 |
| Phase 2: admin on desktop, laptop and phone | 22 | 22 | 0 | 0 |
| Phase 3: store work on the phone (touch) | 36 | 36 | 0 | 0 |
| Phase 4: sync and two-device races | 19 | 19 | 0 | 0 |
| Phase 5: PWA | 15 | 15 | 0 | 0 |
| Phase 6: security | 19 | 19 | 0 | 0 |
| Phase 7: performance | 6 | 6 | 0 | 0 |
| **Phases 1–7** | **455** | **455** | **0** | **0** |
| Phase 8 regression: PHP tests | 43 | 43 | 0 | 0 |
| Phase 8 regression: phone suite (computer + Android + iPhone emulation) | 72 | 72 | 0 | 0 |
| Phase 8 regression: desktop audit suite | 284 | 277 | 5 (open audit items) | 2 |
| **Phase 8** | **399** | **392** | **5** | **2** |
| **All** | **854** | **847** | **5** | **2** |

The two "not tested" cases in the desktop suite: Apache folder rules (that suite runs on PHP's built-in
server; Phase 6 tested the same rules on Apache: all blocked) and Windows Task Scheduler (no Windows here).

**Fixed issues:** 12 (MQA-01 to MQA-12 below). **Remaining issues:** 5 from the earlier audit, plus the
items under "Not tested".

---

## How the testing was done

| Item | Detail |
|---|---|
| Where | This session's cloud container (Linux). No computer or phone of yours was connected, so nothing touched your real store data. |
| Data | Only throw-away databases: `sarisari_qa` (realistic QA store: products, customers, sales, utang, payments), `sarisari_audit` (fresh install for the desktop suite), `sarisari_perf` (QA data plus 3,000 products, 2,000 customers, 48,000 sales, 96,000 sale lines and 3,000 payments over a year), `sarisari_test` (PHP tests). Test records are named "QA…", "SY…", "PWA…". Probe records for XSS and CSRF were deleted afterwards. A database backup was taken before testing. |
| Web server | Apache 2.4 + PHP 8.3 + MariaDB 10.11, set up like XAMPP: the computer's site on port 8300 and the app-only remote-access site from `deploy/apache-remote-access.conf` on 8081 (what Tailscale or Cloudflare would connect to). HTTPS was tested through a local TLS proxy in front of it, as a tunnel would be. |
| Phones | Chromium (Playwright) with phone emulation: touch, mobile screen sizes 320×568, 360×800, 375×812, 390×844, 393×852, 430×932, Pixel 7 and iPhone 13 profiles. Real taps (`tap()`), on-screen keyboard simulated by shrinking the visual viewport. |
| Two devices | Separate logged-in browser sessions sending requests at the same moment (one session's requests queue behind each other in PHP, as on one real device). |
| Checks | Every result was checked in the database, not only on screen. A test only counts as PASS if it was run. |
| Admin account | The one existing QA admin. No admin was created; the admin row count was checked before and after (always 1). The password-change test changed the password and put it back. |

---

## Fixed issues

| ID | Severity | Where | Problem | Fix | Proof |
|---|---|---|---|---|---|
| MQA-01 | Medium | Sale and utang cart, 320–399 px | The line total ("₱34.00") was drawn on top of the "+" button. | On narrow phones the remove button moves up beside the product name; the steppers and total get their own row. | No overlaps at 7 sizes on both screens; `docs/qa-evidence/02-pos-cart-320-fixed.png` |
| MQA-02 | High | All forms, small phones | The on-screen keyboard was not detected at 320×568, so the bottom bar and sale bar stayed up and covered the field being typed in (27 fields). The keyboard shrink made the screen "landscape" and reset the detection. | Keyboard detection remembers the tallest height per screen width; bars hide while typing. | 7 keyboard fields × 6 sizes pass |
| MQA-03 | Medium | Many screens | 258 buttons, chips, steppers, page buttons and checkboxes under 44 px (hard to tap). | Touch screens get 44 px targets (`pointer: coarse`), desktop unchanged. | 0 small targets |
| MQA-04 | Low | Receipts, codes | 252 texts under 12 px on phones. | Minimum 12 px on screens (print unchanged). | 0 small texts |
| MQA-05 | Medium | Long pages | 7 places where the last rows or buttons stayed under the bottom bar or sale bar. | Extra bottom space when the bars are shown. | 0 hidden |
| MQA-06 | Critical | Void sale vs return (BUG-01) | Voiding a cash sale on one device while a return of it is saved on another could do both. | Voids lock first and read with READ COMMITTED (`Database::transaction(..., readCommitted: true)`). | 30/30 tries correct (was 1–3 of 10 wrong) |
| MQA-07 | High | Void utang vs payment (BUG-02) | An utang voided while a payment on it was saved could leave a negative balance. | Same as MQA-06, in `SalesService::void()` and `PaymentService::void()`. | 30/30 tries correct |
| MQA-08 | Medium | Two utang at once (BUG-03) | The second utang stored the wrong "previous balance" (wrong receipt). | `SalesService::record()` reads the balance after the lock, with READ COMMITTED. | 30/30 tries correct (was 3–7 of 10 wrong) |
| MQA-09 | High | Product and customer edit forms | An edit form left open on the phone, saved after the computer changed the same product, silently put back the old values (₱16.00 price became ₱15.00 again). | The form carries a fingerprint of the details it was opened with; if they changed since, nothing is saved and the form reloads with the current details and a message. Stock, sales, restocks and cost handling are not affected; a form or script that sends no fingerprint is saved as before. | P4-09 to P4-12; PHP test; `docs/qa-evidence/06-edit-conflict-refused-393.png` |
| MQA-10 | Medium | Dashboard, stock history, stock out, adjust | The stock movement list joined the whole ledger before picking 50 rows: 0.6–0.75 s per list with 99,000 movements, run on every dashboard load. | The page of movements is chosen first (by id), then only those rows are joined. | Identical results on 361 filter/page combinations in 2 databases; times below |
| MQA-11 | Medium | Every page on mobile data | Pages were compressed only if the server was set up for it; XAMPP has compression off by default, so the sale screen could be 1.6 MB instead of 68 KB. | `.htaccess` turns compression on whenever Apache's mod_deflate is loaded; the guide shows how to switch it on in XAMPP. | Tested on an Apache with no global compression (like XAMPP): pages, CSS, JS, manifest and service worker compressed; with the modules off, everything still works uncompressed |
| MQA-12 | Low | Static files | Styles, scripts and icons had no cache lifetime, so browsers had to guess. | `assets/.htaccess`: versioned files (`?v=`) are cached for a year, unversioned ones are checked every time. | Headers verified. No measurable speed change in Chromium (it already reused the files), so this is a safeguard |

---

## Phase results

### Phase 1: Responsiveness (338 checks, all pass after fixes)
At each of the six sizes: 41 admin pages, 3 login pages, the POS cart, the open menu, a confirmation
dialog and 7 forms with the keyboard open. Checked: no page wider than the screen, no overlapping
controls, touch targets ≥ 44 px, text ≥ 12 px, nothing under the bottom bar or sale bar, focused field
visible above the keyboard. Before fixes: 258 small targets, 252 small texts, 7 hidden, 27 covered by
the keyboard, 1 overlap (cart). After: 0, apart from the 24 designed sideways-scrolling chip rows.

### Phase 2: Admin on three devices (22/22)
Desktop 1920×1080, laptop 1366×768 and Pixel 7 logged in at once; all 41 pages on each; nine
simultaneous page loads; same record shown on all three; phone logout ends only the phone; Back after
logout shows the login page; all 41 pages redirect a logged-out phone to login; logged-out POST
refused; laptop idle 61 minutes logged out, desktop not; password changed on the phone logs out the
desktop and keeps the phone; password restored; one admin row throughout; wrong password refused.

### Phase 3: Store work on the phone (36/36)
By touch on a Pixel 7, each checked in the database: add product (₱9.00, cost ₱6.50, 20 pcs),
opening stock in the ledger, edit price to ₱10.00, stock in two items (average cost
(20 × 6.50 + 10 × 7.00) / 30 = ₱6.6667), stock out 2 (with confirmation), count adjustment to 27, stock
history, product search; POS search, 3 × ₱10 + ₱16 = ₱46, minus to ₱36, cash ₱50 → change ₱14, double
tap saves one sale, stock deducted, sale cost = ledger value; utang for a new customer ₱36, customer
page, partial payment ₱15 → balance ₱21, "Pay the full balance", statement, no payment on zero
balance; cash sales +₱36, utang +₱36 kept apart, payments +₱36, received +₱72, cost of goods and gross
profit exact, sales report matches the database; after a price change and a dearer restock the old sale
keeps its price and cost and reported profit does not change; ledger = stock.

### Phase 4: Sync between computer and phone (19/19)
Product added on the PC shows on the phone; phone sale updates PC stock and Recent transactions; PC price
change used by the phone POS at once; utang on the PC, payment on the phone, balance on both; stock in
on the phone seen on the PC; void on the PC seen on the phone with stock back; no duplicate records; stale
product and customer edit forms refused (MQA-09) and saving again works. Two-device races (30 tries each
where marked): two utang at once (30), void utang vs payment (30), void sale vs return (30), last unit
sold twice (5), same balance paid twice (5), same form token twice (5), full payment vs return (5).

### Phase 5: PWA (15/15)
Manifest type and fields, splash colours, icon sizes match their files, 192/512/maskable present, service
worker active and controlling, Chrome installability check passes, iPhone tags, cache holds only static
files and the offline page, one versioned cache, a record added on the computer shows on the next phone
load (no stale copy), offline shows "No connection" (no old figures), a changed style file installs a
new worker and deletes the old cache, POST never handled by the worker, worker script not cached.

### Phase 6: Security (19/19)
Through the HTTPS tunnel: session cookie `Secure; HttpOnly; SameSite=Strict`; HSTS, CSP, X-Frame-Options,
nosniff, Referrer-Policy; `app/config.php`, `.git`, `storage/`, `uploads/`, `database/`, docs, tests,
tools, deploy files and `.htaccess` blocked (20 paths); phpMyAdmin and anything outside `/sarisari`
blocked; a PHP file dropped into `uploads/products` cannot run. On the phone: SQL injection in login and
29 search/id inputs (no error, no leak, tables intact), new session id at login, cookie hidden from
scripts, stored XSS in customer name/address on 7 pages and reflected XSS in 5 parameters never run,
CSRF missing/forged token refused, form posted from another website refused, login locks after repeated
wrong passwords and refuses even the right one while locked.

### Phase 7: Performance (6/6)

| Measurement | Before | After |
|---|---:|---:|
| Dashboard, server time, 48,000 sales | 1,253 ms | 454 ms |
| Stock history page, server time | 613 ms | 26 ms |
| Stock history page 300 | 620 ms | 35 ms |
| Sale screen with 3,000 products, transferred | 1,626 KB if not compressed | 68 KB compressed |
| Phone pages on emulated slow 3G (QA data, first visit, no worker) | n/a | 185–355 ms each, 5–11 KB of HTML |

Checks: identical stock-history results before/after (361 cases), dashboard under 0.5 s on the large
database, compression active from `.htaccess` alone, site still works without the modules, versioned
assets cached for a year, phone pages under 0.4 s on slow 3G. Each phone page makes 3 to 6 requests
(the page plus 2 to 5 static files, which the installed app serves from the phone). The capital
report takes 0.7 s on the large database because it re-checks the whole ledger on purpose; left as is.

### Phase 8: Regression
`php tests/run.php` 43/43 (1 new test for MQA-09); phone suite 72/72; desktop audit suite 277 pass, 5
open audit items, 2 not testable here; Phases 2–6 and the cart check re-run on the final code, all pass;
`php -l` on every changed PHP file and `node --check` on every script: no errors. A first regression
run caught a problem in the MQA-09 fix (forms without the new field were refused); it was fixed and the
whole suite re-run.

---

## Remaining issues (need your decision; not changed)

| ID | Severity | What | Why not fixed here |
|---|---|---|---|
| SEC-01 | Medium | Wrong passwords from any device lock the single account for 15 minutes (someone on the Wi-Fi could keep the owner locked out). | Changes the login security design. |
| BUG-04 | Medium | Sales history totals ignore returns (the Cash & profit report is right). | Changes how a business total is shown. |
| BUG-05 | Low | Renaming a product changes the name on old receipts. | Needs a database change to sale lines. |
| BUG-06 | Low | Renaming the "Cigarettes" category turns off the cigarette rules. | Changes a business rule. |
| BUG-07 | Low | Voiding a stock-in can shift the purchase price in the 4th decimal. | Changes costing logic. |

Details and proposed fixes are in `SYSTEM_AUDIT_REPORT.md`.

## Not tested

| What | Why | Covered instead by |
|---|---|---|
| Real iPhone (Safari/WebKit) and real Android phones | No physical devices here; WebKit is not installed | Chromium phone emulation (screen, touch, user agent) at 6 sizes plus Pixel 7 and iPhone 13 profiles |
| Tapping "Install app" / Add to Home Screen and opening it standalone | Needs a real phone | Chrome's own installability check (no errors), manifest and icon checks |
| Tailscale and Cloudflare over the internet | No accounts or internet tunnel here | The same app-only Apache site behind a local HTTPS proxy |
| XAMPP on Windows | No Windows here | Apache 2.4 on Linux set up like XAMPP, including a copy without global compression |
| Battery, real mobile network, low-memory phones | Not measurable here | Throttled network emulation |

---

## Files modified

| File | Change |
|---|---|
| `assets/css/app.css` | MQA-01, 03, 04, 05: narrow-phone cart layout, touch sizes, minimum text, bottom space |
| `assets/js/app.js` | MQA-02: on-screen keyboard detection per screen width |
| `app/Core/Database.php` | `transaction()` can run with READ COMMITTED (MQA-06 to 08) |
| `app/Services/SalesService.php`, `app/Services/PaymentService.php` | Record and void with READ COMMITTED (MQA-06 to 08) |
| `app/Core/ChangedElsewhere.php` (new) | The "changed on another device" error (MQA-09) |
| `app/Services/ProductService.php`, `app/Services/CustomerService.php` | Edit fingerprints and the check inside the save (MQA-09) |
| `products/form.php`, `customers/form.php` | Send the fingerprint; reload with the current details when refused (MQA-09) |
| `app/Services/InventoryService.php` | Stock history picks its page first (MQA-10) |
| `.htaccess` | Compression when mod_deflate is on (MQA-11) |
| `assets/.htaccess` (new) | Cache headers for static files (MQA-12) |
| `tests/test_mobile.php` | Test for MQA-09 |
| `docs/MOBILE_AND_REMOTE_ACCESS.md` | Known limits updated; how to switch on compression in XAMPP |
| `SYSTEM_AUDIT_REPORT.md` | Note that BUG-01 to BUG-03 are fixed |
| `MOBILE_QA_REPORT.md` (new), `docs/qa-evidence/*.png` (new) | This report and its screenshots |

No database changes (no migration), no change to how sales, utang, payments, costs or profit are
calculated, and no historical record was changed.

## Screenshots and evidence

| File | Shows |
|---|---|
| `docs/qa-evidence/01-dashboard-320.png` | Dashboard on the smallest phone (320×568) |
| `docs/qa-evidence/02-pos-cart-320-fixed.png` | Sale cart at 320 px after MQA-01 |
| `docs/qa-evidence/03-customer-statement-390.png` | Customer statement on a phone |
| `docs/qa-evidence/04-stock-history-390.png` | Stock history as cards |
| `docs/qa-evidence/05-sales-report-390.png` | Cash and profit report |
| `docs/qa-evidence/06-edit-conflict-refused-393.png` | MQA-09: stale edit refused with the current details |
| `docs/qa-evidence/07-menu-430.png` | Full menu from the bottom bar |
| `docs/qa-evidence/08-offline-430.png` | No connection page (no old figures) |

The test scripts and their raw results (JSON, logs) were kept in the session's scratch folder; they
are not part of the system.
