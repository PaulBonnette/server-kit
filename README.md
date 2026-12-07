# server-kit

**server-kit, because AI.** AI-driven bots try every server on the internet for every mistake, all day. server-kit sets your servers up right, deploys to them, and checks every one of them, so you find the mistakes first.

> [!WARNING]
> **Work in progress. Do not use this yet.**
> server-kit is new and incomplete. Commands, config and behaviour will change without notice, and it has not been tested on servers other than the author's. Don't rely on it to tell you a server is healthy or secure, and don't point it at servers you care about. It is published so the work is visible, not because it is ready. The [MIT license](LICENSE) applies: **no warranty of any kind**.

Manage the servers a **Laravel project** runs on, from the project itself: set them up securely, deploy to them, and check them every day. Laravel on Caddy today; Laravel on nginx and Python on a Raspberry Pi are planned (see [Types](#types)).

```bash
composer server list --ping                     # servers in .env, and whether SSH reaches them
composer server add                             # add a server to .env (asks for address, alias, type, login)
composer server info                            # each server: site, repository and commit (behind?), services, firewall
composer server stats website                   # visitors and traffic from the access log (GoAccess); --html for a report, --trend by week or month
composer server config --compare                # your types and services next to today's standard ones
composer server edit test                       # change a server's address, login, domain, ... (asks; or --host= --user= ...)
composer server ssh --server=production         # open a shell in the app folder
composer server health                          # every check on every server, in parallel: passed, warnings, failures
composer server health --warn                   # every server, but only its warnings and failures
composer server health --list                   # one line per server: how many checks passed ✓, warned ! and failed ✗
composer server health --server=web-1,web-2     # only these (names or tags)
composer server audit --server=production       # firewall, SSH, fail2ban, automatic updates, pending patches
composer server links                           # every link on each site works (--external: links to other sites too)
composer server run --server=all -- df -h /     # one command everywhere
composer server user --server=production        # non-root sudo user + key-only SSH (see below)
composer server setup --server=production       # set a server up for its type, from a fresh install
composer server deploy --server=production      # put this project on it (first time: walks you through it)
composer server branch feature --server=test     # deploy this branch to test (no branch: show which it deploys)
composer server path /var/www/example.com --server=test   # where the app lives on test (no path: show it)
composer server key --server=production --add=~/.ssh/backup_ed25519.pub   # add a backup key
composer server access                          # prove every key still gets in, with sudo
composer server alerts                          # a message on your phone when root or admin logs in, or a login fails (ntfy); --test, --off
```

Each `composer server <x>` is the same as `php artisan server:<x>`.

**Naming servers:** `--server=` takes a server name, a tag or `all`. Repeat it or separate with commas (`--server=web-1,web-2`). A plain name works as a shortcut (`composer server ssh production`), but not both styles in one command. For `run`, put the remote command after `--` so its options (`-h`, `-la`, …) aren't read as server-kit's.

## How it works

- **Servers live in `.env`** (`SERVER_KIT_1_HOST=...`). Each project lists its own servers; a central project can list all of them.
- **Plain SSH from your machine**, using your own keys, agent and `~/.ssh/config`. Nothing is installed on the servers and no port is opened. Servers whose firewall only allows SSH from certain IPs keep working, because you connect from one of those IPs.
- **One SSH session per server**: all of a server's checks run as one script, and all servers are checked at the same time.
- **Standards in the package, your changes in the project**: server-kit's config holds every setting with its standard value: the types of server, the ports each service opens, PHP version and extensions, SSH settings, the health checks… Your project's `config/server-kit.php` holds only what it does differently, so new checks and fixes arrive with `composer update`. `health` reports every difference between a server and its standard.

## Install

```bash
composer require --dev paulbonnette/server-kit
composer server config      # writes config/server-kit.php (add does it too, the first time)
```

`config/server-kit.php` holds **only what this project does differently**. The standards stay in the package: types, services and their ports, PHP extensions, security settings and the health checks. A new file is all comments (each setting with its standard value, ready to uncomment), so it changes nothing until you do:

```php
// Health checks: every standard check runs. Turn one off by name, or add your own.
// 'checks' => [
//     'skip' => ['sitemap'],
//     'add' => [App\Health\QueueDepth::class],
// ],
```

Because nothing standard is copied into your project, there's no config version to keep up: `composer update` brings new checks, types and fixes, and your file stays as it is. It only needs a change when server-kit renames or removes a setting it uses, and then `health` says which and what to do instead.

```bash
composer server config --all        # every setting, with its standard value and what it does
composer server config --compare    # what your file changes: each setting next to its standard value
composer server config --force      # write the short file again (yours is kept as config/server-kit.old.php)
```

The package is not on Packagist yet. Add the repository first:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/PaulBonnette/server-kit" }
]
```

and require `"paulbonnette/server-kit": "dev-main"`. Composer will ask to allow the `paulbonnette/server-kit` plugin (it adds the `composer server` command).

You need `ssh` on the machine you run it from. Inside Laravel Sail the container has neither the `ssh` client nor your keys, so run it on the host (with PHP installed there) or use `php artisan server:...` from a shell that has SSH.

## Servers

The first time you run any `composer server ...` command with no server in `.env`, it asks for one (address, an alias, who to log in as), saves it to `.env` and carries on. `composer server add` asks the same for the next one (`composer server add staging --host=203.0.113.20 --user=root` in scripts). Or add them yourself:

```dotenv
SERVER_KIT_1_ALIAS=production
SERVER_KIT_1_TYPE=laravel-caddy               # a type: laravel-caddy (planned: laravel-nginx, python-pi)
SERVER_KIT_1_HOST=203.0.113.9
SERVER_KIT_1_USER=admin
SERVER_KIT_1_PATH=/var/www/example.com        # app folder (a 'current' symlink inside is followed)
SERVER_KIT_1_URL=https://example.com          # for the HTTP and certificate checks
SERVER_KIT_1_TAGS=web,production
SERVER_KIT_1_BRANCH=main                      # the branch deploy puts on it (default main)
SERVER_KIT_1_DATABASE=postgresql              # optional: its database (postgresql, mysql, mariadb or sqlite), instead of its type's
SERVER_KIT_1_DB_PASSWORD=...                  # optional: the app's database password (default: random, made on the server)

SERVER_KIT_2_ALIAS=gardenpi
SERVER_KIT_2_HOST=192.168.1.40
SERVER_KIT_2_USER=pi
SERVER_KIT_2_TYPE=python-pi
SERVER_KIT_2_PATH=/home/pi/my-project         # project folder; its venv is .venv inside
```

Whenever server-kit changes `.env`, its settings start with a notice that server-kit is a work in progress and with `SERVER_KIT_SSH_FROM` (added above the servers first, if they aren't there), and every server gets its `SERVER_KIT_n_TYPE` line right after its alias (`laravel-caddy` for one that had none). Who may SSH in is set once for all servers, and can be replaced per server (see [Firewall rules](#firewall-rules)):

```dotenv
SERVER_KIT_SSH_FROM=198.51.100.25             # your address(es): IPs or CIDR ranges, comma separated
SERVER_KIT_2_SSH_FROM=192.168.1.0/24          # gardenpi: only from the LAN
```

The **alias** is lowercase letters and digits, starting with a letter (27 at most): the app's database is named after it (`production`), and its database user is `{alias}_user` (`production_user`). To rename a server: `composer server edit <name> --alias=<alias>`.

To change a server, `composer server edit <name>` asks for each setting with the current value as the default, or changes only what you pass (`--host`, `--user`, `--port`, `--url`, `--path`, `--type`, `--tags`, `--branch`, `--identity`, `--alias`, `--db-password`; `-` clears the domain, tags, key file or password). The database password is asked without echo and never shown. A new address forgets the old SSH host key. **Rebuilt a server at the same address?** Its host key changed, and SSH refuses to connect until the old one is gone:

```bash
composer server edit test --user=root --forget-key
```

Also accepted: `SERVER_KIT_n_PORT` and `SERVER_KIT_n_IDENTITY` (a key file). Servers can be listed directly in `config/server-kit.php` under `servers` too.

## Types

Each server has a type (`SERVER_KIT_n_TYPE`), and a type says everything about that kind of server. server-kit grows type by type:

| Type | | For | Services |
|---|---|---|---|
| `laravel-caddy` | supported | Laravel behind Caddy over HTTPS: medium to heavy load websites | ssh, caddy, php*-fpm, cron |
| `laravel-nginx` | not yet supported | Laravel behind nginx: high-volume websites | ssh, nginx, php*-fpm, cron |
| `python-pi` | not yet supported | Python on a Raspberry Pi: sensors, file servers and the like; nothing listens but SSH | ssh, cron |

`setup` and `deploy` refuse a type that isn't supported yet, rather than half set up a server. `health` still runs on it, since checks only read a server. Every type runs through the same tests (`tests/Unit/TypesTest.php`), so supporting a planned one means switching on its `'supported'` flag and making what fails there pass.

A type in server-kit's config:

```php
'laravel-caddy' => [
    'about' => 'Laravel behind Caddy over HTTPS: medium to heavy load websites',
    'supported' => true,
    'app' => 'laravel',                                 // what deploy and setup do: laravel, python or null
    'services' => ['ssh', 'caddy', 'php*-fpm', 'cron'], // must be running; their ports are opened
    'check_list' => 'laravel',                          // which list of health checks
],
```

- **A service opens its ports** on every server that runs it. A service that opens nothing (`php*-fpm`, `cron`, your own programs) needn't be in `services`.
- **A server that is a bit different:** in your `config/server-kit.php`, make a type `like` a standard one and write only what differs, then set that server's `SERVER_KIT_n_TYPE`:
  ```php
  'types' => [
      'laravel-worker' => ['like' => 'laravel-caddy', 'about' => 'queue workers, no website', 'services' => ['ssh', 'php*-fpm', 'cron']],
  ],
  ```
  A type can also set the login `user` and its own `jobs`.
- **Your own service with a port:** add it to `services` in your file, e.g. `'my-dashboard' => ['8080/tcp' => '192.168.1.0/24']`, and to your type's services.

Settings are kept by type, never by alias, so renaming a server changes nothing else.

**Operating system:** server-kit is made for **Ubuntu 26.04 or later** (and Debian 13 or later, which is what Raspberry Pi OS is). There's nothing to configure: on an older or other system, `setup` and `user` stop before changing anything, and the `os` health check fails.

## Checks

| Category | Check | What it looks at |
|---|---|---|
| system | `os` | Ubuntu 26.04 or later, or Debian 13 or later (fails on anything older) |
| | `disk` `memory` `load` | usage against the limits in `standards.resources` |
| | `time` | the clock is synced (NTP) |
| patches | `updates` | pending updates and **security** updates (simulated `apt-get dist-upgrade`, no root needed) |
| | `reboot` | a reboot is waiting, and for how long |
| security | `firewall` | ufw is active, default incoming is deny, **every allow rule matches the config, port by port and source by source**, and **SSH is not open to everyone** |
| | `admin-user` | server-kit logs in as a non-root user with passwordless sudo: not root, and not the app user |
| | `app-user` | the app user exists, owns the app folder, has no sudo, and can't log in over SSH (Laravel types) |
| | `access` | the login user has a backup key (at least `security.min_keys`, default 2) |
| | `ssh` | no password login of any kind, root can't log in (`sshd -T`) |
| | `fail2ban` | running, with its `sshd` jail (fails without it), and each jail's failures and bans since fail2ban started |
| | `auto-updates` | unattended-upgrades installed, switched on, and actually running |
| software | `services` | each service in the server's type is running |
| | `php` `composer` `node` | installed, minimum version, required PHP extensions |
| web | `dns` | the domain (and its `www.` name, if it has a record) points to the server in public DNS, not elsewhere or through Cloudflare's proxy (run from your machine) |
| | `caddy` | running, restarted by systemd if it stops, a certificate for the domain (and its `www.` name) with enough days left, and no failed attempts to get or renew it in the last 24 hours since its last success (read on the server, so it works even when the site isn't reachable from your machine) |
| | `python` | python3 and the project's venv are recent enough; `pip check` finds no broken dependencies |
| laravel | `app-env` | the app's `.env` has production settings: `APP_ENV` (`app.expect_env`), `APP_DEBUG` off, no forced `DEBUGBAR_ENABLED`, an `APP_KEY`, the values in `app.env` (e.g. `LOG_LEVEL=warning`), and only the app user and `www-data` can read it. Warns when `APP_URL` isn't the site's address, `SESSION_SECURE_COOKIE` isn't on for an https site, a MySQL/PostgreSQL `DB_PASSWORD` is empty, or `.env` changed after `config:cache` (the app still runs on the old values). Only those lines are read; for the key and password only whether they're set |
| | `scheduler` | something runs `schedule:run` |
| | `queue` | enough `queue:work` / Horizon processes |
| | `http` `certificate` | the site answers 200; the TLS certificate has enough days left (run from your machine) |
| | `exposed` | files that must never be public aren't served (28, asked all at once, only the start of each): `.env` and the copies editors and backups leave (`.env.bak`, `.env.old`, `.env~`, …), `.git/config` and `HEAD`, the SQLite database (`database/database.sqlite`), SQL dumps and site archives (`backup.sql`, `site.zip`, …), `auth.json` and `.vscode/sftp.json` (tokens and passwords), `laravel.log`, `composer.json` and `.lock` (exact versions), `phpinfo.php`, and Laravel's tools that must not be open in production (Ignition's `_ignition`, Debugbar, Telescope, Horizon, Log Viewer). Bots ask for these all day; it fails only when what comes back really is the file (run from your machine) |
| | `public-files` | nothing private in the app's `public/` folder, whatever its name: dumps, databases, archives, backups and editor copies (`*.sql`, `*.sqlite`, `*.zip`, `*.bak`, `*~`, …), `.env*`, keys, logs, `composer.lock`, `phpinfo` scripts, a `.git` folder. The web server hands out anything there to whoever guesses its name (`public/build` and the `public/storage` uploads are left out) |
| | `sitemap` | `robots.txt` is there, doesn't shut every search engine out, and names a sitemap that lists the site's pages; warns otherwise (run from your machine) |
| | `not-found` | the last 24 hours of 404s in Caddy's access log: how many and the addresses asked for most (mostly bots, only reported). Warns about **broken links**: 404s that came from one of the site's own pages |
| backup | `backups` | the newest file in the backup folder is recent and not empty |
| jobs | `jobs` | systemd jobs run by timers last succeeded, recently (e.g. a Python upload job) |

Turn a check off in your `config/server-kit.php` with `'checks' => ['skip' => ['sitemap']]`, or run your own check classes on every server with `'add' => [...]`.

`health` lists every check: passed, warnings and failures. `--warn` shows only the warnings and failures (each server still gets its summary line); `--details` adds each check's detail lines.

`--list` is the quick look at every server: one line each, in the order they're configured, with its domain, its address, and how many checks passed (green ✓), warned (yellow !) and failed (red ✗). An unhealthy server stands out at a glance; the last line names it, and `composer server health --server=NAME` shows its details and how to fix each problem. `--list --warn` leaves out the healthy servers, for when there are hundreds.

```
website  example.com   203.0.113.10  29 ✓
test     no domain     203.0.113.11  21 ✓  1 !  5 ✗
sensor   no domain     203.0.113.12  14 ✓

2 healthy · 1 failing
The details, and how to fix each problem: composer server health --server=test
```

Every server runs at the same time: up to 64 SSH sessions at once, while the checks that run from your machine (`http`, `certificate`, `dns`, `exposed`, `sitemap`) run for 16 servers at a time in separate processes (on Linux and macOS; elsewhere one server after another). `health` exits with code 1 when anything fails, so it can run from cron or CI.

### Links

`composer server links` follows every link on each site from your machine, the way a visitor would: the pages in the sitemap (and the home page), every page they link to, and the pictures, scripts and stylesheets each page loads. It lists each link that doesn't work, with the pages that link to it, and exits with code 1 if there is one. `--external` also checks links to other sites, with one request each; an outside site that answers 403, 429 or something odd may only be refusing automated visits, so those are warnings to check by hand, and only 404, 410 or a domain that no longer exists counts as broken. It reads up to 500 pages per site (`--max=N`), a few requests at a time, and `--json` prints the results.

It isn't part of `health`: reading every page is too many requests for a check that runs often. Run it after a deploy, or once a week. Between runs, the `not-found` check warns about broken links that real visitors hit.

### Root access

`firewall` and `ssh` need root to read ufw and sshd settings. They use `sudo -n` (never a password prompt) and show as skipped if that isn't allowed. To allow just those two commands for a user that otherwise has no sudo (here `ops`):

```
# /etc/sudoers.d/server-kit
ops ALL=(root) NOPASSWD: /usr/sbin/ufw status verbose, /usr/sbin/sshd -T
```

## The server users: an admin with sudo, an app user without

server-kit assumes your SSH key is already installed on every server (on a new cloud server that is usually root's key). From there it expects two users:

| User | Setting | sudo | SSH login | Used for |
|---|---|---|---|---|
| `admin` | `security.user` | passwordless | your keys | server-kit logs in as this one: setup, health, firewall |
| `deploy` | `app.user` (Laravel types) | **none** | none | owns the app folder and the deploy key; runs Composer, Artisan and the scheduler |

Everything the app runs, including every dependency's install scripts, runs as the app user. Without sudo, a bad package can reach the app and its `.env`, but not root, SSH or the firewall. server-kit runs the app's commands with `sudo -u deploy`. To run one yourself: `sudo -u deploy php artisan ...` from the app folder. **Composer and the app must never run as root, or as the admin user.**

Also expected:

- **No password login of any kind** (`PasswordAuthentication`, `KbdInteractiveAuthentication`, `PermitEmptyPasswords` all `no`), and **root can't log in** (`PermitRootLogin no`).

The `admin-user`, `app-user` and `ssh` checks fail when that isn't so. `setup` creates the app user, and takes sudo away from it if it had any. For the admin user, run:

```bash
composer server user --server=production
```

That command, over your current key login:

1. creates `admin` with no password (key login only), or fixes it if it exists. It refuses the app user's name
2. gives it passwordless sudo (`/etc/sudoers.d/90-server-kit-admin`, checked with `visudo` first)
3. installs the key(s) you log in with now (plus `--key=~/.ssh/other.pub` if given)
4. tests a **brand-new** login as `admin`, including sudo, and stops without touching SSH if it fails
5. makes SSH key-only with no root login (`/etc/ssh/sshd_config.d/00-server-kit.conf`, checked with `sshd -t`), then tests a new login again and **puts the old settings back if it fails**
6. offers to set `SERVER_KIT_n_USER=admin` in `.env`

One SSH connection is opened at the start and kept open for the whole run, so the command can still undo its change even after root login is off. It asks before changing anything (`--yes` skips the questions; `--no-lockdown` stops after step 4). Running it again is safe.

Passwordless sudo means whoever holds the admin user's key effectively has root. That is the usual trade-off for a key-only setup run by one person, and why the app never runs as that user.

## Never lose your way in

Root login and passwords are off, so your SSH key is the way in. server-kit guards it four ways:

1. **You test it yourself before it counts.** After `server user` turns off root and password login, and its own new login worked, it asks you to log in from a **new terminal** the way you normally do. The original connection stays open meanwhile. Answer no, or don't answer within 5 minutes (`--wait=`), and the SSH change is undone over that connection. `--yes` skips this question (the automatic test still runs).
2. **A backup key.** The `access` health check warns while the login user has only one key (`security.min_keys`, default 2):
   ```bash
   ssh-keygen -t ed25519 -f ~/.ssh/backup_ed25519      # once; keep the private half somewhere safe, not only on this computer
   composer server key --server=production --add=~/.ssh/backup_ed25519.pub
   ```
   Adding a key tests a login with it straight away when the private half is next to the `.pub` file. `composer server key --server=production` lists the keys.
3. **Test every key regularly.** List backup private keys in config and `server access` logs in with each, plus your usual login, and checks sudo:
   ```php
   'security' => ['backup_keys' => ['~/.ssh/backup_ed25519']],
   ```
   A central ops project can run it weekly, so a broken backup key turns up long before you need it.
4. **When SSH doesn't work at all**, `user` and `setup` end by printing the way back in:
   - **Cloud server:** your provider's web console. On DigitalOcean use the **Recovery Console**, which works like a screen and keyboard on the server and doesn't go through SSH or the firewall. (The newer Droplet Console connects over SSH, so the firewall can block it too.) Logins there need a password, and server-kit users have none: set the root password first with the droplet's *Reset root password*.
   - **Your address changed** (SSH is only allowed from `SERVER_KIT_SSH_FROM`, and most home connections get a new address now and then): in the console, `ufw allow from <new IP> to any port 22 proto tcp`, then put the new address in `SERVER_KIT_SSH_FROM` and run `setup` again to tidy the rules. A provider firewall you edit in the web panel (such as a DigitalOcean Cloud Firewall) or a VPN like Tailscale avoids this altogether.
   - **Raspberry Pi:** a keyboard and screen, or the SD card in another computer.

Logged in as the user, `sudo -i` gets you root. To allow root login again, delete `/etc/ssh/sshd_config.d/00-server-kit.conf` and reload ssh.

## Login alerts

A message on your phone when certain users log in over SSH, through [ntfy](https://ntfy.sh) (free app for Android and iOS). For each user, choose when:

```php
'security' => ['login_alerts' => [
    'root' => 'always',         // every login (root login is off, so any is a surprise)
    'admin' => 'always',        // every login, including server-kit's own
    // 'admin' => 'first-time', // only from an address admin never logged in from before
    // 'admin' => false,        // no alerts for admin
]],
'notify' => ['quiet_minutes' => 10],   // 'always': logins from one address close together are one message
```

That's the standard: a message whenever root or admin logs in. server-kit logs in as admin, so its own `setup`, `deploy`, `health` and `run` send one too: expected, and a sign the alerts work. A deploy logs in many times, so logins from the same address within `quiet_minutes` (10) of the last one are one message; `0` sends one for every login. A login you didn't expect, from an address you don't know, is the one to look into. For fewer messages, set admin to `first-time`: it remembers each address per user on the server (`/var/lib/server-kit/login-alert/<user>`), and for IPv6 the /64 network, since phones and home routers change the rest of the address often.

**Failed logins** send a message too: a key that isn't allowed, a user that doesn't exist, root (refused, since root can't log in), or a client that gives up while logging in. SSH only takes connections from your own addresses (`SERVER_KIT_SSH_FROM`), so none of this should happen: it means someone on one of those networks, or a hole in the firewall. The message has the SSH log lines about that address, and an attempt at root is marked urgent. It goes through fail2ban, which setup installs and which already reads SSH's log: a jail `server-kit-failed-login` with fail2ban's own `sshd` filter, one failure enough, and an action that only sends the message. It blocks nothing (the `sshd` jail still bans after repeated failures) and then leaves that address alone for an hour, so a burst of tries is one message. Your own mistakes count too: a new laptop without its key, or `ssh root@...` from habit. `'failed_login_alerts' => false` turns it off. `alerts --test` proves it works: after the test message, it logs in as `server-kit-check`, a user that doesn't exist, and waits until fail2ban counts the failure, so a "Failed login" message reaches your phone too. If fail2ban doesn't see it within 20 seconds, the test fails: fail2ban isn't reading SSH's log. Your address is then let go again, so a real failure from it still sends a message. fail2ban's `sshd` jail never bans your own addresses (setup puts `SERVER_KIT_SSH_FROM` in its `ignoreip`; an address added later counts from the next setup), so the test can't lock you out; a failed login from them still sends a message.

To turn them off: say no when `setup` asks, `--off` below for servers that have them, or `'login_alerts' => []` in the config (a user `=> false` for one user), and `'failed_login_alerts' => false`.

```bash
composer server alerts --server=production      # install or update (default: every server)
composer server alerts --server=production --test   # test messages from each server, and a deliberate failed login (changes nothing)
composer server alerts --server=production --off
```

`setup` asks first thing whether to install login alerts (Enter = yes; `--no-alerts` skips the question). The first time, `setup` or `alerts` makes a long random ntfy topic, saves it in `.env` as `SERVER_KIT_NTFY_TOPIC`, and shows it: in the ntfy app, tap **+** and subscribe to that topic. No account or phone number is needed. Anyone who knows the topic can read the messages, so keep it out of the repository. Each server then sends a test message, whenever its alerts are new or changed: running `setup` again on a server whose alerts are already in place stays quiet. To use your own ntfy server, set `SERVER_KIT_NTFY_URL`. The `login-alerts` health check warns when a server's alerts are missing or differ from the config, and **fails when the server can't reach ntfy**, since then no alert would get through. It asks ntfy's health address (`/v1/health`), so a health check sends no message and your phone stays quiet. That proves the server can send; that your phone is subscribed only a test message shows: `composer server alerts --test` sends one from each server, with the settings its alerts use. A server that is down can't tell you anything: for that, run `composer server health` on a schedule from another machine.

How login alerts work: a line in `/etc/pam.d/sshd` runs `/usr/local/lib/server-kit/login-alert` whenever an SSH session opens (`pam_exec`, `optional`). The script sends the message in the background and ignores every failure, so it never blocks or slows a login. Its settings, topic included, are in `/etc/server-kit/login-alert.conf`, readable by root only. Root can switch it off, so it tells you about a login, not about everything afterwards.

## Setting up a server

```bash
composer server setup --server=production
```

From a fresh Ubuntu 26.04 (or Raspberry Pi OS) server where your key logs in as root, it first asks whether you want login alerts on your phone (see [Login alerts](#login-alerts)), then:

1. **user**: runs `server user` first if it is logged in as root (non-root sudo user, key-only SSH, no root login), then carries on as that user
2. **base**: installs pending updates (`--no-upgrade` skips this), turns on automatic security updates, installs fail2ban (guarding SSH through the journal; your own `SERVER_KIT_SSH_FROM` addresses are never banned, so a test or a typo can't lock you out), time sync, cron and ufw
   - **hostname**: the server's name in server-kit (`test`, `production`), so its prompt says `admin@test` rather than the cloud provider's droplet name. cloud-init is told to keep it after reboots. The `hostname` setting picks another name, or `false` leaves it alone. Servers reached by a `.local` name are left alone, since that name comes from the hostname
3. **app** (the type's `app`)
   - `laravel`: the app user (`app.user`, no sudo), Caddy (or nginx if that's in the type's services instead, see [HTTPS](#https)), PHP-FPM with the extensions in `standards.php.extensions` (plus `standards.php_packages`), Composer (the installer's checksum is verified), Node if `standards.node` is set, the app folder (`SERVER_KIT_n_PATH`, owned by the app user, group `www-data`) and the scheduler in the app user's crontab
   - `python`: python3 with venv and pip, git, and the project folder
   - **login alerts**, if you said yes to the first question (see [Login alerts](#login-alerts))
4. **firewall**: exactly the ports of the type's services. SSH is allowed only from `SERVER_KIT_SSH_FROM`: when the address you're connecting from isn't in it, setup offers to add it (to `.env` too). It is **never switched on unless the address you're connecting from is allowed SSH**, and if a new login fails right after, it is switched off again. Rules no service opens are removed (strict mode), after asking
5. **reboot**, when the updates need one (a new kernel, mostly): asked (Enter = yes; `--yes` reboots, `--no-reboot` leaves it to you), then it waits for the server to come back
6. **health check** of the result

It asks before each change (`--yes` skips the questions). Running it again is safe: only what's missing or different changes. Tested end to end against fresh Ubuntu 26.04 and Debian 13 servers.

## Deploying

To see what each server has, problems or not: `composer server info` (one server: `composer server info website`). It shows the site and app folder, the repository (this project's `origin`), the commit the server is at and how far behind the branch on origin it is, when that was deployed and the front end built, its services and whether they run, and the firewall its services open. It only reads.

### Stats

`composer server stats website` shows visitors and traffic, live in the terminal (q quits), from the site's access log, with [GoAccess](https://goaccess.io) on the server: visitors, page views, top pages, referrers, 404s, browsers and systems, bandwidth, by hour. Add `--html` for an HTML report saved in `storage/app/server-kit/` and opened in your browser, and `--days=7` for the last week only. Nothing goes to an outside service, and nothing is added to the site's pages. Setup installs GoAccess (Ubuntu's package) wherever Caddy keeps an access log; on a server set up before that, stats offers to install it.

Caddy writes the log (JSON, `/var/log/caddy/access.log`) starting with the first deploy or setup after you update server-kit. It holds visitors' full addresses, for looking into abuse, so only Caddy and root can read it, and logrotate rolls it daily and deletes it after `keep_days` (14). Reports show addresses anonymized (the last part zeroed). `'access_log' => null` turns the log off. Caddy's own rolling only goes by size, so a quiet site would keep its log forever: that's why logrotate does it. The `caddy` health check warns when a site has no access log.

For trends over weeks and months, `composer server stats website --trend` (`--by=month` for months) shows a table of the last 12 periods: days, visitors, visitors a day, page views, data, 404s, bot requests, and the change in visitors a day against the period before, then the latest period's top pages and referrers. It reads daily summaries kept on the server in `/var/lib/server-kit/stats.jsonl`: numbers only, no addresses, so they're kept for good while the access log is deleted after 14 days. Setup installs the script that writes them and a systemd timer (`server-kit-stats.timer`) that runs it just after midnight UTC, adding each finished day, and runs it once straight away for the days already in the log. Visitors are counted per day (an address and browser together, only in memory): a week's visitors add up its days, so someone who comes on three days counts three times. Bots (crawlers, uptime checkers, curl and the like) are counted apart and left out of visitors and page views. Page views are HTML pages answered with 2xx or 3xx.

```bash
composer server deploy --server=test
```

The server gets the code from the project's git remote (`origin`), not from your computer: the server's branch (`SERVER_KIT_n_BRANCH`, default `main`) as it is there. Deploy runs only from that same branch, so what you're looking at is what goes up. On another branch it stops: switch branches, or deploy that branch to that server with `composer server branch <branch> --server=<name>` (e.g. `test` on a feature branch, `production` on `main`).

The first time, deploy:

1. asks for what's missing and saves it to `.env`: the app folder (`SERVER_KIT_n_PATH`, default `/var/www/<project folder>`) and the site's domain (saved as `SERVER_KIT_n_URL=https://...`, blank if none yet). Each is asked only once
2. says if the server won't get everything: commits not pushed to that branch, uncommitted changes
3. offers to run `setup` if the server isn't set up yet
4. checks the server can read the repository. A public one is cloned over https. For a **private** one it offers a read-only **deploy key**: a key made on the server for that one repository, which can read it and nothing else. With the GitHub CLI (`gh`) logged in, the key is added to the repository for you; otherwise deploy shows the key and the page to paste it on, and waits
5. clones that branch into the app folder (later deploys bring the clone to the branch's latest commit instead; if files were changed on the server, deploy stops rather than lose them)

6. makes the app's `.env`, **only if there isn't one**. It's a copy of `.env.example` with:
   - `APP_ENV=production` (`app.expect_env`), `APP_DEBUG=false` and `APP_URL` from the domain, `SESSION_SECURE_COOKIE=true` for an https domain, and the values in `app.env` (by default `LOG_LEVEL=warning`): the production settings the `app-env` health check looks for
   - a new `APP_KEY`
   - the database: `SERVER_KIT_n_DATABASE` in `.env` says which (`postgresql`, `mysql`, `mariadb` or `sqlite`), or else its type's services. `postgresql`, `mysql` or `mariadb` there, and setup installed it (no port opened: only the server itself reaches it) with PHP's driver, and deploy sets `DB_CONNECTION` to match. None of them: what the app's `.env.example` says (Laravel's default is SQLite). One database per server: a type that lists two is refused. For SQLite (Laravel's default), `DB_DATABASE` is the full path to `database/database.sqlite`, which is created writable by PHP. For MySQL, MariaDB or PostgreSQL, `DB_DATABASE` is the server's alias, `DB_USERNAME` is `{alias}_user` and `DB_PASSWORD` is `SERVER_KIT_n_DB_PASSWORD`, or random when that isn't set. If that database server runs on the same machine, the database and user are created with that password; otherwise deploy says to create them

   The key and a random password are made on the server and never printed or sent to your machine; a `SERVER_KIT_n_DB_PASSWORD` reaches the server inside the script, on SSH's input, never on a command line. `.env` belongs to the app user and is readable by `www-data` (PHP-FPM) and no one else; the `app-env` health check fails if everyone can read it. An existing `.env` is never changed: edit it on the server (`sudo -u deploy nano .env`)

With Caddy, each deploy also points it at the domain (see [HTTPS](#https)), so a domain given at the first deploy is served from then on. When the domain has no certificate yet, Caddy is restarted so it asks Let's Encrypt at once.

Then, every deploy, as the app user: `composer install --no-dev`, `storage` and `bootstrap/cache` writable by PHP, `php artisan storage:link` (once), `php artisan migrate --force`, `php artisan optimize` (config, routes, views, events cached) and `queue:restart`. The front end is built and uploaded (below), and PHP-FPM is reloaded so the next request runs the new code.

Last, deploy loads the site from your computer and says what a visitor gets: the status code, or why it doesn't work (no certificate, and Caddy's reason for that, such as a firewall in front of the server). When the site doesn't work, deploy exits as failed.

### Front-end assets (Vite)

The server never runs Node, and built files never go in git. At each deploy, for a laravel server whose `package.json` has a `build` script:

1. the build is made **on your computer**, from the commit the server's clone is at: a clean checkout of exactly that commit (a temporary `git worktree`), not your working copy, so uncommitted changes and a running `npm run dev` don't get in. Its `.env` holds the server's `VITE_*`, `APP_NAME` and `APP_URL` values, since Vite puts those in the files at build time. Then `npm ci` (or `npm install` without a `package-lock.json`) and `npm run build`
2. the build folder (`public/build`) goes up over SSH, owned by the app user and readable by PHP. Every file goes in place before `manifest.json`, which is swapped last, so a page never asks for a file that isn't there yet
3. files of earlier builds stay for a week, for pages still open in a browser, then go. A file this build has is never removed, however old. `public/hot` (left by `npm run dev`) is removed on the server

Node and npm are needed on your computer (in WSL, Linux's own: the Windows `npm` won't do). `app.assets` in `config/server-kit.php` sets the commands, the folder and the days kept; `'assets' => null` switches the step off.

For laravel servers the deploy key, the clone and the app folder belong to the app user (`deploy`), not the admin user server-kit logs in as. Each repository gets its own key (`~/.ssh/deploy_<host>-<owner>-<repo>` in the app user's home) and SSH alias on the server, since a deploy key works for one repository only. GitHub's host key is built in; for other hosts the key is trusted the first time. When you retire a server, delete its key from the repository's deploy keys.

## HTTPS

The web server is whichever of `caddy` and `nginx` is in the type's services: Caddy in `laravel-caddy`, and only Caddy comes with HTTPS. With `nginx` listed instead, setup installs nginx with its default site, no certificate, and leaves it at that (the `nginx` service opens ports 80 and 443). With neither, no web server is installed.

With Caddy, Laravel servers run [Caddy](https://caddyserver.com), which serves `{path}/public` (or `{path}/current/public`) for the domain in `SERVER_KIT_n_URL` and gets its certificate from Let's Encrypt by itself. **Nothing listens on port 80**, and the firewall keeps it closed: Let's Encrypt checks the domain over port 443 instead (the TLS-ALPN-01 challenge), on the first request and at every renewal.

- **Renewal is automatic.** Caddy renews when about a third of the certificate's lifetime is left and keeps serving the old one until the new one is in place.
- **Caddy restarts itself.** setup adds a systemd drop-in (`Restart=on-failure`), so there is no need for supervisord. systemd also starts it at boot.
- **What it needs:** the domain's DNS points at the server, and port 443 reaches Caddy directly. A proxy in front that handles HTTPS itself (Cloudflare's orange cloud, a load balancer) makes the check fail. Wildcard certificates aren't possible this way.
- **Only once DNS points here.** Before writing the Caddyfile, setup and deploy look up the domain from your machine and compare it with the server's address. If it points elsewhere, has no record yet, or goes through Cloudflare's proxy, the domain is left out of the Caddyfile and you're told what to fix: Let's Encrypt's check could never pass, and each failed try counts toward its limit of 5 an hour, which can lock you out for a while even after DNS is fixed. Deploy again once it points here. When the server is reached over the LAN or a VPN (a private address), it can't be compared, so the domain is served anyway. A domain on a Reserved IP or load balancer in front of the server never matches: set `app.dns_check` to `false` for that server.
- **`www.` is handled too.** A bare domain (`example.com`) also gets `www.example.com`, which redirects to it; a `www.` domain gets the bare one. That second name is added only when its DNS already points to the same address (usually a CNAME `www → example.com`), checked from your machine at each setup and deploy. Without the record, setup says so and leaves it out; add the CNAME and deploy again. Subdomains like `app.example.com` get no `www.`.
- **Visitors typing `http://`** get no answer, since port 80 is closed. Browsers try HTTPS first for most typed addresses now.
- **The Caddyfile** (`/etc/caddy/Caddyfile`) is written by setup and deploy and replaced each time. A new one is checked with `caddy validate` first, and the old one is kept if it fails.
- **Checked by `health`:** the `dns` check (from your machine), the `caddy` check (on the server, for each name) and the `certificate` check (from your machine).

## Firewall rules

The firewall opens exactly the ports of the server's services (see [Types](#types)), each to the sources its service lists: `any`, `admin`, a name from `firewall.sources`, or raw IPs / CIDR ranges.

**SSH is never open to everyone by default.** The `ssh` service allows port 22 only from the `admin` source, which comes from `SERVER_KIT_SSH_FROM` in `.env` (or `SERVER_KIT_n_SSH_FROM` for one server) and is empty until you set it. `setup` offers to add the address you connect from. The `firewall` check fails on any server whose SSH port is open to everyone, even if the config says so, unless `firewall.ssh_from_anywhere` is `true`. It warns while SSH is allowed from a single address, since a home IP that changes would lock you out: add a second address or a range (`firewall.ssh_min_sources`, 0 = don't check). Caddy's port 443 is open to everyone; port 80 is closed (see [HTTPS](#https)).

Named sources keep the services readable:

```php
'firewall' => [
    'default_incoming' => 'deny',
    'sources' => [
        'any'    => ['0.0.0.0/0', '::/0'],
        'admin'  => [...],             // from SERVER_KIT_SSH_FROM
        'office' => ['203.0.113.10'],
        'proxy'  => ['198.51.100.5'],
    ],
    'strict' => true,   // any other allow rule on the server = fail
],

'services' => [
    'ssh'   => ['22/tcp' => ['admin', 'office']],
    'caddy' => ['443/tcp' => 'proxy'],
],
```

When two services open the same port, the first one in the type's list has it.

## Roadmap

- [x] `list`, `ssh`, `run`
- [x] `health` and `audit`
- [x] `links`: every link on each site
- [x] `user`: non-root sudo user and key-only SSH
- [x] `setup`: provision a fresh server for its type
- [x] `deploy`: first server, app folder, setup, repository access, clone
- [x] HTTPS: Caddy, certificates over port 443 that renew themselves
- [x] `deploy`: the app's `.env` (first time), with a key and database
- [ ] `deploy`: `rollback`, and releases side by side for no downtime
- [ ] `fix` (repair what audit finds, without a full setup)
- [ ] central "ops" project: all servers, scheduled checks, alerts, history

## Development

```bash
composer install
composer test
```


### The release test, on a real server

Before a release, server-kit runs on a brand-new server, start to finish. Make a throwaway cloud server (e.g. a DigitalOcean droplet, Ubuntu 26.04 or later) that root can log in to with your SSH key, add it to a project's `.env` (`composer server add`), then:

```bash
composer server selftest
```

It asks which server, and never offers or runs on one marked production (tagged `production` or `prod`, or called that). Before it changes anything it makes sure the server is brand-new, and stops if it isn't: root must log in with your key, and the admin user, `/etc/server-kit`, the app folder and any app's `.env` must not be there. Then you type the server's name.

It runs what a developer would and checks every result: `health` on the new server (it must find what a new server lacks), `user`, `setup`, `health` and `health --list`, `setup` again (nothing may change), `deploy` of this project twice (the first time and an update), a reboot, `health` once more, and `audit`. Every check must pass, apart from `http` (no domain), `app-env` before the deploy, and the warnings a single address and a single key give. Run it from any project: it uses that project's settings and code, so its types, its database (`postgresql` in a type's services gets PostgreSQL tested) and its front-end build are tested too. After the deploy a failure can be the project's, not server-kit's: it says so.

What keeps it safe: it has its own `.env` and `known_hosts` (cloud providers reuse addresses), the server gets no domain (never the one in your `.env`, which may be a live site's), and no scheduler or queue workers, so none of the app's jobs run there (it says so at the end: `composer server setup NAME` turns the scheduler on, if you keep the server). The deploy is what's on origin; a private repository gets a read-only deploy key, which it removes from GitHub at the end (with `gh`; otherwise it says to). At the end it writes back what changed: in your `.env` the server now logs in as the admin user, and your `known_hosts` gets the server's new host key in place of an older one for that address (a rebuilt server keeps its address but not its key, and SSH would warn that the key changed). If a step fails, fix it and carry on from after setup with `composer server selftest NAME --resume`, instead of rebuilding the server: it only resumes on a server with the marker an earlier selftest left (`/etc/server-kit/selftest`). The server is changed for good: rebuild or delete it afterwards. `composer test` doesn't run it.

## License

[MIT](LICENSE) © 2026 Paul Bonnette
