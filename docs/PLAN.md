# Sari-Sari Store Inventory Management System — Plan

Approved on 2026-11-25. Every development phase follows this design; if the design changes, update this file first.

## Decisions

| Topic | Decision |
|---|---|
| Selling unit | One unit per product (piece, sachet, can…). Items bought by the box are converted to pieces when restocking. |
| Utang (credit) | Included from Phase 8 (changed at the owner's request; first plan: cash only). Each customer has one account with one continuous ledger. Customers may take more on utang while they still owe; there is no credit limit. |
| Sales figures | **Cash basis** from Phase 8: sales and profit count money actually received (cash sales and utang payments). Goods taken on utang are not sales until they are paid. |
| Operating expenses | Recorded from Phase 8 (rent, kuryente, wages...), so net profit can be shown: gross profit − the expenses recorded. |
| Cigarettes | Phase 9: one more default category, "Cigarettes", in the same categories and products tables (no separate module, no new table, no "Tobacco Products" category). A cigarette product also has a **brand** (required) and a **variant** (optional), and its packaging is its selling unit: **pack** or **carton**. A pack and a carton of the same brand are two products with their own stock and prices (one selling unit per product). Everything else (stock in/out, adjustments, history, alerts, prices, cash sales, utang, payments, receipts, reports) works exactly as for any product. The rules apply to the category named "Cigarettes". |
| Discounts (tawad) | Not included: prices are fixed. |
| Expiry dates | Not tracked: expired items are written off with a stock adjustment. |
| Returns (Phase 10) | Some or all items of a cash sale or an utang can be returned. The sale is never changed: the return is its own record (R-000001). Cash sale: refunded in cash. Utang: the value comes off what that utang still owes, the rest (already paid) is refunded in cash. Resalable items go back to stock at the cost they left with; damaged ones are recorded as a damaged stock loss. Returns count in reports on the day of the return, so past periods never change. A sale or utang with returns can no longer be voided, and a payment cannot be voided once a later return on its utang relied on it. |
| Repack / tingi (Phase 10) | A repack turns units of one product into units of another (1 pack → 20 sticks). The source units leave at their share of the stock value and exactly that value comes into the other product (weighted average), so the total inventory value is unchanged. Voidable while the new units are still on hand. The smaller unit is its own product with its own price. |
| Backups (Phase 10) | Automatic daily backups (Windows Task Scheduler via `tools/schedule-backup.bat`, plus one when the dashboard opens and the last is over a day old), a Backups page (make, download, list, status), warnings after 26 h (yellow) and 72 h or a failure (red), the newest 14 automatic copies kept, an optional second folder (`backup.copy_to`), a SHA-256 checksum in every backup checked when made and before a restore. Restoring stays on the store PC (`tools/restore.bat`), never from a browser. |

## Environment

- XAMPP at `C:\xampp`: PHP 8.5.12 (PDO MySQL) and MariaDB 10.11.16.
- Project folder `C:\xampp\htdocs\sarisari`, opened at `http://localhost/sarisari`.
- XAMPP defaults the app works around:
  - The `php.ini` time zone is Europe/Berlin → the app forces Asia/Manila in PHP and on every database connection.
  - MariaDB is not in strict SQL mode → the app turns strict mode on for its own connection.
  - PHP sessions share `C:\xampp\tmp` and are cleaned up after 24 minutes → the app keeps its own sessions in `storage/sessions`.
  - PHP shows error details in the browser → the app hides them and logs them to `storage/logs/php-errors.log`.
  - MariaDB `root` has no password → the app uses its own database user, `sarisari_app`, which can only read and write the store database.
  - PHP's GD image library is off → uploaded images are checked by content on the server, and the browser shrinks large photos before uploading.
- Database changes ship as files in `database/migrations`. `tools/install-db.php` applies the ones a database has not had yet and keeps all data. A database made without it (e.g. `schema.sql` imported in phpMyAdmin) has no record of updates: install-db then checks one column each update adds (`migration_present()`) and records those instead of re-running them, so **every new migration needs its marker there**.
- **Moving computers / GitHub:** `app/config.php` (database password), `storage/` data and `uploads/products` are never committed (`.gitignore`); `app/config.example.php` is. On a new computer `tools/setup.bat` runs install-db, which first creates `app/config.php` with a random password when it is missing (the browser shows a "Set up this computer first" page until then). Data moves as one zip from `tools/backup.bat` (mysqldump `database.sql` + `photos/` + `backup-info.txt`, written with Phar so no zip extension is needed) and `tools/restore.bat` (asks for YES, makes a safety backup, drops and recreates the database, loads the dump with `USE`/`CREATE DATABASE` lines removed and `mysql --one-database`, checks the tables arrived, runs install-db for missing updates, copies photos; refuses backups from a newer system version). Logic in `App\Services\BackupService`. Automated tests run against a separate `sarisari_test` database (set by the `SARISARI_DB_NAME` environment variable), never the real one.

## 1. Requirements

| Objective | How the system meets it |
|---|---|
| Monitor products and stock | A product list that shows current stock, with search and filters by category and stock status |
| Track puhunan | Every restock records what was paid. Each product keeps the total cost of the stock on its shelf |
| Accurate sales and profit | Each sale line saves the selling price **and** the cost at that moment, so later price changes never change past results |
| Best-selling and fast-moving | Dashboard lists and charts, and a Product Performance report: units sold, number of sales, sales, profit and units sold per day |
| Low and out of stock | A reorder level for each product, dashboard alerts and a printable restock list |
| Track every movement | An inventory ledger: one row for every stock change, showing the balance after it |

**Assumptions:** one store and one PC running XAMPP (the system can also be opened on a phone over the store Wi-Fi); the owner is both the admin and the cashier; amounts are in pesos and centavos, with no VAT computation.

**Left out on purpose:** supplier records (the supplier is a text field on each restock), multiple stores, discounts, expiry tracking, credit limits and interest on utang. (Receipts, expenses and utang were added in Phase 8.)

## 2. Architecture

Plain PHP 8.5 with PDO, MariaDB (InnoDB tables, utf8mb4), HTML, CSS and plain JavaScript. No framework, no Composer and no CDN: every file is stored locally, so the system runs without internet.

**Structure: page files that call a service layer**

```
Browser (PC, or phone on the store Wi-Fi)
   │  open a page / submit a form
   ▼
Page file, e.g. products/index.php       ← short page script
   1. app/bootstrap.php: config, Asia/Manila time, session, login check
   2. POST: verify CSRF token → validate → call a service → redirect with a message
   3. GET:  get data from services → render HTML inside the shared layout
   │
   ▼
Services (app/Services)                  ← all business rules and SQL live here
   │  PDO prepared statements, transactions
   ▼
MariaDB 10.11
```

- **Only one place changes stock.** All stock changes go through `InventoryService`. Each change runs in one transaction: lock the product row, check the rule (for example, that there is enough stock), write a ledger row, then update the product's stock and stock value. Either all of it saves or none of it does.
- **Transactions are never edited or deleted.** To undo a sale or restock, void it, which writes a reversing ledger entry. Stock corrections are adjustments with a reason.
- **JavaScript** builds the POS cart and the restock form, filters products while typing, and computes totals and change. The server recalculates and re-checks everything using prices from the database, never prices sent by the browser.
- **Security:**
  - A first-run setup page creates the single admin account and then closes. There is no registration page, and the database refuses a second admin account.
  - Passwords are stored with `password_hash()`. Login locks for 15 minutes after 5 wrong tries.
  - **Forgot password, without email:** setup gives the admin a one-time **recovery code** (16 characters, stored only as a hash) to write down or print. On the Forgot password page, the username plus that code creates a **reset token**: 32 random bytes, stored only as a SHA-256 hash, valid for 15 minutes, usable once. Creating a token cancels any earlier one, and so does changing the password. The token travels only inside the form, never in a link, so it cannot end up in the web server's logs. Setting the new password uses up the recovery code and shows a new one. Wrong codes lock the Forgot password page for 15 minutes after 5 tries, separately from the login lockout. The admin can create a new recovery code under Account. If the code is lost too, `tools/reset-password.bat` on the store PC sets a temporary password.
  - The session ID is renewed at login, cookies are HttpOnly and SameSite, and an idle session logs out (adjustable in `app/config.php`). Changing the password logs out every other device.
  - Every form carries a CSRF token, all output is escaped, all SQL uses prepared statements, and a Content-Security-Policy header blocks injected scripts.
  - Errors are logged, not shown on screen. The `app/`, `database/`, `docs/`, `storage/` and `tools/` folders are blocked from the browser.
- **Responsive design:** the CSS is designed for phones first. On a phone, the sidebar becomes a menu button, wide tables scroll sideways (a shadow shows there is more), and the POS puts the product list above the cart.
- **Light and dark themes:** every colour is a CSS variable with a light and a dark value. The button in the top bar switches themes. The choice is saved on the admin account, so it comes back after logging out and in, on any device. A cookie keeps the login page in the same theme on that device. Until a theme is chosen, the device's own setting is followed. Printouts always use the light theme.
- **Feedback:** confirmation dialogs before voids, deletes and stock changes; success and error messages with a close button; a spinner on the button while a form is being sent; empty-state messages with the next step; form errors shown under each field, both before sending (in the browser) and after (from the server).

## 3. Database

Thirteen InnoDB tables. IDs are auto-increment `INT UNSIGNED`. Money is `DECIMAL`, never `FLOAT`. The exact definitions, including every CHECK constraint, are in `database/schema.sql`.

```
categories     1 ──< products          a category has many products
restocks       1 ──< restock_items     a restock has many lines
products       1 ──< restock_items
sales          1 ──< sale_items        a sale has many lines
products       1 ──< sale_items
products       1 ──< stock_movements   the full history of each product
restock_items  1 ──< stock_movements   the restock entry, and its void if any
sale_items     1 ──< stock_movements   the sale entry, and its void if any
customers      1 ──< sales             utang transactions (sales of type credit) belong to a customer
customers      1 ──< customer_payments
customer_payments 1 ──< payment_allocations >── 1 sales   a payment is split across utang transactions
expenses       stands alone
admin          stands alone: exactly one row
password_resets  stands alone: reset tokens for the one admin
```

Every foreign key is `ON DELETE RESTRICT`, so nothing with history can be deleted. A category with products can be deleted only after its products are moved to another category (the delete page offers this). A product can be deleted only if it never had any stock recorded (for example, one added by mistake with no opening stock). Otherwise it is archived, and its history is kept.

**admin:** `id` (with `CHECK (id = 1)`, so a second account is impossible), `username`, `password_hash`, `failed_logins`, `locked_until`, `recovery_code_hash`, `recovery_created_at`, `recovery_failed`, `recovery_locked_until`, `last_login_at`, `theme` (light, dark, or empty to follow the device), `created_at`, `updated_at`

**customers:** `id` (shown as C-0001), `name` (unique, so the same person is never added twice; add a detail such as the purok to tell two people with the same name apart), `phone`, `address` (optional), `created_at` (date registered), `updated_at`. Totals borrowed and paid, and the balance, are always added up from the records, never stored, so they cannot drift. A customer with any utang or payment cannot be deleted.

**sales** (Phase 8 additions): `type` (cash or credit), `customer_id` (credit only), `balance_before` (credit only: what the customer owed just before, for the receipt). A cash sale has no customer and `amount_paid = total + change`; an utang has a customer, pays nothing at the counter (`amount_paid = change = 0`) and a total above zero. Utang items are ordinary `sale_items`, so their selling price and purchase cost are frozen the same way and stock leaves through the same ledger rows. Receipts: S-000123 for cash, U-000123 for utang (the same number sequence).

**customer_payments:** `id` (receipt P-000045), `customer_id`, `amount` (> 0), `balance_before`, `notes`, `status` (recorded or voided, with `voided_at` and `void_reason`), `form_token` (unique: stops double saves), `created_at` (date and time received).

**payment_allocations:** `payment_id`, `sale_id` (an utang of the same customer), `amount` (> 0), `cost_portion` (the purchase cost this part of the payment recovers; see Calculations). One row per payment and utang.

**expenses:** `id`, `spent_on` (date), `category` (rent, electricity, water, wages...), `description`, `amount` (> 0), `status` (recorded or voided), `form_token`, `created_at`.

**password_resets:** `id`, `token_hash` (SHA-256 of the token, unique; the token itself is never stored), `created_at`, `expires_at` (15 minutes later), `used_at`, `revoked_at` (cancelled by a newer token or a password change). A token works only while it is unused, not cancelled and not expired.

**categories:** `id`, `name` (unique; pre-filled with Canned Food, Snack Food, Drinks, Condiments, Noodles, Coffee, Candies, and from Phase 9 Cigarettes), `created_at`, `updated_at`

**products**

| Column | Type | Purpose |
|---|---|---|
| `category_id` | FK → categories | |
| `name` | VARCHAR(120), unique | include the size, e.g. "Lucky Me Pancit Canton Original 60g" |
| `brand` | VARCHAR(60), optional | Phase 9: required for cigarettes (e.g. Marlboro); empty for other products |
| `variant` | VARCHAR(60), optional | Phase 9: cigarettes only, e.g. Red, Lights, Menthol |
| `barcode` | VARCHAR(50), unique, optional | a USB scanner types straight into the POS search |
| `image_path` | VARCHAR(255), optional | uploaded image, stored as `uploads/products/<random>.<jpg/png/gif/webp>` |
| `image_url` | VARCHAR(500), optional | image from a web link (at most one of the two image columns is set) |
| `unit` | VARCHAR(20) | selling unit: piece, pack, sachet, bottle, can, box…; for cigarettes it is the packaging type and must be pack or carton |
| `selling_price` | DECIMAL(10,2) | current price |
| `stock_qty` | INT, CHECK ≥ 0 | stock on hand |
| `stock_value` | DECIMAL(12,2), CHECK ≥ 0 | total puhunan of the stock on hand (0 whenever stock is 0) |
| `cost_price` | DECIMAL(12,4) | purchase price per unit, editable by the admin |
| `reorder_level` | INT, default 5 | low-stock threshold ("Low-stock alert at") |
| `is_active` | TINYINT(1) | 0 = archived: hidden from the POS and alerts |
| `created_at`, `updated_at` | DATETIME | `updated_at` changes only when the admin edits the product |

`stock_qty` and `stock_value` are running totals of the ledger, kept on the product so pages load fast. `cost_price` is the cost per unit shown to the admin and used to value stock that is added. Units that leave (sales, stock outs) take their exact share of `stock_value`, so the value never drifts by rounding.

**restocks** (one buying trip or delivery, shown as "Stock in")

| Column | Type | Purpose |
|---|---|---|
| `supplier` | VARCHAR(100), optional | "Puregold", "palengke", "Coke truck" |
| `reference_no` | VARCHAR(50), optional | receipt number |
| `purchased_on` | DATE | the date on the receipt (the ledger rows carry the time it was recorded) |
| `total_cost` | DECIMAL(12,2) | total paid (sum of the lines): the puhunan spent |
| `remarks` | VARCHAR(255) | |
| `status` | ENUM(posted, voided) | plus `voided_at` and `void_reason` |
| `form_token` | CHAR(32), unique | stops a double-click from saving twice |
| `created_at` | DATETIME | |

**restock_items:** `restock_id` FK, `product_id` FK, `quantity` (INT > 0, in selling units), `line_total` (DECIMAL(12,2), exactly what was paid for the line), `unit_cost` (DECIMAL(12,4), equal to `line_total ÷ quantity`)

**sales**

| Column | Type | Purpose |
|---|---|---|
| `id` | INT | shown as receipt number S-000123 |
| `total_amount` | DECIMAL(12,2) | sale total (sum of line totals) |
| `total_cost` | DECIMAL(12,2) | puhunan of the items sold (sum of line costs) |
| `amount_paid`, `change_given` | DECIMAL(12,2) | cash received and change (`amount_paid = total_amount + change_given`) |
| `notes` | VARCHAR(255), optional | |
| `status` | ENUM(completed, voided) | plus `voided_at` and `void_reason` |
| `form_token` | CHAR(32), unique | stops duplicate sales |
| `created_at` | DATETIME | |

Profit is not stored. It is calculated as `total_amount − total_cost`.

**sale_items:** `sale_id` FK, `product_id` FK (one line per product per sale), `quantity` (INT > 0), `unit_price` (the price at the time of sale), `line_total` (the subtotal, `quantity × unit_price`), `unit_cost` (the purchase cost per unit at the time of sale), `line_cost` (the exact cost taken out of stock, `≈ quantity × unit_cost`)

**stock_movements** (the inventory ledger)

| Column | Type | Purpose |
|---|---|---|
| `product_id` | FK → products | |
| `type` | ENUM | opening, restock (stock in), restock_void, sale, sale_void, stock_out, adjustment (count), cost_change |
| `qty_change` | INT | + in, − out. The database fixes the direction per type: opening, restock and sale_void only add; sale, restock_void and stock_out only remove; adjustment either way; cost_change 0 |
| `value_change` | DECIMAL(12,2) | + or − change in stock value |
| `qty_after`, `value_after` | INT, DECIMAL(12,2) | balances after this movement |
| `reason` | ENUM, required for stock_out and adjustment only | damaged, expired, lost (missing), personal_use, count_correction, other |
| `remarks` | VARCHAR(255) | |
| `restock_item_id`, `sale_item_id` | FK, optional | the line that caused the movement |
| `created_at` | DATETIME | |

Adjustments and opening stock don't need their own tables. Their ledger row, with its reason and remarks, is the record.

## 4. Pages and modules

| Module | Pages | What the admin can do |
|---|---|---|
| Access | Setup (first run only), Login, Logout, Forgot password | Create the one admin account and save its recovery code; sign in and out; reset a forgotten password with the recovery code |
| Dashboard | Dashboard | Eight summary cards: total products, inventory quantity, inventory cost value (puhunan on hand), today's sales, this month's sales, gross profit for the chosen period, low-stock and out-of-stock counts. Charts: daily sales, monthly sales (12 months), best-selling products, sales by category; each column shows its figures on hover, tap or keyboard focus, and the column charts have a table view. Lists: fast-moving and slow-moving products, low- and out-of-stock products with a Stock in button. Period: Today, This week, This month or custom dates. Every figure is read from the records when the page opens. The current date and time are shown, so a wrong PC clock is easy to spot |
| Categories | Categories | Add, rename and delete categories. A category that still has products can only be deleted after its products are moved to another category, in the same step |
| Products | List, Add/Edit, Details | Search by name or barcode; filter by category or stock status; set purchase and selling prices, unit, low-stock level and barcode; add an image (upload or web link; a placeholder otherwise); enter opening stock when adding a product; archive; delete products that never had stock; see each product's recent stock history with links to Stock in, Stock out and Adjust count. The edit form shows the stock but cannot change it |
| Stock in | New stock in, Past stock-ins, Details | Record one buying trip with several items: product, quantity (boxes × pieces like 2x24 allowed), cost per unit or total cost, purchase date, supplier, receipt number, notes. Updates stock and the weighted-average purchase price. Void a mistaken stock-in (exactly what it added is taken back out, while that stock is still on hand) |
| Inventory | Stock out, Adjust count, Stock history | Stock out: remove a quantity with a reason (damaged, expired, missing, personal use, correction, other). Adjust count: enter the physical count; the difference is recorded with a required reason, and refused if the stock changed after the form was opened. Stock history: every movement with the quantity before, the change and the quantity after, its date and time and notes, filtered by product, type and dates |
| Sales | New sale (POS), Sales history, Sale details | Tap, search or scan products into a cart; change quantities; see the total and the change; optional notes. The server re-checks prices and stock in one transaction. History: search by receipt number, product or notes; filter by dates and status; totals of the results. Details show each line's price, subtotal, purchase cost and gross profit. Void a sale (its stock returns at the cost it left with) |
| Reports | Cash & profit, Capital (puhunan) | Cash & profit (Phase 8, replaces Sales & profit): cash sales, utang payments, total cash received, receivables, cost of goods sold for the money received, gross profit, operating expenses and net profit for any period, with daily, weekly or monthly rows; utang given and stock losses shown separately. Capital: cost of current inventory, how the stock value moved (opening, purchases, cost of goods sold, losses, price changes), sales in the same period, monthly purchases, plain definitions, and record checks. Both can be printed |
| Reports | Product performance, Stock alerts | Product performance: every product ranked as best-selling, fast-moving, by sales, by gross profit or slow-moving, for any period, with units per day and how long the stock will last; totals equal the sales report. Stock alerts: low and out of stock with sales in the last 30 days, how long the stock will last, and a printable restock list with a blank "To buy" column |
| Customers and utang | Customers, Customer profile, Record utang, Collect payment, Utang overview, Account statement | Add, edit and search customers; see each customer's totals, one continuous ledger of every item taken on utang (with image, quantity, price, subtotal, date, reference and payment status), every payment and its allocation. Record utang for a new or existing customer ("Add items to existing utang" shows the current balance and the new one). Collect a payment, full or partial, split across one or more utang (oldest first unless changed). Account statement for any dates, printable or saved as PDF. Overview: customers owing, receivables, payments collected, highest balances, unpaid / partly paid / paid transactions with search, sorting and dates |
| Receipts | Cash sale, Utang, Payment | Printable receipts (and Save as PDF from the print window). Opening or printing a receipt never records anything |
| Expenses | Expenses | Record operating expenses by date and category; void a mistaken one |
| Account | Account, Backup | Change the username or password (current password required); create a new recovery code (current password required); download a full `.sql` backup |
| Every page | — | Light/dark theme button in the top bar; the same menu, page title and messages everywhere |
| Every list | — | The same pager under each list (`pagination()` in components.php): "Showing 26–50 of 132", Previous, numbered pages (1 … 4 5 6 … 20) and Next, keeping the filters; shown whenever the list has rows, even on one page. Sales history also has Rows per page (10, 25, 50, 100; `per_page`, default 25) and shows the last page for a page number past the end |

## 5. Calculations

**Stock.** Stock on hand is the sum of a product's ledger rows. Stock value is the puhunan sitting on the shelves for that product. Each type of movement changes both:

| Movement | Stock | Stock value |
|---|---|---|
| Opening stock | + qty | + qty × the cost entered |
| Restock | + qty | + the amount paid |
| Sale | − qty | − the cost of the items sold (see below) |
| Sale void | + qty | + exactly what the sale removed |
| Restock void | − qty | − exactly what the restock added; allowed only while that quantity is still on hand |
| Stock out | − qty | − the removed units' share of the stock value |
| Count adjustment, adding | + qty | + qty × purchase price |
| Count adjustment, removing | − qty | − the removed units' share of the stock value |
| Purchase price change | no change | becomes stock × new price; the difference is recorded as a cost_change row |

Stock can never go negative. A sale or deduction larger than the stock on hand is refused.

**Cost per item: moving weighted average.** The purchase price (`cost_price`) is the cost per unit of the stock on hand. A restock at a new price blends into it. A sale removes `stock_value × qty sold ÷ stock_qty`, rounded to the centavo. When a sale takes the last units, it takes all of the remaining value. Stock value then ends at exactly ₱0.00, so small rounding differences never build up.

**Editing the purchase price.** The admin can change the purchase price at any time (to correct it, or when the supplier's price changes). The stock on hand is revalued at the new price and the change is written to the stock history. Past sales keep the cost saved on each sale line, so past profit never changes.

| Example: sardines | Stock | Stock value | Avg cost |
|---|---|---|---|
| Opening stock: 10 cans @ ₱20 | 10 | ₱200.00 | ₱20.00 |
| Restock: 30 cans for ₱660 | 40 | ₱860.00 | ₱21.50 |
| Sell 4 @ ₱26: sales ₱104.00, cost ₱86.00, **profit ₱18.00** | 36 | ₱774.00 | ₱21.50 |

Why weighted average: using only the latest supplier price gives the wrong profit every time prices change; FIFO is also valid but must track which batch every sold item came from (more tables, more things that can go wrong); weighted average is a standard accounting method, adds up exactly over time, and is simple.

**Cash and profit (Phase 8: cash basis).** Money counts when it is received, once. Voided sales and payments are excluded everywhere.

| Event | Cash received / collected sales | Receivables | Stock | Cost of goods sold counted |
|---|---|---|---|---|
| Cash sale ₱100 | + ₱100 | — | − items | the items' saved cost |
| Utang ₱500 | + ₱0 | + ₱500 | − items | nothing yet |
| Payment ₱200 on it | + ₱200 | − ₱200 | — | ₱200 × (utang cost ÷ utang total) |
| Payment ₱300 (clears it) | + ₱300 | − ₱300 | — | the rest of the utang's cost, exactly |

- Cash received = cash sales + utang payments (= collected revenue).
- Cost of goods sold for the money received = the cost of cash sales + the cost portion of each utang payment. A payment's cost portion is its share of the utang's saved cost, rounded to the centavo; the payment that clears an utang takes whatever cost is left, so the portions of a fully paid utang add up to its cost exactly. Portions are saved with the payment, so later price changes never alter them.
- Collected gross profit = cash received − cost of goods sold for it. Net profit = collected gross profit − operating expenses recorded.
- Receivables (utang to collect) = utang totals − payments, for records not voided. A customer's balance and each utang's balance work the same way; an utang is unpaid, partly paid or paid.
- Payments can never exceed what is owed: each allocation is at most that utang's balance and the allocations add up to the payment. A payment form carries a one-time token, so it is never saved twice.
- Voiding an utang is allowed only while no payment is applied to it (void the payments first); its items return to stock. Voiding a payment restores the balances it reduced. Nothing is deleted.
- Receipts show the balance before and after, saved when the record was made, so a reprint always matches the original.

**Per sale (cash or utang):**
- Subtotal = quantity × selling price at the time of sale
- Total sales = sum of the subtotals
- Cost of goods sold = sum of quantity × purchase cost saved at the time of sale (the line costs)
- Gross profit = Total sales − Cost of goods sold. Margin = Gross profit ÷ Total sales.
- Stock losses = cost of stock removed by stock outs and count adjustments (damaged, expired, missing, personal use, corrections), minus extra stock found in a count. Shown separately, by reason; not part of cost of goods sold.
- **Net profit** is shown only as collected gross profit − the operating expenses recorded in the system, and says so; if expenses are not entered, it is overstated.

**Capital (puhunan).**
- Puhunan on hand = the total stock value of all products.
- Puhunan spent in a period = the total of all restocks in that period, not counting voided ones.
- Potential sales of current stock = the total of stock × selling price for all products. Expected profit = potential sales − puhunan on hand.
- For any period, the Capital report must balance to the centavo. This is the system's built-in accuracy check:

```
  Stock value at the start of the period    (from the ledger's value_after)
+ Opening stock and restocks                 (puhunan put in)
− Cost of items sold                         (puhunan recovered through sales)
− Stock losses                               (stock out, count adjustments)
± Purchase price changes                     (revaluing the stock on hand)
= Stock value at the end of the period      (must equal the ledger)
```

Voided sales and restocks cancel themselves out of the middle lines.

**Performance and stock alerts.**
All of these use completed sales only; voided sales are left out.
- Units, values and margins per product count every item that left in a sale, cash or utang (goods released), so they show what moves; money received is in the Cash & profit report.
- **Best-selling:** products ranked by units sold in the chosen period (ties: higher sales first); the report can also rank by sales or by gross profit.
- **Fast-moving:** products ranked by the number of sales they were in during the chosen period, that is, how often customers buy them (ties: more units first).
- **Units per day** = units sold ÷ days in the period, counted from the day the product was added if that is later, and only up to today.
- **Days of stock left** = stock on hand ÷ units per day, which shows what will run out first.
- **Slow-moving:** active products with stock, fewest units sold in the chosen period first; ties go to the one whose last sale is longest ago (never sold first), then to the one with more puhunan tied up. Products added after the period are left out.
- **Sales by category:** each product's sales count under the category it is in now.
- **Low stock:** more than 0 but at or below the reorder level. **Out of stock:** 0. Archived products are left out. The stock alerts use sales over the last 30 days for units per day.
- **Dashboard charts:** the daily chart shows the period's days up to today, at least 7 (earlier days are greyed for comparison) and at most the last 62. The monthly chart shows the 12 months up to the period's last month. Both are drawn on the server as plain HTML, with no chart library or internet connection needed.

## 6. Problems and solutions

| Problem | Solution |
|---|---|
| Supplier prices and selling prices change over time | Weighted-average cost, plus the price and cost saved on every sale line |
| Rounding errors in money math | `DECIMAL` columns in the database. PHP calculates in whole centavos (integers), never decimals |
| Selling more than is in stock | Stock is re-checked inside the transaction while the product row is locked. The sale is refused, with a link to correct the count |
| A double-click or page refresh saves a sale twice | A one-time form token (unique in the database), a redirect after saving, and the button disabled while saving |
| Typing mistakes | Void the sale or restock, or record an adjustment. Every fix stays visible in the ledger |
| Stock already on the shelves on day one | Enter opening stock and its cost when adding each product; if unsure of the cost, use the latest purchase price |
| Items taken for family use, damaged or expired | A stock out with that reason, reported as a stock loss next to gross profit, so the loss is never hidden |
| A product's stored stock no longer matching its ledger | Only `InventoryService` changes stock, always in a transaction. `tools/check-inventory.php` recalculates stock from the ledger and lists any mismatches |
| `php.ini` time zone is Europe/Berlin, 6–7 hours behind Manila | The app forces Asia/Manila in PHP and on every database connection |
| Brownouts, and XAMPP's "MySQL shutdown unexpectedly" error | InnoDB tables and transactions, which survive crashes; a one-click backup download, with copies kept off the PC; a UPS if possible. During an outage, write sales on paper and enter them afterward |
| XAMPP's MariaDB `root` user has no password by default | The app has its own database user that can only access the store database |
| Forgotten password, with no email server for a single admin | A recovery code saved at setup leads to a short-lived, single-use reset token (see Architecture: Security). If the code is lost too, `tools/reset-password.bat` on the store PC |
| Phone access means anyone on the same Wi-Fi can reach the login page | Login lockout and a strong password. Don't share that Wi-Fi with customers, or use the system on the PC only |
| A selling price set below cost by mistake | A warning when editing a product or recording a restock, and the margin shown in the product list |
| Entering hundreds of products at the start | A quick add form with "Save & add another"; categories are already set up |
| Images from web links need internet and can disappear | A placeholder shows whenever a linked image cannot load; uploaded images are stored locally and always show |
| Malicious or oversized uploads | Files are checked by content (JPEG, PNG, GIF, WebP only, up to 5 MB), saved under random names, and the uploads folder serves only those images and runs no code |
| A count made before a sale, saved after it | Adjust count remembers the system stock the count was compared with; if it changed meanwhile, the save is refused and the new figure shown |
| Stock changed by editing a product | Not possible: stock changes only through Stock in, Stock out, Adjust count and sales, each recorded with its reason |
| Saving a stock form twice (double-click, refresh, Back button) | Each stock form carries a one-time token; stock-ins also store theirs in the database, so the second save is recognised and nothing is recorded twice |

## 7. Folder structure

```
C:\xampp\htdocs\sarisari\       → http://localhost/sarisari
├── .htaccess                   turns off folder listing
├── index.php                   dashboard (sends you to login or setup when needed)
├── setup.php                   creates the admin account; closed once it exists
├── login.php
├── logout.php
├── forgot-password.php         username + recovery code, then the new password
├── reset-password.php          saves the new password (form only)
├── theme.php                   saves the light/dark choice
├── categories/
├── customers/                  list, add/edit, profile with the continuous ledger, account statement
├── utang/                      record utang (new.php), utang overview (index.php)
├── payments/                   collect payment (new.php), payment history, payment details + void
├── receipts/                   printable receipts: sale.php (cash or utang), payment.php
├── expenses/                   operating expenses
│   └── index.php
├── products/
│   ├── index.php               list, search, filters
│   ├── form.php                add / edit
│   └── view.php                details + stock card
├── restocks/                   stock in
│   ├── index.php               past stock-ins
│   ├── new.php                 new stock in (several items)
│   └── view.php                details + void
├── inventory/
│   ├── stock-out.php           stock out with a reason
│   ├── adjust.php              count adjustment
│   └── movements.php           stock history
├── sales/
│   ├── pos.php                 point of sale
│   ├── index.php               sales history
│   └── view.php                details + void
├── reports/
│   ├── sales.php               sales & profit, daily / weekly / monthly
│   ├── capital.php             puhunan: inventory value, flow, purchases, checks
│   ├── products.php            product performance: best-selling, fast/slow-moving
│   └── inventory.php           stock alerts: low/out of stock, restock list
├── account/
│   ├── index.php               username / password
│   └── backup.php              download backup
├── assets/
│   ├── css/app.css             mobile-first and print styles
│   ├── js/                     app.js, product-form.js, products.js, stock-in.js, stock-form.js, pos.js, charts.js
│   └── img/                    logo.svg, no-image.svg (placeholder)
├── uploads/                    ── serves only uploaded images; nothing here runs as code ──
│   └── products/               product images, saved under random names
├── app/                        ── blocked from the browser ──
│   ├── bootstrap.php           config, time zone, errors, autoloader, session, security headers
│   ├── config.php              database credentials, store name, timeouts
│   ├── Core/                   Database, DatabaseUnavailable, Auth, Csrf, OnceToken, Validator, FieldError, AlreadySaved, Money, helpers
│   ├── Services/               CategoryService, ProductService, ProductImages, InventoryService, StaleStock, RestockService, Sales, Report, BackupService
│   └── Views/                  layout (header, nav, footer), partials, components, icons
├── database/                   ── blocked ──
│   ├── schema.sql              the full current design: tables, keys, constraints
│   ├── seed.sql                the 7 default categories
│   └── migrations/             numbered updates for existing databases
├── docs/                       ── blocked ──
│   └── PLAN.md                 this plan
├── storage/                    ── blocked ──
│   ├── backups/                backup zips from tools/backup.bat (not in git)
│   ├── logs/                   php-errors.log
│   └── sessions/               login sessions
└── tools/                      ── blocked; run from the command line ──
    ├── setup.bat               first run on a computer: makes app/config.php if missing, then install-db
    ├── install-db.php          creates the database, its user, tables and categories (or applies updates)
    ├── backup.bat / backup.php      all records + photos in one zip in storage/backups
    ├── restore.bat / restore.php    loads such a zip on this computer (asks first, keeps a safety backup)
    ├── reset-password.php      sets a temporary password (store PC only)
    ├── reset-password.bat      the same, by double-clicking
    └── check-inventory.php
```

## Build order

- **Phase 2 (done 2026-11-25):** project skeleton, database, setup, login and logout, page layout, account page
- **Phase 3 (done 2026-11-25):** categories and products, with opening stock, images and an editable purchase price
- **Phase 4 (done 2026-11-25):** stock in (with void), stock out, count adjustments, stock history; product editing can no longer change stock
- **Phase 5 (done 2026-11-25):** POS, sales history with search and filters, sale details and voids, sales & profit report, capital report
- **Phase 6 (done 2026-11-25):** dashboard (summary cards, daily/monthly/best-selling/category charts, fast- and slow-moving lists, stock alerts, period filter), product performance report, stock alerts with a printable restock list
- **Phase 7:** interface refresh, light and dark themes, forgot password with recovery code and reset tokens, confirmation dialogs, loading indicators, empty states, form validation, stock-in search and filters
- **Phase 8:** customers and utang with one continuous ledger, payments split across utang, receipts (cash, utang, payment), account statement, expenses, cash-basis Cash & profit report, utang overview; the dashboard and capital report switch to cash received
- **Phase 9:** the Cigarettes category: brand, variant and packaging (pack or carton) on cigarette products, searchable by brand; everything else reused
- **Phase 10:** returns and refunds (partial, cash or utang), repack / tingi conversion, backup management (automatic daily backups, Backups page, warnings, checksums, safe restore); automated tests in `tests/` (migration `0007_returns_and_repacks`)
- **Phase 11:** phones. Dashboard for monitoring (today/week/month sales, net profit, utang to collect, payments collected, puhunan, recent transactions and stock movements; refreshes by itself), bottom navigation and touch-sized controls on phones, wide tables shown as cards on phones, installable app (manifest.php, sw.php, offline.php, icons in assets/img/icons; only static files are kept on the phone), HTTPS through a secure tunnel on the store computer (is_https() trusts X-Forwarded-Proto only from 127.0.0.1, app.https_hosts; HSTS), an app-only Apache site for tunnels (deploy/apache-remote-access.conf) and a guide (docs/MOBILE_AND_REMOTE_ACCESS.md). No database changes.
- **Later:** backup download, security review, setup guide
