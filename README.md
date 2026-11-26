# Sari-Sari Store Inventory Management System

Inventory, cash sales, customer utang (credit) and payments for a small sari-sari store, with
cash-basis profit reports. One admin account. PHP 8 + MariaDB on XAMPP; no frameworks.

## Features

- Products and categories (including Cigarettes with brand, variant and pack/carton packaging), photos, barcodes
- Stock in, stock out, count adjustments and a full stock history with weighted-average cost
- Cash sales (POS) with receipts
- Customers with one continuous utang ledger each, partial or full payments split across their utang,
  account statements, and receipts for cash sales, utang and payments
- Cash-basis reports: money received, cost of goods sold, gross and net profit, receivables, expenses
- Dashboard, light and dark theme, phone-friendly pages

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

## When something goes wrong

- **"Set up this computer first"** in the browser: `app\config.php` is missing. Run `tools\setup.bat`.
- **"The store database is not set up on this computer"**: start MySQL in XAMPP, then run `tools\setup.bat`.
- **Forgot the password and lost the recovery code?** Run `tools\reset-password.bat` on this computer.
- If MariaDB's root account has a password, run the tools from a Command Prompt with
  `--root-password=YOUR_PASSWORD` (for example `tools\setup.bat --root-password=secret`).

The design and the reasons behind it are in [docs/PLAN.md](docs/PLAN.md).
