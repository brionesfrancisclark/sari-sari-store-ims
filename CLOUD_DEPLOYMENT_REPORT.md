# Cloud deployment report: free public website (no XAMPP)

Date: December 2026. Step-by-step guide: [docs/CLOUD_DEPLOYMENT.md](docs/CLOUD_DEPLOYMENT.md).

**Status: the code is ready and tested; the website is NOT live yet.** Creating the free accounts
(TiDB Cloud and Render) needs the owner's own sign-in, and the real store data is on the store computer,
which the deployment environment cannot reach. The live address will be listed here only after it has been
opened and tested.

## 1. What was inspected

The whole project was read to see what ties it to one computer:

| Dependency on the store computer | Where | Cloud solution |
|---|---|---|
| Logins kept as files | `app/bootstrap.php` (`storage/sessions`) | Kept in the database (`sessions` table, `DatabaseSessionHandler`), with the same one-page-at-a-time locking as file sessions |
| Product photos kept as files | `ProductImages` (`uploads/products`) | Kept in the database (`product_images`) under the same random name; served by `image.php` |
| Backups made with `mysqldump` (`proc_open`) | `BackupService` | Made by PHP itself (`BackupService::dumpWithPhp`), same file format, downloaded from the Backups page |
| Backup status file | `storage/backups/backup-status.json` | Kept in the database (`app_settings`) |
| Database password in `app/config.php` | `app/config.php` (git-ignored) | `app/config.cloud.php` reads environment variables; no secret in GitHub |
| HTTPS seen only through a tunnel on 127.0.0.1 | `is_https()` | `app.behind_https_proxy`: Render's HTTPS front end is trusted; plain http redirects to https |
| Database created by `tools/install-db.php` as MariaDB root | install-db | Shared `App\Core\Schema`; the website creates/updates its tables at start (`tools/cloud-schema.php`) |
| First-run admin creation (`setup.php`) | public on the internet | Closed on the cloud website unless `SARISARI_ALLOW_SETUP=1` |
| Apache `.htaccess` rules | every folder | Same Apache (php:8.3-apache image), `.htaccess` honoured |

The database uses DECIMAL money, foreign keys, 45 CHECK rules, ENUMs, `ON UPDATE CURRENT_TIMESTAMP`,
`SELECT ... FOR UPDATE` and READ COMMITTED transactions, with no triggers or stored procedures.

## 2. Architecture chosen, and why

**Render free web service (Docker: PHP 8.3 + Apache) + TiDB Cloud Starter (MySQL-compatible).**

- **No rewrite.** TiDB speaks the MySQL protocol and SQL, so every query, the services layer and all business
  rules run unchanged. The schema loads as it is, with three small, automatic adjustments (section 5).
- **No credit card** on either service, and no automatic charges: without a payment method TiDB throttles
  at the free limit instead of billing.
- **Everything except account sign-up can be automated and tested** (Docker image, migration tool, tests).
- **Same server software as XAMPP** (Apache + PHP 8.3), so `.htaccess` security rules keep working.

Options rejected:

| Option | Why not |
|---|---|
| InfinityFree (free PHP + MySQL hosting) | `exec`/`proc_open` are disabled (the backups need them) ([forum](https://forum.infinityfree.com/t/request-to-enable-the-proc-open-function/108825), [forum](https://forum.infinityfree.com/t/the-exec-php-function-has-been-disabled-on-your-server/83332)). Its browser check (`aes.js`, `__test` cookie) breaks PWA manifests and service workers ([official limitations thread](https://forum.infinityfree.com/t/browser-security-system-features-and-limitations/49353), [manifest report](https://forum.infinityfree.com/t/pwa-manifest-file-returning-html-security-challenge-instead-of-json/121195)). Accounts with too few visits are suspended, then deleted ([forum](https://forum.infinityfree.com/t/what-is-the-time-limit-for-deleting-an-inactive-account/7165.md)). No remote MySQL and no cron ([review](https://freewebhostingreport.com/blog/infinityfree-review/)) |
| Supabase / Neon (PostgreSQL) | Would need many MySQL-specific queries and the schema rewritten for PostgreSQL. That is a large change with a high risk to the money and stock rules, and it isn't needed |
| Aiven free MySQL | Free MySQL is being retired: no new services from Nov 6, 2026 ([Aiven](https://aiven.io/free-mysql-database), [docs](https://github.com/aiven/aiven-docs/blob/main/docs/products/mysql/concepts/mysql-free-tier.md)) |
| Koyeb free instance | Card requirement unclear: Koyeb's own pages disagree ([pricing](https://koyeb.com/pricing), [FAQ](https://www.koyeb.com/docs/faqs/pricing)). The Docker image here also runs on Koyeb unchanged if preferred |

Known trade-off: the Render free service sleeps after 15 idle minutes, and the first visit then takes up to
about a minute ([Render free tier](https://agentdeals.dev/vendor/render), [details](https://justinmckelvey.com/blog/is-render-free)).
No data is lost, because nothing is kept on the web server. An optional uptime ping to `/health.php` (which
reads no data) keeps it awake.

## 3. Changes made (all features and business rules kept)

New files:
- `Dockerfile`, `.dockerignore`, `deploy/cloud/` (Apache, PHP, start script), `render.yaml` (Render Blueprint)
- `app/config.cloud.php`: settings from environment variables only
- `app/Core/DatabaseSessionHandler.php`: logins in the database, locked per session like file sessions
- `app/Core/Schema.php`: creates or updates tables (shared by `install-db.php` and the cloud tools), with the TiDB adjustments
- `database/migrations/0008_cloud_sessions_images_settings.sql`: tables `sessions`, `product_images`, `app_settings` (also in `schema.sql`)
- `image.php`: serves photos kept in the database. It accepts only a random 32-hex name, returns 404 otherwise, and sends `sandbox` CSP
- `health.php`: health check without database access
- `tools/cloud-schema.php`: runs when the website starts; creates or updates tables and never deletes data
- `tools/cloud-migrate.php` / `.bat`: copies and verifies the data (section 4)

Changed:
- `Database::connect()`: optional TLS with certificate verification; `setConnection()` for the migration checks
- `BackupService`: PHP backup engine; status in the database on the website
- `ProductImages`: database storage on the website; a photo missing on disk is served from the database
- `bootstrap.php`: database sessions, errors to the host's log, HTTP→HTTPS redirect
- `is_https()`, `DatabaseUnavailable`: cloud wording and proxy trust
- `setup.php`: closed on the website; `account/backups.php`: cloud wording (download every backup)
- `.htaccess`: also refuses `Dockerfile`

On the store computer (XAMPP), nothing changes except that `tools\setup.bat` adds three empty tables.

## 4. Data migration

`tools/cloud-migrate.php`, run on the store computer, does the following:
1. Requires the local database to be up to date.
2. Makes a full local backup first.
3. Connects over TLS with the certificate verified.
4. Creates the schema.
5. Refuses to write into a cloud database that already holds different data. `--replace` backs that data up first and asks for `REPLACE`.
6. Copies every table with its original IDs and keeps the next record numbers.
7. Copies photos from `uploads/products`.
8. Verifies every table by count and a SHA-256 checksum on both sides.
9. Reads back every photo and compares its SHA-256 hash.
10. Checks that there is exactly one admin, with the same username and password hash.
11. Runs the Capital report's consistency checks on the cloud copy.

It writes a report with no secrets.

The **real migration** runs on the store computer in step 2 of the guide. Its report is saved there
(`storage\logs\cloud-migration-<date>.txt`).

**Rehearsal** (in the deployment environment): a copy of the QA test database (not real data) was moved to
TiDB v8.5.1 over TLS with a verified certificate.

| Table | Records | Result |
|---|---|---|
| admin | 1 | MATCH |
| categories | 8 | MATCH |
| conversions | 1 | MATCH |
| customers | 11 | MATCH |
| customer_payments | 12 | MATCH |
| expenses | 2 | MATCH |
| payment_allocations | 13 | MATCH |
| products | 61 | MATCH |
| restocks / restock_items | 12 / 17 | MATCH |
| sales / sale_items | 93 / 174 | MATCH |
| sale_returns / sale_return_items | 1 / 1 | MATCH |
| stock_movements | 262 | MATCH |
| product photos | 5 | MATCH (each read back) |

Result: one admin account (same password hash); the Capital report record checks all passed.

Further checks:

| Scenario | Result |
|---|---|
| Second run | "already holds exactly the same data", nothing copied |
| Changed source data without `--replace` | Refused, nothing copied |
| `--replace` | Backup of the cloud data made first; after replacing, all tables MATCH |
| Wrong certificate authority | Connection refused |
| Next record numbers | Same as the source (`AUTO_INCREMENT` 94 for sales) |
| Website backup from TiDB, loaded into MariaDB | Loads, with the 42 CHECK rules the cloud database has (the 3 TiDB leaves out stay enforced by the system code) |
| PHP backup engine on MariaDB, round trip | `CHECKSUM TABLE` identical for sales, items, movements, payments, products and admin |

## 5. Database compatibility (TiDB)

- **Foreign keys** are enforced (tested: an orphan payment allocation is refused).
- **CHECK rules** are off by default in TiDB. The tools switch them on (`tidb_enable_check_constraint`) when
  the account may do so. Tested: a second admin row is refused (`chk_admin_single_row`), and so is a restock
  movement with a negative quantity.
  - A rule written as `CASE ... END` is given to TiDB as `(CASE ... END) = 1`, which is the same rule.
  - TiDB refuses three rules that check a column also used by a foreign key: `chk_sales_payment`,
    `chk_conversions_products` and `chk_movements_links`. These are left out of the cloud database and
    reported. The services layer already enforces all three before every save (cash/utang payment rules,
    repack products, movement links). This was covered by the 43 automated tests and the browser tests below.
  - If TiDB Cloud does not let the account switch CHECK rules on, the tool says so. The single-admin rule and
    the other checks are then enforced by the system code, as above.
- **Record numbers**: tables use `AUTO_ID_CACHE=1`, so IDs continue one by one (the new sale after
  migration was #94, following #93).
- **Transactions**: TiDB's pessimistic transactions honour `SELECT ... FOR UPDATE` and READ COMMITTED.
  The duplicate-submit and stale-edit tests pass.

## 6. Security report

| Requirement | How it is met | Tested |
|---|---|---|
| HTTPS | Render's certificate. `http://` redirects (301) to `https://`; HSTS for one year | Redirect, header |
| Authentication | Same single admin and bcrypt hash. Login lockout after 5 wrong passwords. Idle logout after 60 minutes. Web setup is closed, so nobody can create an admin on the public site | Login, logout, setup 403 |
| Sessions | In the database. Cookie is `Secure`, `HttpOnly`, `SameSite=Strict`; strict mode (unknown IDs refused); expired sessions removed | C-02, C-03, C-20 |
| CSRF | Unchanged: per-session token on every form, plus once-only form tokens | Existing tests |
| SQL injection | Unchanged: prepared statements only. The migration and backup tools also use bound values or whitelisted identifiers | Code review |
| XSS | Unchanged: output escaping and a strict CSP (`script-src 'self'`). Photos are served with `nosniff` and a `sandbox` CSP | Headers |
| Passwords | bcrypt (`password_hash`), unchanged. The DB password lives only in Render's encrypted environment settings and is never in GitHub, the image or the browser | `grep` of the image: no secrets |
| Database access | TLS required, certificate verified. The website has its own least-privilege user with no DROP, on one database only. Root is used only on the store computer, for the migration | DROP refused for the website user; wrong CA refused |
| Private files | `.htaccess` refuses `app/`, `tools/`, `database/`, `storage/`, `docs/`, `*.sql`, `*.md`, `Dockerfile`, dot files; no folder listings; TRACE off; `ServerTokens Prod`; no `X-Powered-By` | 403 for each |
| Backups | Weekly download plus TiDB's own backups. The migration backs up both sides before any replace | C-18, `--replace` |
| Free-service risk | No payment method on either service, so no automatic charges | — |

Residual risks:
- The free database endpoint is public, as Render free has no fixed IP to allow-list. It is protected by
  TLS, a long password and a least-privilege user.
- The cloud website is a single admin account on the internet: use a strong password.

## 7. Test results

**Automated suite** (`tests/run.php`, MariaDB, XAMPP mode): **43 passed, 0 failed**. It covers returns,
repacks, mobile, and backups including restore.

**Cloud website** (the Docker image, against TiDB v8.5.1 with TLS, through a local HTTPS front end standing in
for Render, using Chromium on a desktop and a Pixel 7 profile): **35 / 35 passed**.

| ID | Check | Result |
|---|---|---|
| C-01 | Log in with the migrated admin account and the same password | PASS |
| C-02 | Session cookie is Secure, HttpOnly, SameSite=Strict | PASS |
| C-03 | Logins are stored in the database | PASS |
| C-04 | Log in on a phone at the same time | PASS |
| C-05 | Dashboard shows the migrated data | PASS |
| C-06 | 13 main pages open: products, customers, utang, sales, stock history, cash & profit, capital, expenses, stock-ins, payments, categories, account | PASS |
| C-07 | A migrated photo is served from the database, cached as immutable | PASS |
| C-08 | Bad or unknown photo names return 404 | PASS |
| C-09, C-10 | A photo uploaded on the PC is stored in the database and shows on the phone | PASS |
| C-11 | A cash sale on the phone updates stock and the PC dashboard | PASS |
| C-12 | Record numbers continue after the migrated ones | PASS |
| C-13 | Stock-in at a new cost leaves the earlier sale's cost unchanged | PASS |
| C-14 | Utang shows on the phone and is not counted as a paid sale | PASS |
| C-15 | A partial payment gives the right balance (₱14 − ₱5 = ₱9) | PASS |
| C-16 | The same sale form sent 3 times at once is saved once | PASS |
| C-17 | A stale edit is refused and the other device's change is kept | PASS |
| C-18 | A backup made by PHP on the website downloads complete | PASS |
| C-19 | Backup status survives restarts | PASS |
| C-20 | After a web server restart: still logged in, data and photos still there | PASS |
| C-21 | PWA: manifest, service worker installed | PASS |
| C-22 | After logout, pages require login | PASS |
| C-23 | Exactly one admin account | PASS |
| C-24 | No JavaScript errors | PASS |

The same 35 checks also passed with the least-privilege database user.

**Not tested yet:** the real Render and TiDB Cloud services, and the owner's real data. These need the owner's
accounts and the store computer (guide steps 1 to 5). The live address will be tested when they are done.

## 8. Free plan limits

See the table in [docs/CLOUD_DEPLOYMENT.md](docs/CLOUD_DEPLOYMENT.md#free-plan-limits).

Sources:

**Render**
- [hostafrica](https://hostafrica.co.za/blog/web-development/render-free-tier-hcode/)
- [agentdeals](https://agentdeals.dev/vendor/render)
- [justinmckelvey](https://justinmckelvey.com/blog/is-render-free)
- [temps.sh](https://temps.sh/blog/render-pricing-2026)
- [convika](https://convika.com/compare/render-free-tier-production/)

**TiDB**
- [TiDB Cloud Starter FAQ](https://docs.pingcap.com/tidbcloud/serverless-faqs/)
- [TiDB pricing](https://www.pingcap.com/pricing/)
- [srvrlss](https://www.srvrlss.io/provider/tidb/)
- TiDB docs on [constraints](https://docs.pingcap.com/tidb/dev/constraints/) and [foreign keys](https://docs.pingcap.com/tidb/dev/foreign-key/)

**Koyeb**
- [Koyeb pricing FAQ](https://www.koyeb.com/docs/faqs/pricing)
- [scale to zero](https://www.koyeb.com/docs/run-and-scale/scale-to-zero)

Neither Render nor TiDB promises that its free plan is permanent.
