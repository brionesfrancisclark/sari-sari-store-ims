# Sari-Sari Store Inventory Management System

Inventory, cash sales, customer utang (credit) and payments for a small sari-sari store, with
cash-basis profit reports. One admin account. PHP 8 + MariaDB on XAMPP; no frameworks.

## Features

- Products and categories (including Cigarettes with brand, variant and pack/carton packaging), photos, barcodes
- Stock in, stock out, count adjustments and a full stock history with weighted-average cost
- Repack (tingi): open a pack, box or sack and sell the pieces, sticks or kilos, with the cost moved along
- Cash sales (POS) with receipts
- Returns: some items or part of a quantity from a cash sale or an utang, with cash refunds or credit on the utang;
  resalable items go back to stock, damaged ones are recorded as a stock loss
- Customers with one continuous utang ledger each, partial or full payments split across their utang,
  account statements, and receipts for cash sales, utang and payments
- Cash-basis reports: money received, cost of goods sold, gross and net profit, receivables, expenses
- Dashboard, light and dark theme, phone-friendly pages
- Backups: automatic daily backups, a Backups page to make and download them, warnings when a backup is overdue or failed
- Free public website: runs on Render + TiDB Cloud (free plans) with the same features, see below
- Phones: every page works on a phone (bottom navigation, lists as cards), a monitoring dashboard that refreshes by itself,
  installable as an app (Android and iPhone), and secure access from anywhere. See [docs/MOBILE_AND_REMOTE_ACCESS.md](docs/MOBILE_AND_REMOTE_ACCESS.md)

## Free public website (no XAMPP needed)

The system can also run as a free HTTPS website, for any phone or computer, with the store computer turned off:
a free Render web service (Docker) and a free TiDB Cloud database, no credit card. Your data, photos and admin
account are copied over and checked record by record with `tools\cloud-migrate.bat`.
Step by step: [docs/CLOUD_DEPLOYMENT.md](docs/CLOUD_DEPLOYMENT.md). Choices, security and tests:
[CLOUD_DEPLOYMENT_REPORT.md](CLOUD_DEPLOYMENT_REPORT.md).

## Setup on a new computer (Windows + XAMPP)

1. Install [XAMPP](https://www.apachefriends.org/) in `C:\xampp`.
2. Download this repository (**Code → Download ZIP**), unzip it, and rename the folder to `sarisari`,
   so that you have `C:\xampp\htdocs\sarisari\index.php`.
3. Start **Apache** and **MySQL** in the XAMPP Control Panel.
4. Double-click **`tools\setup.bat`** and wait for "Done". It creates `app\config.php` with a new database
   password for this computer, then the database, its user, the tables and the categories.
5. Open <http://localhost/sarisari>.
   - Starting fresh: create the admin account and keep the recovery code it shows.
   - Moving the store from another computer: see below.

`app\config.php` (the database password), the backups, the logs and the product photos are never uploaded
to GitHub. `setup.bat` is safe to run again at any time: it only adds what is missing and keeps all data.
Do not import `database\schema.sql` in phpMyAdmin; `setup.bat` does that, and more.

## Moving the store to another computer

The records (products, stock, sales, utang, payments, expenses, the admin account) live in MySQL and the
photos in `uploads\products`, not in the code. Move them with a backup:

1. On the **old** computer: double-click **`tools\backup.bat`**. It saves one zip file in `storage\backups`
   (`sarisari-backup-YYYYMMDD-HHMMSS.zip`) with every record and photo. Copy it to a USB drive or Google Drive.
2. On the **new** computer: do the setup above (steps 1–4), then **drag the zip file onto `tools\restore.bat`**.
   It shows what the backup holds, asks you to type `YES`, keeps a safety backup of whatever was there,
   loads the backup, applies any database updates it is missing, and copies the photos.
3. Log in with the same username and password as on the old computer.

Run `backup.bat` regularly and keep a copy away from the store computer: a backup that stays on the
computer is lost with it.

## Automatic backups

- **Once:** double-click **`tools\schedule-backup.bat`**. Windows Task Scheduler then makes a backup every day at
  8:00 PM (or the time given: `schedule-backup.bat 21:30`), and 10 minutes after logging on if the computer was off
  at that time. `tools\unschedule-backup.bat` turns it off.
- The dashboard also makes one when the system is opened and the last backup is more than a day old.
- **Backups** in the menu shows the last successful backup, lists every copy with a Download button, and can make
  one at once. A red warning appears on every page when there is no backup for 3 days or the last one failed.
- The newest 14 automatic backups are kept (`backup.keep_auto` in `app\config.php`); backups made by hand are never
  removed. Set `backup.copy_to` to also save every backup on a USB drive or in a Google Drive folder.
- Every backup is read back and checked when it is made (a checksum is saved with it), and `restore.bat` refuses a
  damaged file before changing anything.

## Tests

`C:\xampp\php\php.exe tests\run.php` runs the automated tests of returns, repacks and backups against a separate
`sarisari_test` database (created fresh each time; the store's data is never touched).

## When something goes wrong

- **"Set up this computer first"** in the browser: `app\config.php` is missing. Run `tools\setup.bat`.
- **"The store database is not set up on this computer"**: start MySQL in XAMPP, then run `tools\setup.bat`.
- **Forgot the password and lost the recovery code?** Run `tools\reset-password.bat` on this computer.
- If MariaDB's root account has a password, run the tools from a Command Prompt with
  `--root-password=YOUR_PASSWORD` (for example `tools\setup.bat --root-password=secret`).

The design and the reasons behind it are in [docs/PLAN.md](docs/PLAN.md).
