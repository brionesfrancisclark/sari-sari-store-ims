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

## Setup (Windows + XAMPP)

1. Put this folder at `C:\xampp\htdocs\sarisari`.
2. Copy `app\config.example.php` to `app\config.php` and set `db.password` to a long random password.
3. Start **Apache** and **MySQL** in the XAMPP Control Panel.
4. In this folder, run: `C:\xampp\php\php.exe tools\install-db.php`
   (it creates the database and its user; on an existing database it applies the updates in `database\migrations`).
5. Open <http://localhost/sarisari> and create the admin account. Keep the recovery code it shows.

Forgot the password and lost the recovery code? Run `tools\reset-password.bat` on this computer.

The design and the reasons behind it are in [docs/PLAN.md](docs/PLAN.md).
