# Putting the store on a free public website (no XAMPP needed)

This guide moves the Sari-Sari Store system from the store computer (XAMPP) to the internet. Afterwards
it runs at an HTTPS address such as `https://sarisari-store.onrender.com` and works on any phone or computer,
on mobile data or any Wi-Fi, with the store computer turned off. Every device uses the same single cloud
database, the same admin account and the same password.

| Part | Service (free plan) | What it does |
|---|---|---|
| Website | **Render**, free web service (Docker) | Runs the system (PHP 8.3 + Apache, the same as XAMPP) and gives it a free HTTPS address |
| Database | **TiDB Cloud Starter** (MySQL-compatible) | Keeps every record, the logins and the product photos |

Neither needs a credit card. See [Free plan limits](#free-plan-limits) before you start.

The reasons for this choice, the security report, the test results and the migration rehearsal are in
[CLOUD_DEPLOYMENT_REPORT.md](../CLOUD_DEPLOYMENT_REPORT.md).

---

## Before you start

- About 45 minutes, the store computer with XAMPP (MySQL running), and an internet connection.
- A GitHub account (the one that holds this repository) and an email address.
- **Do the steps in order.** Data is copied in step 2, so the website starts with your records already in it.
- After step 2, record sales **only on the website**. The XAMPP copy on the store computer stops being updated.
  If you keep using both, they will show different records.

## Step 0: Update the store computer to this version

1. On GitHub, open this repository, switch to the branch `claude/sari-sari-code-review-saz0oj`, and choose
   **Code → Download ZIP**.
2. Unzip it and copy everything **except** `app\config.php`, `uploads\` and `storage\` over
   `C:\xampp\htdocs\sarisari` (your settings, photos and backups stay as they are).
3. Double-click **`tools\setup.bat`**. It applies database update `0008` (three new, empty tables) and keeps all your data.
4. Open <http://localhost/sarisari> and check that everything is there as before.

## Step 1: Create the free cloud database (TiDB Cloud)

1. Go to <https://tidbcloud.com> and sign up (Google, GitHub or email). Do **not** add a payment method:
   without one, nothing can ever be charged.
2. Create a cluster: choose **Starter**, cloud provider **AWS**, region **Singapore (ap-southeast-1)**
   (closest to the Philippines, and the same region as the website). Name it `sarisari`.
3. Open the cluster and click **Connect**:
   - Connection type: **Public**. Connect with: **General**.
   - Click **Generate Password** and copy it into a password manager or a private note on your phone. TiDB
     shows it only once.
   - Write down **Host**, **Port** (4000) and **User** (it looks like `2abcDEF.root`). The part before the dot
     (`2abcDEF`) is your cluster's prefix: you need it in step 3.

Never paste the password into a chat, an email or GitHub.

## Step 2: Copy your data to the cloud database

On the store computer, with MySQL running in XAMPP:

1. Double-click **`tools\cloud-migrate.bat`**.
2. Type the Host, Port, User and Password from step 1, and press Enter for the database name (`sarisari`).
   (The password is visible as you type it in this window. It is used for this run only and is not saved.)
3. Wait for **"Every table and photo on the cloud database matches this computer exactly."**

It does all of this by itself:
- makes a **backup of this computer's data first** (in `storage\backups`);
- connects with an **encrypted** connection and checks the database's certificate;
- creates the tables;
- copies every record with the same record numbers;
- copies the product photos;
- checks every table on both sides (number of records and a SHA-256 checksum);
- reads every photo back and compares it;
- checks that there is exactly one admin account;
- runs the Capital report's record checks on the cloud data.

A report is saved in `storage\logs\cloud-migration-<date>.txt`. It contains no password.

It never doubles anything. Run it a second time and it says the data is already identical. If the cloud
database holds different data, it stops without copying anything. Use `tools\cloud-migrate.bat --replace`
only when you want to replace the cloud data: it backs up the cloud data to this computer first and asks
you to type `REPLACE`. `tools\cloud-migrate.bat --check` only compares and changes nothing.

## Step 3: Give the website its own database user (recommended)

The `...root` user from step 1 can do anything, including delete the database. The website only needs to
read and write the store's tables, so it gets its own user.

1. In TiDB Cloud, open the cluster and choose **SQL Editor**.
2. Run these lines, with your own prefix in place of `2abcDEF` and a new long password in place of
   `CHOOSE-A-LONG-RANDOM-PASSWORD` (20+ characters; a password manager can make one):

   ```sql
   CREATE USER '2abcDEF.sarisari_web' IDENTIFIED BY 'CHOOSE-A-LONG-RANDOM-PASSWORD';
   GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON sarisari.* TO '2abcDEF.sarisari_web';
   ```
3. Keep this password with the other one. This user cannot drop tables or the database, and cannot see
   any other database. CREATE and ALTER let a future version of the system add tables or columns.

## Step 4: Create the website (Render)

1. Go to <https://render.com> and sign up **with GitHub**. Allow Render to see this repository only.
   No credit card is needed for the free web service.
2. Click **New → Blueprint**. Choose this repository. Render reads `render.yaml`: one free web service
   named `sarisari-store` in Singapore, built from the branch `claude/sari-sari-code-review-saz0oj`.
3. Render asks for the values that are not in GitHub:

   | Name | Value |
   |---|---|
   | `SARISARI_DB_HOST` | the Host from step 1 |
   | `SARISARI_DB_USER` | `2abcDEF.sarisari_web` (step 3), or the `...root` user if you skipped step 3 |
   | `SARISARI_DB_PASSWORD` | that user's password |
   | `SARISARI_STORE_NAME` | the store's name for the menu, e.g. `Aling Nena's Store` |

4. Click **Apply**. The first build takes about 5 minutes. When it says **Live**, the address is at the top
   of the service's page, e.g. `https://sarisari-store.onrender.com` (Render adds a few letters if the name is taken).

The values are kept in Render's dashboard, encrypted, and never in GitHub. To change one later, open the
service, choose **Environment**, edit it and save; Render restarts the website by itself.

## Step 5: Check it, then use it on your phone

1. Open the address. Log in with the **same username and password** as on the store computer.
2. Check the dashboard, a few products (with photos), a customer's utang and today's sales.
3. On the phone: open the address in Chrome (Android) or Safari (iPhone), log in, and choose
   **Add to Home screen** / **Install app**. It opens like an app.
4. From now on, use the website on every device. You can turn the store computer off.

The first page after about 15 minutes with no visitors takes up to a minute to open while the free website
wakes up (see below). Afterwards it is fast.

---

## Daily use

- **Same data everywhere:** a sale on the phone appears on every other device the next time a page
  opens or the dashboard refreshes by itself. A form that was opened before someone else changed the same
  product or customer is refused with "changed on another device" instead of overwriting their change.
  A form sent twice (double tap, slow signal) is saved once.
- **Logins:** one admin account. Logging in on a new device does not log out the others. **Log out** on a
  phone that others use.
- **Wrong password 5 times** locks the login for 15 minutes on every device. This protects the account
  from password guessing now that it is on the internet.

## Backups and recovery

- **Download a backup once a week**: open **Account → Backups** and tap **Make a backup and download it**.
  Keep the zip in Google Drive or on a computer. It holds every record and every photo. A warning appears
  when the last backup is more than a week old. The copies kept on the web server itself are temporary:
  they are removed whenever the website restarts.
- **TiDB Cloud** keeps automatic backups of the cluster too. Check the **Backup** page of your cluster
  for the current schedule and how long they are kept on the free plan.
- **Restore a backup** (replaces all the website's data):
  1. On a computer with XAMPP and this version of the system, drag the zip onto **`tools\restore.bat`**.
  2. Run **`tools\cloud-migrate.bat --replace`**. It backs up the website's current data to that computer
     first, asks you to type `REPLACE`, copies everything and checks every record.
- **Forgot the password:** use **Forgot password?** on the login page with the recovery code you saved
  when the account was made.

## Updating the website

A new version committed to the branch in `render.yaml` updates the website by itself (Render builds and
restarts it). When the website starts, it applies any database updates the new version brings
(`tools/cloud-schema.php`). Existing data is never deleted. To update by hand: Render → the service →
**Manual Deploy → Deploy latest commit**.

To switch to another branch (for example `main`, after merging), change `branch:` in `render.yaml` and
the branch in Render → the service → **Settings**.

## The website sleeping after 15 idle minutes

Render's free web service stops after 15 minutes without visitors and starts again on the next visit,
which takes up to about a minute. Nothing is lost: the data, the logins and the photos are all in the database.

Optional: to keep it awake during store hours, a free uptime monitor (for example UptimeRobot) can open
`https://<your address>/health.php` every 5 minutes. That page reads nothing from the database, so it uses
none of the database's free allowance. One website kept awake all month uses about 744 of the 750 free hours.

## Free plan limits

Checked in December 2026. Free plans change: check the providers' pricing pages before relying on them.
Neither provider promises that its free plan stays free forever.

| | Render free web service | TiDB Cloud Starter |
|---|---|---|
| Credit card | Not needed | Not needed. Without a payment method, the free allowance is a hard limit and nothing is charged |
| Allowance | 750 instance hours per month per workspace; 512 MB RAM, 0.1 CPU; bandwidth limits apply (reported as 5 GB/month from April 2026 in some sources, unconfirmed) | 5 GiB of data and 50 million Request Units per month, per cluster (up to 5 free clusters) |
| Sleeping | Stops after 15 idle minutes; about a minute to start again | Connects quickly; no data is lost |
| When the allowance runs out | The service is suspended until the next month | The cluster is slowed down (throttled) until the next month |
| Disk | Wiped on every restart (the system keeps everything in the database, so nothing is lost) | — |
| Stays free? | Free plan with no stated end date; Render says it is not meant for production | Free allowance with no stated end date |

A sari-sari store's data is far below these limits: tens of thousands of sales and a few hundred photos
take tens of megabytes.

## Settings (environment variables)

| Name | Needed | Meaning |
|---|---|---|
| `SARISARI_DATABASE_URL` | yes, or the five below | TiDB Cloud's connection string `mysql://USER:PASSWORD@HOST:4000/test` (the store's database is still `sarisari`) |
| `SARISARI_DB_HOST`, `SARISARI_DB_PORT`, `SARISARI_DB_USER`, `SARISARI_DB_PASSWORD`, `SARISARI_DB_NAME` | instead of the URL | The cloud database. The connection is always encrypted and the certificate is checked |
| `SARISARI_STORE_NAME` | no | Name in the menu |
| `SARISARI_TIMEZONE` | no | Default `Asia/Manila` |
| `SARISARI_IDLE_TIMEOUT_MINUTES` | no | Log out after this many idle minutes (default 60) |
| `SARISARI_BACKUP_WARN_HOURS`, `SARISARI_BACKUP_DANGER_HOURS` | no | Backup warning after 170 hours (7 days), red after 340 |
| `SARISARI_ALLOW_SETUP` | no | `1` only for a brand-new store with no data to bring over: lets the first visitor create the admin account. Never set it when your data has been copied |
| `SARISARI_DB_SSL_CA` | no | Certificate authorities file (default: the system's own) |

## Bringing the data over from a backup file (no XAMPP needed on the copying computer)

Instead of step 2, the data can be brought in from a backup zip (Backups page → **Make a backup and download it**):
1. The website gets a temporary `SARISARI_IMPORT_TOKEN` (32+ random characters) in Render's environment settings.
   While it is set, `cloud-import.php` accepts data **only with that token** and **only into empty tables**.
2. On any computer with PHP and MariaDB: `SARISARI_IMPORT_TOKEN=... php tools/cloud-import-client.php backup.zip --url=https://<address>/`.
   It checks the backup, loads it into a scratch database, sends every table and photo, and compares every table's
   record count and SHA-256 checksum on both sides, the single admin account and the record checks.
3. Remove `SARISARI_IMPORT_TOKEN` again: `cloud-import.php` then answers "not found" to everyone.

## When something goes wrong

| What you see | What to do |
|---|---|
| "Not set up yet" on the website | The data has not been copied yet: do step 2 |
| "The store database cannot be reached right now" | Wait a minute and reload. If it stays: Render → the service → **Logs**; check the `SARISARI_DB_...` values; check the cluster in TiDB Cloud |
| cloud-migrate: "Cannot find the file of trusted certificate authorities" | Download `cacert.pem` from <https://curl.se/docs/caextract.html> and run `tools\cloud-migrate.bat --ca=C:\path\to\cacert.pem` |
| cloud-migrate: "needs its updates first" | Do step 0 (run `tools\setup.bat`) |
| cloud-migrate: "already has store data that differs" | Use `--check` to see which tables differ; `--replace` only if this computer has the right data |
| Build failed on Render | Render → the service → **Events / Logs**; then **Manual Deploy** |
| The first page is slow | The free website was asleep: wait up to a minute (see above) |
