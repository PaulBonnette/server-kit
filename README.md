# server-kit

**server-kit, because AI.** Bots try every server on the internet for every mistake, all day. server-kit sets your servers up securely, deploys your Laravel project to them, and checks every one of them, so you find the mistakes first.

> [!WARNING]
> **Work in progress. Do not use this yet.** Commands, config and behaviour will change without notice. Don't rely on it to tell you a server is secure, and don't point it at servers you care about. [MIT license](LICENSE): **no warranty of any kind**.

It runs from your Laravel project, over plain SSH with your own keys. No agent runs on the servers, and the servers' addresses and logins stay in your project's `.env` on your computer, never in the app on the server.

## Install

The package isn't on Packagist yet. In `composer.json`:

```json
"repositories": [{ "type": "vcs", "url": "https://github.com/PaulBonnette/server-kit" }]
```

```bash
composer require --dev paulbonnette/server-kit:dev-main
```

Allow the plugin when Composer asks: it adds `composer server`. You need `ssh` where you run it (on the host, not inside Sail). Each `composer server <x>` is `php artisan server:<x>`.

## A new server, start to finish

Make an **Ubuntu 26.04** cloud server that root logs in to with your SSH key, then:

```bash
composer server add          # address, a name (e.g. production), its type; saved in .env
composer server setup production
composer server deploy production
composer server health
```

- **setup** makes an `admin` user with sudo and your key, turns off root and password login, installs updates, automatic security updates, fail2ban, the firewall (SSH only from your address), Caddy, PHP, Composer, the database, the app user and its queue workers (`app.queue_workers`), and offers login alerts on your phone. It asks before each section (base, app, firewall), so you can update just the firewall, and is safe to run again.
- **deploy** puts the project on the server from its source (`SERVER_KIT_n_SOURCE`, by default the project's git `origin`; a private repository gets a read-only deploy key), writes the app's `.env` the first time, runs Composer and migrations, makes `storage` and `bootstrap/cache` writable by both the app user and PHP, and builds the front end **on your computer**, so Node never runs on the server. Caddy gets the HTTPS certificate by itself once the domain points at the server.
- **health** checks everything below. Run `health --list` every day.

**Uploads:** setup lets PHP take files up to 64 MB (`standards.php.upload_max_filesize`, `post_max_size`). Laravel's disks save uploads with their own modes, which the app user (scheduler, queue workers) can't write, so give the `local` and `public` disks in `config/filesystems.php`:

```php
'permissions' => [
    'file' => ['public' => 0660, 'private' => 0660],
    'dir' => ['public' => 0770, 'private' => 0770],
],
```

The web server reads public files through the group `www-data`. Without this, `health` fails on the folders uploads make.

## Every day

```bash
composer server env website             # edit the app's .env as the app user; rebuilds the config cache if it changed
composer server cache website           # rebuild Laravel's config cache after a .env change (a cached config ignores .env)
composer server health --list           # one line per server: passed ✓, warnings !, failures ✗
composer server health --server=web     # one server in full, with how to fix each problem
composer server health --warn           # only warnings and failures
composer server health --security       # only security and patches: firewall, SSH, users and keys, updates, private files
composer server links                   # every link on each site works (--external: other sites too)
composer server info                    # what's on each server: site, commit (behind?), services, firewall
```

```
website  example.com  203.0.113.10  31 ✓
test     no domain    203.0.113.11  21 ✓  1 !  5 ✗

1 healthy · 1 failing
The details, and how to fix each problem: composer server health --server=test
```

All servers are checked at the same time. `health` exits with 1 when anything fails, so it can run from cron or CI.

### Visitors

```bash
composer server stats website              # visitors, pages, referrers, 404s, live in the terminal (q quits)
composer server stats website --html       # the same as a report in your browser (--days=7: the last week)
composer server stats website --trend      # visitors week by week, kept for good (--by=month)
```

From the site's own access log, read on the server with GoAccess: nothing goes to an outside service, and nothing is added to your pages. Addresses are hidden in reports, and the log itself is deleted after 14 days.

## All commands

| | |
|---|---|
| `list`, `add`, `edit` | the servers in `.env`; `edit NAME --forget-key` after rebuilding one |
| `ssh`, `run` | a shell in the app folder; one command on the servers you name, at once (`run --server=all -- uptime`) |
| `user`, `setup` | the admin user and key-only SSH; everything the server's type needs |
| `deploy`, `branch`, `path` | put the project on a server; which branch and folder it gets |
| `health`, `links` | is anything wrong (`--list`, `--warn`, `--security`); does every link work (too slow for health) |
| `info`, `stats` | what's on a server: site, commit, services, firewall; visitors (GoAccess) |
| `key`, `access`, `alerts` | add a backup key; test every key logs in; login alerts on your phone |
| `config` | your `config/server-kit.php`; `--all` shows every setting, `--compare` what you changed |
| `selftest` | test server-kit on a brand-new server and domain (see below) |

`--server=` takes a name, a tag, a comma list or `all`; a plain name works too (`composer server ssh production`). For a command's options: `php artisan server:<x> --help`.

## Servers in .env

```dotenv
SERVER_KIT_SSH_FROM=198.51.100.25         # who may SSH in: IPs or subnets, comma separated; a label helps you remember (home=203.0.113.7,lan=192.168.1.0/24)

SERVER_KIT_1_ALIAS=production             # lowercase; also names the database and its user
SERVER_KIT_1_TYPE=laravel-caddy
SERVER_KIT_1_HOST=203.0.113.9
SERVER_KIT_1_USER=admin
SERVER_KIT_1_SOURCE=git@github.com:you/example.git   # where the code comes from; the app lives in /var/www/example
SERVER_KIT_1_URL=https://example.com
SERVER_KIT_1_TAGS=web,production          # production: selftest never touches it
SERVER_KIT_1_BRANCH=main                  # what deploy puts on it
SERVER_KIT_1_DATABASE=postgresql          # optional: postgresql, mysql, mariadb or sqlite (default: its type's)
SERVER_KIT_1_QUEUE_WORKERS=2              # optional: queue workers setup runs (default 0)
SERVER_KIT_1_QUEUES=high,default,emails   # optional: every worker serves these, first one first (default: the default queue)
```

`.env` also gets `SERVER_KIT_NTFY_TOPIC` for login alerts. Keep both out of git.

### One folder that sees every project

Each project keeps its own servers in its own `.env`. A folder beside them can cover them all, with nothing copied (a bare name such as `shop` means the folder beside this one):

```dotenv
SERVER_KIT_PROJECTS=~/portfolio,~/shop
```

There, `composer server health`, `list`, `info` and `access` see every project's servers as one list, as if their lines were all in this `.env`, so `health --list` and `list` are one table. Projects that put different settings on the same machine are refused, naming the line to change. `composer server deploy portfolio` (or `setup`, `ssh`, ...) runs in the project that has that alias, with its `.env`, config and code. A listed folder doesn't need server-kit, or Laravel: a Pi's Python project can keep its `SERVER_KIT_` lines in its own `.env`, and the command then runs here with that file (a setting for every server that it doesn't have, such as `SERVER_KIT_SSH_FROM`, comes from here). Aliases must differ between projects. It works with `composer server`, not with `php artisan server:...`.

## Raspberry Pi (`pi-python`)

*Supported, but not yet run on a real Pi: try it on one you can reflash.*

Flash Raspberry Pi OS (32 or 64-bit: setup follows whichever it is) with Raspberry Pi Imager, and set a user, your SSH key and the hostname there. On WSL, Imager run on Windows installs the *Windows* key, not the WSL one, so the Pi refuses WSL with `Permission denied (publickey)`: `setup` adds the WSL key through Windows `ssh.exe` (or the password, if the Pi takes one). Log in on the Pi itself once (keyboard and screen) so it finishes its first-boot setup. Then:

```
SERVER_KIT_2_ALIAS=sensors
SERVER_KIT_2_TYPE=pi-python
SERVER_KIT_2_HOST=pi.local
SERVER_KIT_2_USER=pi                       # the Imager user: setup replaces it with the admin user
SERVER_KIT_2_SOURCE=git@github.com:you/pi-sensor.git   # or a folder on this computer: ~/pi-sensor
SERVER_KIT_2_APT_INSTALL=GPIO              # apt packages for its hardware (GPIO: pins, I2C, SPI, serial, and switches I2C and SPI on; or names like python3-smbus)
```

`composer server setup sensors` treats the Pi's first login like root: it makes the admin user (key-only SSH), checks that it works, then locks the first user out (no password, no sudo, no SSH; the account stays). It also keeps the logs on the SD card but capped, sets up zram swap, and adds the Raspberry Pi archive to the automatic updates. Hardware: `SERVER_KIT_n_APT_INSTALL` lists the apt packages this project needs (setup installs them, and its virtualenv can use them). `GPIO` also switches on I2C and SPI, so it needs no other line. To switch on just one bus, or 1-Wire, use `SERVER_KIT_n_INTERFACES=i2c` (or `spi`, `1wire`, comma separated) with package names instead of `GPIO`.

`composer server setup sensors` gives the project its own user (the alias) and its folder: `/srv/apps/` plus the repository's name, so `git@github.com:you/pi-sensor.git` lives in `/srv/apps/pi-sensor`. (`/srv` is Linux's standard place for what a machine serves; `apps` is server-kit's own folder in it.) `composer server deploy sensors` then puts the code there, makes its virtualenv and `.env` (made from `.env.example` once, never overwritten), then installs its **systemd units**: the `.service` and `.timer` files in the project's `systemd/` folder, with their `User=`, `Group=` and folder put right for this server. A comment after a value in the project's `.env` (`PORT=80   # web page`) is fine: its services read a copy without them, made each time they start (systemd alone would take the comment as part of the value). A project without a `systemd/` folder gets one unit from `SERVER_KIT_n_COMMAND` (default `main.py`) and `SERVER_KIT_n_RUN_EVERY`: minutes between runs, or `0` for a program that keeps running.

**A browser page: `pi-python-http`.** `pi-python` opens no port but SSH, so a project that only pushes its readings out needs nothing more. A project with a web page (a dashboard on port 80) uses `SERVER_KIT_n_TYPE=pi-python-http` instead: the same, plus port 80 (plain HTTP), open to **the same addresses as SSH**: `SERVER_KIT_SSH_FROM`, or this server's `SERVER_KIT_n_SSH_FROM`. Deploy lets the project's programs listen on port 80 without running as root.

**One project per Pi, as many programs as it needs:** a Pi takes one Python entry in `.env` (a second one with the same `HOST` is refused), so that separate projects can't interfere with each other over the GPIO pins and buses. That one project can run several programs: give each its own `.service` (and `.timer`) in its `systemd/` folder. `composer server health` checks each of them, and the Pi itself: temperature, power (under-voltage) and SD card errors.

## Where the code comes from

Every server, Ubuntu or Pi, has one source for its code, `SERVER_KIT_n_SOURCE` in `.env`:

```
SERVER_KIT_1_SOURCE=git@github.com:you/project.git   # a git repository: the server clones it (a private one gets a read-only deploy key)
SERVER_KIT_2_SOURCE=~/pi-sensor                      # a folder on this computer: copied to the server with rsync
```

**Every app server has a `SOURCE`**, so `.env` says where each one's code comes from. Setup and deploy ask for a missing one once, showing both formats, and save your answer; a Laravel server is offered this project's own git remote `origin` (the GitHub address you push to) as the default, which is written into `.env` too. Without a terminal, or with `--yes`, nothing is assumed: they stop and name the line to add.

A **git** source deploys the latest commit of the server's branch, so push first. A **folder** source copies the files as they are now, with no git: what the folder's `.gitignore` lists is left out, and the server keeps its own `.env`, virtualenv, `vendor` and `storage`. Files you delete in the folder are deleted on the server. (`SERVER_KIT_n_REPO` is the old name and still works.) The app's folder on the server follows the source's name and can't be set: `/srv/apps/<name>` for a Python project, `/var/www/<name>` for a Laravel app (`SERVER_KIT_n_PATH` is gone; a leftover line is refused with that explanation).

**A Pi's web page:** a `pi-python-http` source can end in `:PORT` too (`git@github.com:you/pi-sensor.git:80`). That port is the one the project is told to listen on (deploy gives its services `PORT`, after the project's own `.env`, so it wins), the firewall opens it (to your `SSH_FROM` addresses) instead of the type's port 80, and a port below 1024 is allowed for its services. A `pi-python` source takes no port: that type opens only SSH.

## Several Laravel apps on one server

Each app is its own entry in `.env`, with the same `HOST`. Its `SOURCE` can end in `:PORT` (443 if left out; **80 is plain http, every other port is https**), and `URL` is the domain only. Different domains can all use 443; the same domain needs a port each:

```
SERVER_KIT_1_ALIAS=shop
SERVER_KIT_1_TYPE=laravel-caddy
SERVER_KIT_1_HOST=203.0.113.9
SERVER_KIT_1_URL=example.com
SERVER_KIT_1_SOURCE=git@github.com:you/shop.git            # https://example.com

SERVER_KIT_2_ALIAS=blog
SERVER_KIT_2_TYPE=laravel-caddy
SERVER_KIT_2_HOST=203.0.113.9
SERVER_KIT_2_URL=example.com
SERVER_KIT_2_SOURCE=git@github.com:you/blog.git:4430       # https://example.com:4430
```

Setup gives each app its own Caddy file (`/etc/caddy/sites/<alias>.caddy`), its own queue workers (`server-kit-queue-<alias>@N`) and its own scheduler line, and opens the firewall for every app's port. It refuses a layout that can't work, and says what to change: two apps with the same domain and port, two apps in the same folder, or no app on 443 (Let's Encrypt checks the domain there). Before it changes anything, deploy and setup also read the server's own Caddy and nginx files and stop if another site already serves that domain and port. If you change an alias in `.env`, the old alias's site file is still there, and you're told so instead of running the app twice. A Pi runs one Python project (two Python entries on one host are refused), so that projects don't interfere over GPIO. All apps on a host still share one app user (`deploy`) and one PHP-FPM pool.

**One entry per machine:** entries with the same `HOST` and SSH port are one machine, so they must agree about it. If their `USER`, `TYPE`, `IDENTITY` or `SSH_FROM` differ, every command stops when `.env` loads, naming the entries and the line to make the same. Leaving a setting out in one of them is fine. `composer server user` updates every entry for the machine when it switches the login.

## Types and config

A server's type says what it is. server-kit grows one type at a time:

| Type | | For |
|---|---|---|
| `laravel-caddy` | supported | Laravel behind Caddy over HTTPS: medium to heavy load websites |
| `laravel-nginx` | planned | Laravel behind nginx: high-volume websites |
| `pi-python` | supported, not yet run on a real Pi | Python on a Raspberry Pi: sensors that push data out, no port open but SSH |
| `pi-python-http` | supported, not yet run on a real Pi | The same, with a browser page on port 80 for your `SSH_FROM` addresses |

The standards live in the package, so `composer update` brings new checks and fixes. **A normal project needs no config file: everything about a server is in `.env`.** Only to change a standard, `composer server config` writes a short `config/server-kit.php` that holds **only what your project does differently**: every line starts as a comment showing the standard value. The common changes:

```php
'checks' => ['skip' => ['sitemap'], 'add' => [App\Health\QueueDepth::class]],
'types' => ['laravel-caddy' => ['services' => ['ssh', 'caddy', 'php*-fpm', 'cron', 'postgresql']]],
'services' => ['my-dashboard' => ['8080/tcp' => '192.168.1.0/24']],   // a port the firewall opens
'security' => ['login_alerts' => ['admin' => 'first-time']],
```

**The database:** `postgresql`, `mysql` or `mariadb` in a type's services (or `SERVER_KIT_n_DATABASE`) and setup installs it, reachable from the server only, and deploy points the app at it. Otherwise the app uses SQLite.

## What health checks

Checks are shown in groups, from the machine up to the website. Within a group the most basic comes first, so the first ✗ is usually the cause of the ones after it.

- **system:** operating system, disk, memory, load, clock
- **updates:** pending and security updates, reboot needed, automatic updates on
- **access:** the firewall matches the config and SSH isn't open to everyone, SSH keys only and no root login, the admin and app users, a backup key, fail2ban, login alerts reach your phone
- **software:** the type's services run (named, e.g. `postgresql`), PHP and its extensions, Composer
- **app:** the production `.env` (`APP_DEBUG` off, a key, who can read it), **the server has the latest of its branch** (warns when a deploy was forgotten), **storage the app user and PHP can both write** (www-data owns storage, the app user bootstrap/cache, setgid 2770 folders, 0660 files), the scheduler, queue workers, backups, scheduled jobs
- **website:** DNS points here, Caddy and its certificate, the site answers, **no private file is served** (`.env` and its backups, `.git`, the SQLite database, dumps and archives, tokens, Laravel's debug tools) and **nothing private is in `public/`**, the sitemap, and 404s, with broken links

`--security` shows only **updates** and **access**, plus the private-file checks. A failed check says how to fix it.

## Safety

- **Two users.** server-kit logs in as `admin` (sudo, your keys). The app runs as `deploy` (no sudo, no SSH login), so a bad package can't reach root.
- **You can't lock yourself out.** `user` and `setup` test a fresh login before keeping any SSH or firewall change, and undo it if it fails. Add a backup key (`composer server key production --add=~/.ssh/backup_ed25519.pub`); `health` warns until you do. If SSH fails anyway: see [If you are locked out](#if-you-are-locked-out).
- **Login alerts.** A message through [ntfy](https://ntfy.sh) when root or admin logs in, or a login fails. `composer server alerts --test` proves it works.

## If you are locked out

- **Another key.** Add a backup key before you need one: `composer server key --server=NAME --add=~/.ssh/backup_ed25519.pub`, and keep its private half somewhere that is not this computer. `composer server access --server=NAME` checks that your way in still works; run it now and then.
- **A cloud server.** Use your provider's web console. On DigitalOcean that's the **Recovery Console**: it doesn't go through SSH or the firewall (the Droplet Console does, so the firewall can block it). It needs a password: set root's first with the droplet's *Reset root password*.
- **A Raspberry Pi.** Put the SD card in another computer and add your key to the admin user's `~/.ssh/authorized_keys`. A keyboard and screen can't log in: setup locks the first user's password and the admin user has none.
- **Your address changed** (SSH is allowed only from `SERVER_KIT_SSH_FROM`). From the console: `sudo ufw allow from <new IP> to any port 22 proto tcp`, then put the new address in `SERVER_KIT_SSH_FROM` in `.env`.

## The selftest

Before a release, test server-kit on a brand-new server and a test domain, from any project:

```bash
composer server selftest test --domain=test.example.com
```

It deploys its own test app ([server-kit-testapp](https://github.com/PaulBonnette/server-kit-testapp): Laravel, Filament, a login, uploads), not your project, then checks setup, deploy, logins and uploads, every other command, and finally the logs and files for security problems. It never runs on a server marked production, and stops before changing anything unless the server is brand-new and the domain points at it. See [TESTING.md](TESTING.md).

## Development

```bash
composer install
composer test
```

Planned: `laravel-nginx`, deploy rollback, and a central project that checks every server on a schedule.

## License

[MIT](LICENSE) © 2026 Paul Bonnette
