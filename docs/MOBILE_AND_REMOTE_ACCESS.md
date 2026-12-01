# Using the Sari-Sari Store system on your phone

The system still runs on the store computer (XAMPP: Apache + PHP + MariaDB). A phone opens the
**same system and the same database** through its browser, or as an installed app. There is one
database and one copy of every record:

- a sale recorded on the computer shows on the phone the next time a page opens (the dashboard
  also refreshes by itself every 2 minutes, and whenever you come back to it);
- stock updated on the phone is on the computer at once.

Nothing is stored on the phone except the app's look (styles, scripts, icons). Every page and
every figure always comes from the store computer.

```
 Phone (browser or installed app)
   │  at the store: http://192.168.x.x/sarisari/            (A: same Wi-Fi)
   │  anywhere:     https://store-pc.xxxx.ts.net/sarisari/  (B: Tailscale, private, HTTPS)
   ▼
 Store computer ── Apache ── PHP (the store system) ── MariaDB (only on this computer, never exposed)
```

**Which option?**

| | A. Same Wi-Fi | **B. Tailscale (recommended)** | C. Cloudflare Tunnel + Access |
|---|---|---|---|
| Works away from the store | No | **Yes** | Yes |
| HTTPS (encrypted) | No | **Yes, real certificate** | Yes |
| Install as an app on Android | No (Android needs HTTPS) | **Yes** | Yes |
| Install on iPhone (Add to Home Screen) | Yes | **Yes** | Yes |
| Who can reach the login page | Anyone on the Wi-Fi | **Only your own devices** | Only people you allow by email |
| Router changes or open ports | None | **None** | None |
| Cost | Free | **Free (personal plan)** | Free, but needs a domain name |

Tailscale is recommended for both at the store and away from it: one address everywhere, always
encrypted, installable, and invisible to the rest of the internet.

---

## A. At the store, on the same Wi-Fi (quick start, no setup)

1. On the store computer, open Command Prompt and type `ipconfig`. Note the **IPv4 Address** of
   the Wi-Fi or Ethernet adapter, e.g. `192.168.1.5`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel. If Windows asks whether Apache may
   use the network, allow **Private networks** only (not Public).
3. On the phone (same Wi-Fi), open `http://192.168.1.5/sarisari/` and log in.

Limits of this option: the connection is not encrypted (anyone on the same Wi-Fi could read what
is sent, including the password), so **use it only on your own private Wi-Fi**, never a Wi-Fi shared
with customers. Android will not offer "Install app" without HTTPS (iPhone's Add to Home Screen
still works). Use option B to fix both.

## B. Anywhere, privately, with HTTPS: Tailscale (recommended)

Tailscale connects your phone and the store computer in a private network of your own. Only
devices logged in to **your** Tailscale account can reach the system; to everyone else on the
internet it does not exist.

**B1. Install Tailscale**
- Store computer: download from tailscale.com/download, install, log in (Google or Microsoft account).
- Phone: install **Tailscale** from the Play Store / App Store and log in with the **same** account.
- In the Tailscale admin console (login.tailscale.com > DNS), turn on **MagicDNS** and **HTTPS Certificates**.

**B2. Add the app-only Apache site** (so that the tunnel can reach the store system and nothing else)

Quickest way: open Command Prompt **as administrator**, then run
```
cd /d C:\xampp\htdocs\sarisari
tools\remote-access.bat install
```
It copies the site with your real folder, switches on page compression, keeps a copy of
`httpd.conf`, and puts everything back if Apache does not accept the change. Then restart Apache in
the XAMPP Control Panel and double-click `tools\remote-access.bat` to check everything: it prints
the address for your phone and warns about anything left to do.

Or by hand:
1. Copy `deploy\apache-remote-access.conf` to `C:\xampp\apache\conf\extra\sarisari-remote.conf`.
2. Open `C:\xampp\apache\conf\httpd.conf` in Notepad and add at the very end:
   `Include conf/extra/sarisari-remote.conf`
3. Restart Apache in the XAMPP Control Panel.
4. Check on the store computer: `http://127.0.0.1:8081/sarisari/` shows the login page, and
   `http://127.0.0.1:8081/phpmyadmin/` says **Forbidden**.

> **Why a separate site?** A tunnel's requests come from the store computer itself, and XAMPP
> lets anything from the computer itself into **phpMyAdmin**. A tunnel pointed at the normal
> port 80 would therefore open phpMyAdmin (full control of the database) to whoever uses the
> tunnel. The separate site on port 8081 serves only `/sarisari/` and refuses everything else.
> **Never point a tunnel at port 80.**

**B3. Turn on Tailscale Serve** (Command Prompt **as administrator** on the store computer):
```
tailscale serve --bg http://127.0.0.1:8081
tailscale serve status
```
`status` shows your address, e.g. `https://store-pc.tail1234.ts.net`. It keeps working after a
restart. To stop it: `tailscale serve --https=443 off`.
**Never use `tailscale funnel`**: that would put the system on the public internet.

**B4. Tell the system its secure address**: in `app\config.php`, in the `app` section:
`'https_hosts' => ['store-pc.tail1234.ts.net'],` (your own address from B3). The login cookie is
then sent only over HTTPS. (The site from B2 already says so; this is a second guarantee.)

**B5. On the phone**: with Tailscale switched on, open
`https://store-pc.tail1234.ts.net/sarisari/` and log in. Then install it (see "Installing the app" below).

The store computer must be on, with Apache and MySQL running, for the phone to reach it.

## C. A public web address: Cloudflare Tunnel + Cloudflare Access

Use this only if you want an address like `https://tindahan.example.com` that works without an
app on the phone. You need a domain name managed by Cloudflare (from about ₱600 a year).

1. Do step B2 (the app-only Apache site on port 8081).
2. In the Cloudflare dashboard: Zero Trust > Networks > Tunnels > Create a tunnel (cloudflared),
   install the connector on the store computer as shown there.
3. Configure it like `deploy\cloudflared-config.example.yml`: only the path `/sarisari/` of your
   hostname goes to `http://127.0.0.1:8081`; everything else returns 404.
4. **Required:** Zero Trust > Access > Applications > Add a self-hosted application for your
   hostname, with a policy allowing only your email address. Cloudflare then asks for a one-time
   code sent to your email before anyone can even see the login page. Without this, anyone on the
   internet could try passwords on your login page.
5. In `app\config.php`: `'https_hosts' => ['tindahan.example.com'],`

## D. Moving the system to an online host (not recommended for now)

The system could also run on paid web hosting (cPanel or a VPS) with a Let's Encrypt certificate.
Then the store computer only needs a browser, but **every sale needs internet**: a brownout of the
internet connection stops the store. Moving is done with `tools\backup.bat` on the store computer
and `tools\restore.php` on the server. Ask before doing this; options B and C keep the data in
the store.

---

## Installing the app on the phone

The system can be installed like an app: it gets the store icon on the home screen and opens full
screen, without the browser's address bar.

**Android (Chrome)**
1. Open the system's address (option B or C: it must start with `https://`) and log in.
2. Tap the **⋮** menu > **Install app** (or **Add to Home screen** > **Install**).
3. The **Sari-Sari Store** icon appears on the home screen. Long-press it for shortcuts:
   New sale, Record utang, Collect payment, Stock alerts.

**iPhone / iPad (Safari)**
1. Open the system's address in **Safari** and log in.
2. Tap **Share** (square with an arrow) > **Add to Home Screen** > **Add**.
3. Open it from the home screen: it runs full screen with the store icon.
   (From iOS 16.4, Chrome and Edge on iPhone can do the same from their Share menu.)

**What the app does without a connection**: it shows a "No connection to the store system" page.
Nothing can be recorded or viewed until the connection is back, and nothing typed while offline is
sent later. The red bar at the top of every page says when the connection is lost; forms are not
sent then, so nothing is half-saved.

## Using it on the phone

- **Bottom bar**: Home (dashboard), Sell (new sale), Utang (overview, record utang, collect
  payment), Stock (products), Menu (everything else). It hides while you type.
- **Dashboard**: today's, this week's and this month's sales (money actually received), net profit
  (kita), gross profit, utang to collect, payments collected, capital (puhunan) on the shelves,
  low and out of stock, best-selling and fast-moving products, recent transactions and recent
  stock movements. "Figures as of …" shows when it was read; it refreshes by itself.
- **Lists**: on a phone, a list too wide for the screen shows each row as a card.
- **Barcode scanning**: a Bluetooth barcode scanner paired with the phone works on the sale
  screen like on the computer. (The phone's camera is not used as a scanner.)

## Faster pages on mobile data (XAMPP, once)

The system tells Apache to compress pages (a sale screen with many products shrinks about 20 times),
but XAMPP has Apache's compression module switched off at first. To switch it on:

1. Stop Apache in the XAMPP Control Panel, then click **Config > Apache (httpd.conf)**.
2. Find the line `#LoadModule deflate_module modules/mod_deflate.so` and remove the `#` at its start.
   Check that `LoadModule filter_module` and `LoadModule headers_module` have no `#` either.
3. Save the file and start Apache again.

Without this step everything still works; pages are only bigger on mobile data.

## Security checklist

- [ ] Use a strong password (Account), and keep the recovery code somewhere safe.
- [ ] Use option B (Tailscale) or C (with Cloudflare Access), never a tunnel to port 80, never
      router port forwarding, never `tailscale funnel`.
- [ ] Give MariaDB's `root` a password: in phpMyAdmin on the store computer > User accounts >
      root (all three) > Change password. Afterwards, run the tools with `--root-password=...`.
- [ ] Make MariaDB listen only on the store computer: in `C:\xampp\mysql\bin\my.ini`, under
      `[mysqld]`, set `bind-address=127.0.0.1`, then restart MySQL.
- [ ] Keep `'debug' => false` in `app\config.php`.
- [ ] Lost phone: change the password on the computer (this logs out every other device) and
      remove the phone in the Tailscale admin console.
- [ ] On a phone that others use, log out after use (Menu > Log out).

## Known limits

- The store computer must be on with Apache and MySQL running; the phone reaches it, not a copy.
- The computer and a phone may act on **the same record at the same moment** (for example, voiding
  a sale on one while recording a return of it on the other, or two utang for one customer): the
  second one waits for the first and then sees it, so the records stay right (BUG-01 to BUG-03 in
  `SYSTEM_AUDIT_REPORT.md` are fixed, see `MOBILE_QA_REPORT.md`).
- If a product or customer **edit form** was opened on one device and the same details were changed
  on another device before it was saved, the save is refused with a message and the form shows the
  current details: make the change again. Nothing is overwritten without you seeing it.
- iPhone shows a plain screen in the store colour while the app starts (no custom splash image).
- One login (the owner). There are no staff accounts or roles in this system.
