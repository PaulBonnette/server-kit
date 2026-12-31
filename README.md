# server-kit

**Turn a fresh Ubuntu server into a locked-down home for your Laravel projects, without being a server expert.** One command sets up the firewall, SSH keys, HTTPS and automatic security updates, with settings from the CIS security list that you don't have to look up. One command deploys your project, or several projects to the same server. And one command checks the health and security of all your servers, and says what's wrong and what to type to fix it, in plain words and without clutter. It works on cloud servers such as DigitalOcean droplets, on Ubuntu servers in your own network, and for Python projects on a Raspberry Pi.

```bash
composer server setup     # lock the server down and install what your project needs
composer server deploy    # put your project on it, or update it
composer server health    # see what's wrong, and the command that fixes it
```

**The difference it makes:** a fresh Ubuntu 26.04 server scored 57 of 100 in a security scan with Lynis. After `setup` it scored 72. [See what changed](#a-fresh-server-before-and-after), or [install it](#install).

> [!WARNING]
> **Beta. Not yet recommended for production.** Commands, config and behaviour will change without notice. Don't rely on it to tell you a server is secure. [MIT license](LICENSE): **no warranty of any kind**.

| Your server | What server-kit does with it |
|---|---|
| **Cloud server** (Ubuntu 26.04 or later), such as a droplet | runs one or more Laravel projects, with Caddy or nginx, PHP, a database and HTTPS |
| **Server in your own network** (Ubuntu 26.04 or later) | the same, and no port has to be open to the internet |
| **Raspberry Pi** (64-bit Raspberry Pi OS) | runs Python projects that read sensors, with or without a web page |
| **Backup server** (Ubuntu 26.04 or later) | keeps your other servers' backups, where a hacked server can't delete them |

**Ubuntu 26.04 is the minimum.** On an older version `setup` stops before it changes anything, and says why.

## Hard jobs it makes easy

| The job | How |
|---|---|
| Lock down SSH: keys only, no root login, without locking yourself out | `composer server setup` |
| Open only the ports your site needs, and SSH only to you | `composer server setup` |
| Get an HTTPS certificate and keep it renewed | `composer server setup`, `deploy` |
| Install security updates every day, and know when a restart is due | `composer server setup`, `health` |
| Apply dozens of small security settings from the CIS list | `composer server setup` |
| Give files the right owner and permissions, so a hacked site can't change its own code | `composer server deploy` |
| Move queues and cache from the database to Valkey (works like Redis), and back | `composer server redis` |
| Run several projects on one server, each with its own site, queue workers and scheduler | `composer server setup`, `deploy` |
| Go back to the version that worked | `composer server rollback` |
| Find a leaked `.env`, an open port or a program that shouldn't be there | `composer server health` |
| Make backups, and prove that they can be restored | `composer server backups` |
| Know at once when someone logs in | `composer server alerts` |
| Make sure every key still gets in, and add a spare one | `composer server access`, `key` |
| Look after ten servers as easily as one | `composer server health --list` |

## Why not do it by hand, or ask an AI?

- **One forgotten setting is enough.** Bots try every server on the internet, all day, for a password login, a readable `.env` or a missed update. server-kit does every step the same way every time, then checks the server itself.
- **Mistakes are quiet.** The site loads, and nobody notices that updates stopped. `health` does.
- **Easy to read.** One line for each check, and one line that sums it all up. `--status=warn,fail` shows only what needs you, and `--list` gives each server a single line.
- **You can't easily lock yourself out.** A new login or firewall rule is tested first, and undone if it fails.
- **Nothing extra to trust.** It works over plain SSH with your own keys: no agent on your servers, no account, and your list of servers stays in `.env` on your computer.
- **Your AI can use it too.** `--json` lets an assistant read the results, and `composer server skill` tells it what it may do. The AI helps, server-kit checks, you decide.

## Every server at a glance

Watching your servers should be easy. One command shows how every one is doing, your droplets and the machines inside your network together. (These servers are made up.)

```bash
composer server health --list
```

```
Server      Domain            Address             Tags             Open ports  Pass  Warn  Fail
shop        shop.example.com  admin@203.0.113.10  web, production  22 80 443   31
blog        blog.example.com  admin@203.0.113.11  web              22 80 443   29    2
staging     test.example.com  admin@203.0.113.12  test             22 80 443   27    2     2
greenhouse  no domain         admin@192.168.1.50  sensors          22 80       20
workshop    no domain         admin@192.168.1.51  sensors          ✗ Connection timed out

2 healthy · 1 with warnings · 2 failing
The details, and how to fix each problem: composer server health --server=staging,workshop,blog
```

At a glance you know the shop is fine, staging needs work and the Pi in the workshop isn't answering. In a terminal, passes are green, warnings yellow and failures red. **Open ports** shows what each firewall lets in now: white to anyone, gray only your addresses.

Only the servers that need you:

```bash
composer server health --list --status=warn,fail
```

```
Server      Domain            Address             Tags             Open ports  Pass  Warn  Fail
blog        blog.example.com  admin@203.0.113.11  web              22 80 443   29    2
staging     test.example.com  admin@203.0.113.12  test             22 80 443   27    2     2
workshop    no domain         admin@192.168.1.51  sensors          ✗ Connection timed out

2 healthy · 1 with warnings · 2 failing
The details, and how to fix each problem: composer server health --server=staging,workshop,blog
```

Only one group, by its tag:

```bash
composer server health --list --tag=sensors
```

```
Server      Domain     Address             Tags     Open ports  Pass  Warn  Fail
greenhouse  no domain  admin@192.168.1.50  sensors  22 80       20
workshop    no domain  admin@192.168.1.51  sensors  ✗ Connection timed out

1 healthy · 1 failing
The details, and how to fix each problem: composer server health --server=workshop
```

## Maintenance made easy

Every warning and error says what is wrong and gives you the command that fixes it.

```bash
composer server health --status=warn,fail
```

Only what needs your attention, on every server.

```bash
composer server health --security
```

Only security: the firewall, SSH, users and keys, updates, and private files anyone could fetch.

For example:

```
  access
            ✗ firewall        SSH (22/tcp) is open to everyone
              → Fix           composer server setup --server=staging --no-upgrade  (allow SSH only from your addresses)
              → Excuse        composer server excuse --server=staging --check=firewall
```

## Security set up for you, automatically

`setup` and `deploy` do the work that usually takes a long evening and a dozen guides. A server on your own network gets it too: a single infected laptop or gadget beside it is enough.

### A fresh server, before and after

The same cloud server with Ubuntu 26.04, first as it comes and then after `composer server setup`, measured with [Lynis](https://cisofy.com/lynis/) 3.1.6 in December 2026:

| | Fresh Ubuntu | After `setup` |
|---|---|---|
| **Lynis score** (of 100) | **57** | **72** |
| Lynis warnings | 1 | 0 |
| Lynis suggestions | 47 | 35 |
| Kernel settings Lynis wants different | 15 | 5 |

| What changed | Fresh Ubuntu | After `setup` |
|---|---|---|
| Security updates | some waiting | installed |
| Firewall | none active | on: SSH from your addresses, and HTTPS |
| Guessing a login | nothing stops it | fail2ban blocks the address |
| SSH as `root` | allowed | off: you log in as `admin`, with a key |
| SSH extras (graphical and agent forwarding) | on | off |
| Dead SSH connections | can stay open for hours | closed after about 2 minutes |
| SSH settings and cron files | everyone on the server can read them | only root |
| Programs in shared memory (`/dev/shm`) | can be started | blocked |
| Crash dumps | can put passwords from memory in a file | off |
| Drivers a server doesn't need (USB storage, rare protocols) | can be loaded | blocked |
| Packets with impossible addresses | not logged | logged |

Your server's score can differ. 100 isn't the goal: most of what is left costs more than it gives on a web server, such as separate partitions, password rules for people who log in with keys, and login banners.

### Logins and users

- **SSH keys:** your key is put on the server and tested, then password logins and root logins are turned off.
- **An admin user** for you, with sudo, so nobody works as root.
- **A separate app user** that runs your site with no password, no sudo and no SSH keys. A bad package can't take over the server.
- **A project user on a Pi**, with no sudo. The Pi's first user is locked once your admin user works.
- **No lockouts:** a new login or firewall rule is tested first, and undone if it fails.

### The website

- **Caddy or nginx:** `laravel-caddy` or `laravel-nginx`. A wrong choice is a one-line change: set the type and run setup, which tests the new web server while the old one keeps serving, then swaps them and keeps the old one's settings. See [nginx, and switching web servers](docs/REFERENCE.md#nginx-and-switching-web-servers).
- **PHP workers sized from the RAM:** setup replaces Ubuntu's 5 PHP workers with as many as the server's memory holds, and health tells you when visitors still waited. A quarter of the RAM goes to PHP, so a database and Redis keep theirs; `composer server workers NAME` measures what a worker really takes. See [PHP workers](docs/REFERENCE.md#php-workers).
- **A password in front of a staging site:** `composer server edit staging --basic-auth=user:password`, then setup. Only a hash goes to the server; webhooks can stay open. See [A password in front of a staging site](docs/REFERENCE.md#a-password-in-front-of-a-staging-site).
- **Ready for AI agents:** `composer server skill` writes a skill file that teaches Claude Code, Codex or Cursor how to check and debug your servers, at three levels (look, investigate, change), with the matching permission rules. See [For AI agents](docs/REFERENCE.md#for-ai-agents).
- **Software recipes:** `SERVER_KIT_1_SOFTWARE=ibm-i-odbc,docker` installs vendor software (signed repositories or checksum-pinned files, never `curl | sh`), and health checks it. Thirty ready examples, and your own. See [Software recipes](docs/REFERENCE.md#software-recipes).
- **HTTPS certificates:** requested, installed and renewed by themselves. The certificate's private key is made on your server and stays there. Behind a firewall, or on your own network, they come through Cloudflare's DNS instead, so no port needs to be open to the internet and browsers still show no warning. See [Certificates behind a firewall](docs/REFERENCE.md#certificates-behind-a-firewall).
- **Rights kept apart:** the app user owns your code, and the web server can write only the folders Laravel needs.
- **Only `index.php` runs,** so an uploaded `.php` file never does.
- **Database:** installed to answer only its own server, and your app is pointed at it.
- **A safe `.env`:** made on the first deploy with debugging off and a new app key, readable only by the users that need it.
- **Read-only access to your code:** a private repository gets its own deploy key.

### An easy firewall

You say one thing, who may SSH in:

```dotenv
SERVER_KIT_SSH_FROM=home=198.51.100.25,office=203.0.113.7
```

Everything else follows from the server's type: all incoming traffic is refused except SSH from your addresses and the ports your server needs (443 for a website, and 80 only if the URL says `example.com:80,443` to send visitors on to https; a Pi's web page on port 80, to your addresses only). `setup` offers to add the address you're on now.

### Kept safe afterwards

- **Security updates** install themselves every day, on a Pi its kernel and firmware too.
- **fail2ban** blocks addresses that keep failing to log in (never yours).
- **Phone alerts** when root or admin logs in, or a login fails.
- **Hardening:** small settings from the CIS list for Ubuntu that a web server can have without anyone noticing. See [Hardening](docs/REFERENCE.md#hardening).
- **Swap:** a file for when memory runs out for a moment, so Linux doesn't stop your database. See [Swap](docs/REFERENCE.md#swap).
- **Clock sync,** so logs and certificates are right.
- **Your list of servers** stays on your computer, never on them.

### Server statistics

For Laravel sites, `setup` keeps the web server's log for `composer server stats` and deletes it after 14 days. Daily visitor numbers, without addresses, are kept for trends.

## Everything health checks

<details>
<summary><b>Every security check</b> (<code>composer server health --security</code>)</summary>

| Checked | A problem is |
|---|---|
| Firewall | off, letting in something your config doesn't, or SSH open to everyone |
| SSH settings | password logins allowed, or root can log in |
| Listening | a program others can reach that your firewall settings don't mention, another program than expected on a web or SSH port, or a Docker port that goes around the firewall |
| Accounts | a second root, an empty password, or another login than server-kit's own, such as the `ubuntu` a cloud server comes with |
| AppArmor | off, or a running program that doesn't follow the rules it has |
| Package sources | software from a source that isn't signed, or that server-kit doesn't know; a list of sources others can change |
| Root programs | a program that runs as root for everyone and is from no package, or was changed |
| Permissions | password hashes or SSH keys others can read, login settings others can change, files anyone may change |
| Hardening | small settings from the CIS list for Ubuntu that are missing: SSH, network, kernel, crash dumps, unused kernel modules, cron files, shared memory |
| Admin user | logging in as root, or as the user that runs the app |
| App user (Laravel) | it can use sudo, can log in over SSH, or doesn't own the app |
| Backup key | only one key: lose it and you lose the server |
| fail2ban | not running, or not blocking repeated SSH failures |
| Login alerts | not installed, not as configured, or unable to reach your phone |
| Automatic updates | not installed, switched off, or not actually running |
| Waiting updates | security updates that the automatic run didn't install |
| Restart | updates waiting for one, for too long |
| Private files (websites) | `.env`, `.git`, a database or a backup that anyone can download |
| The `public` folder (Laravel) | a file in it that shouldn't be handed out |

</details>

<details>
<summary><b>Every service and app check</b></summary>

| Checked | A problem is |
|---|---|
| Services | one the server needs (SSH, Caddy or nginx, PHP, cron, your database) isn't running |
| Web server | Caddy or nginx stopped, wouldn't restart by itself, has a config that fails its test, can't get or renew a certificate, or the other web server is running beside it |
| Software | a recipe's package is missing, its pinned file changed, its commands or files don't work, its service is down, or the vendor has a newer version |
| Domain and certificate | the domain points elsewhere, or the certificate is running out |
| Website | it doesn't answer |
| Sitemap and links | no nightly job that keeps the sitemap up to date; no sitemap, or wrong or private addresses in it; search engines shut out, or broken links on your own pages |
| Reporting a problem | no `security.txt` that says where people can report a security problem, or the page it names is gone; shows where reports go every time |
| Laravel settings | debugging on, no app key, insecure session cookies, `.env` readable by all |
| PHP workers | PHP ran out of workers so visitors waited, more workers than the RAM holds, requests cut off for taking too long, crashed workers |
| Preflight | keys defined twice in `.env`, placeholder or guessable passwords, mail going to the log, test-mode payment keys on a live site, migrations not run, queue workers on old code, no `public/storage` link |
| Laravel running | no scheduler, too few queue workers, jobs that wait in a queue that no worker serves, Valkey stopped, full or open to others, folders the app can't write |
| Versions | PHP, its extensions, Composer, Node or Python missing or too old |
| Latest code | the server is behind your git branch |
| Python programs | a program stopped or keeps restarting, a timer off or its last run failed |
| Python settings | a value blank on the server that is filled in on your computer |
| Backups | none (a Laravel server), or the newest is over 26 hours old or empty; no offsite copy of them; a restore never tested in 30 days (a warning), or the last one failed |
| Jobs (if you set them) | a job failed or is late |

</details>

<details>
<summary><b>Every check of the machine itself</b></summary>

| Checked | A problem is |
|---|---|
| Operating system | one server-kit doesn't support |
| Disk, memory, load | nearly full or overloaded |
| Swap | none on a server with under 4 GB of memory, gone after a reboot, readable by others, nearly full, or the server is short of memory |
| Clock | not synced |
| Raspberry Pi | too hot, not enough power, SD card errors |

</details>

A check that doesn't apply to a server is left out.

## Your own servers, without the hosting bill

Professional hosting services charge for every Laravel and Python project you give them. A low-cost cloud server, or a Raspberry Pi on your own network, costs far less, but then the work is yours. server-kit does that work:

- **Host where you like.** Laravel on a low-cost droplet; Python on a Raspberry Pi inside your network.
- **See every server at once.** One command shows the health of all of them.
- **Deploy with one command.** The same way every time, to any of them.

server-kit is free and open source. You pay only for your servers.

## Read the real world with a Raspberry Pi

A Python project on a Pi can collect data through the GPIO header built into the board: temperature, gas, humidity, switches, whatever you wire to it. Put one line in `.env`:

```dotenv
SERVER_KIT_2_APT_INSTALL=GPIO
```

Setup installs the Python libraries for the pins, I2C, SPI and serial, and switches I2C and SPI on. Deploy keeps your programs running, and `health` watches them and the Pi itself. Readings can stay on your network, on a web page only your addresses can open, or be sent on to your website.

## See it

The same made-up servers: a shop, a blog, a test copy and two Raspberry Pis.

**What do I have?** (`composer server list`, instant)

```
Server      Domain            Address             Tags             Ports      Type            Path
shop        shop.example.com  admin@203.0.113.10  web, production  22 80 443  laravel-caddy   /var/www/shop
blog        blog.example.com  admin@203.0.113.11  web              22 80 443  laravel-caddy   /var/www/blog
staging     test.example.com  admin@203.0.113.12  test             22 80 443  laravel-caddy   /var/www/shop
greenhouse  no domain         admin@192.168.1.50  sensors          22 80      pi-python-http  /srv/apps/greenhouse
workshop    no domain         admin@192.168.1.51  sensors          22 80      pi-python-http  /srv/apps/workshop
```

**What's wrong, and how do I fix it?** (`composer server health --server=staging`, shortened)

```
✗ Unhealthy Server "staging" test.example.com · 27 ok · 2 warnings · 2 failed
  system
            ✓ alias           staging
  ...
            ✓ type            laravel-caddy
  access
            ✗ firewall        SSH (22/tcp) is open to everyone
              → Fix           composer server setup --server=staging --no-upgrade  (allow SSH only from your addresses)
              → Excuse        composer server excuse --server=staging --check=firewall
  ...
  app
            ✗ app-env         APP_DEBUG is on: error pages show secrets
              → Fix           composer server env --server=staging  (in the editor set APP_DEBUG=false; the config cache is rebuilt after a change)
              → Excuse        composer server excuse --server=staging --check=app-env
            ! deployed        a1b2c3d, 3 commits behind main
              → Fix           composer server deploy staging
              → Excuse        composer server excuse --server=staging --check=deployed
  ...

✗ 27 checks passed, 2 failures, 2 warnings in 9.8s on Dec 26, 2026  → Follow the advice above  (--status=warn,fail shows only these)
```

## Features

### Visitor stats, without giving your visitors away

```bash
composer server stats shop
```

Visitors, pages, referrers and missing pages, live in your terminal.

```bash
composer server stats shop --html
```

The same as a report in your browser. Add `--days=7` for the last week.

```bash
composer server stats shop --trend
```

Visitors week by week, kept for good (`--by=month` for months).

The numbers come from your site's own log on your server. Nothing is added to your pages, nothing is sent to another company, addresses are hidden in reports, and the log is deleted after 14 days.

### And the rest

| Feature | Command | What it does |
|---|---|---|
| Set up | `setup` | turns a new server or Pi into a locked-down one that's ready for your project |
| Deploy | `deploy`, `branch` | puts your project on a server from git or a folder; builds the front end on your computer |
| Queues and cache | `redis` | asks what handles them, the database or Valkey, installs it and switches the app |
| Sitemap | `sitemap` | adds a sitemap for search engines that is made every night, and makes it now |
| security.txt | `security-txt` | tells people where to report a security problem; your contact form is checked, `--test` asks whether a message arrives, and every deploy renews the file |
| Link checker | `links` | visits every page of your site and reports what's broken |
| Attack attempts | `probes`, `stats --trend` | who tries `/.env`, `/.git` and the like on your site, and new addresses for you to judge; `health` fails if one is ever served |
| What's on it | `list`, `info` | your servers, and each one's site, code version, services and firewall |
| Settings | `env`, `cache` | edit a server's `.env` safely, and make the app use it |
| AI agents | `skill` | a skill file for Claude Code, Codex and Cursor: what they may run on your servers, at three levels |
| Rollback | `rollback` | puts a server back at its previous deploy (and does it by itself when a deploy makes the site fail); migrations are listed, never undone |
| Remote work | `ssh`, `run` | a shell in the app's folder, or one command on many servers at once |
| Phone alerts | `alerts` | a message when someone logs in or fails to |
| Keys | `key`, `access` | add a backup key, and test that every key still works |
| Web servers | `edit --type`, `setup` | Caddy or nginx, and switching between them: the new one is tested while the old keeps serving, and the old one's settings are kept |
| Software recipes | `edit --software`, `setup` | vendor software such as the IBM i ODBC driver, Docker or Chrome, installed safely and health-checked (thirty ready examples) |
| Several apps | | more than one Laravel app on one server |
| [Several projects](#where-to-install-it) | `health --list` | one separate project that sees and maintains the servers of all your projects |
| Your own rules | `config` | change a standard, or add your own health check |

## Install

In a Laravel project's folder:

```bash
composer require --dev paulbonnette/server-kit
```

That takes the newest version from [Packagist](https://packagist.org/packages/paulbonnette/server-kit), and `composer update` then brings fixes but no renamed or removed commands: see the [changelog](CHANGELOG.md).

Allow the plugin when Composer asks: it adds `composer server`. You need `ssh` where you run it (on the host, not inside Sail).

### Where to install it

Any Laravel project will do. There are two ways, and you can use both:

| | Good for |
|---|---|
| **In the project you deploy** | one project: its servers are listed in its own `.env` |
| **In a separate project**, called `ops` for example | all your projects: see and maintain every server from one place |

For the second way, make an empty Laravel project, install server-kit in it, and name your projects in its `.env`:

```dotenv
SERVER_KIT_PROJECTS=~/shop,~/blog,~/greenhouse
```

Each server stays listed in its own project's `.env`, so nothing is written twice. `composer server health --list` in `ops` then shows them all. To set up or deploy a Laravel project, `ops` gives you the line to run in that project's folder. More in [One folder that sees every project](docs/REFERENCE.md#one-folder-that-sees-every-project).

## A new server, start to finish

Make a cloud server with **Ubuntu 26.04 or later** that root logs in to with your SSH key, then:

```bash
composer server add
```

```bash
composer server setup shop
```

```bash
composer server deploy shop
composer server deploy shop --commit-and-push   # first see your uncommitted changes, then commit and push them
```

```bash
composer server health
```

`add` asks for the address, a name and a type. `setup` asks before each part and is safe to run again. Point your domain at the server and the HTTPS certificate arrives by itself.

**A Raspberry Pi** is the same three steps, with type `pi-python` (or `pi-python-http` for a web page). It needs Debian 13 (trixie), 64-bit: the current 64-bit Raspberry Pi OS. See [Raspberry Pi](docs/REFERENCE.md#raspberry-pi-pi-python).

**A server on a private network** (its domain points at a 192.168.x address) is asked once how its certificate comes: Cloudflare DNS (it renews itself), manual DNS (`composer server certificate NAME`, every ~60 days) or skip. The answer is kept in `.env`.

**Final checks end every deploy:** the web server, PHP-FPM and the database are running and the app can log in, the site answers, the https certificate is valid (and how long it lasts), the forwarding port works, and the domain has a DNS record. A Pi's deploy ends with its programs, timers, clock and web page. A failing line says the command that fixes it.

**A broken database login is repaired.** When the app's database is on the server and its `.env` login fails, deploy starts the database if it stopped and resets that user, password and rights to what `.env` says, before the migrations run. A site served as plain http that answers with a redirect to https gets the likely causes named at the end of deploy.

**Broken code doesn't get deployed.** Before `deploy` touches a Laravel server, [PHPStan](https://phpstan.org), [Pint](https://laravel.com/docs/pint) and your tests must pass on a clean copy of exactly what is about to go there. One failure and nothing is deployed. To hear about it earlier, before the code reaches GitHub:

```bash
composer server hooks install
```

A project that lacks PHPStan or Pint gets them added on your computer, never on a server. A Sail project can run its tests in its own containers, and a large one can require that CI passed. See [Checks before a push or deploy](docs/REFERENCE.md#checks-before-a-push-or-deploy).

## Every day

What a command can do: `composer server COMMAND -h`. All commands: `composer server`.

```bash
composer server health --list
```

| Command | What it does |
|---|---|
| `health` | checks everything; `--list`, `--status=warn,fail` (only these results), `--not-status=ok` (all but these), `--security`, `--group=system` (one group, by the name it shows); shows the command that fixes each problem; exits 1 on a failure, so cron or CI can run it |
| `excuse` | say why a check may fail on a server: it no longer counts, and `health` keeps showing the reason; `--remove` takes it out |
| `list`, `info` | your servers; what's on each one |
| `deploy`, `branch` | put the project on a server; choose its branch |
| `env`, `cache` | edit a server's `.env` (Laravel or Python); rebuild Laravel's config cache |
| `ssh`, `run` | a shell on a server; one command on several at once |
| `redis` | queues, cache and sessions in Valkey instead of the database |
| `stats`, `links`, `sitemap` | visitors; does every link work; a sitemap that stays up to date |
| `probes` | attack attempts; judge new addresses |
| `security-txt` | says on your site where people can report a security problem |
| `backups` | set up nightly backups, keep a copy offsite, test a restore |
| `vault` | what a backup vault holds; let a source in or lock it out; restore-check it |
| `add`, `edit`, `rename`, `user`, `setup` | add, change or rename a server and prepare it; `user --disable=ubuntu` turns off a login you don't use |
| `key`, `access`, `alerts` | backup keys; test that you can log in; phone alerts |
| `config`, `selftest` | change a standard; test server-kit on a brand-new server |
| `version` | which server-kit is installed here (`composer server --version` shows Composer's own) |

Each is `composer server <command>`. Name a server, a tag, a list (`shop,blog`) or `all`.

## Backups

```bash
composer server backups
```

[spatie/laravel-backup](https://github.com/spatie/laravel-backup) is the only way server-kit makes and checks backups. `composer server backups` installs it (asking first), schedules a nightly backup of the database **and the files** (uploads, `.env`, source; not `vendor` or `node_modules`), puts it on the server and makes the first one. If you have a backup job of your own, set spatie up beside it and delete yours when you have seen a restore work. A Python server keeps nothing worth backing up, so it has no backup checks.

Three layers, and `health` wants all three:

| Layer | What it proves | `health` |
|---|---|---|
| **Backup on the server** | you have thought about backups; covers a bad migration or a deleted row | fails when missing, empty, or over 26 hours old |
| **Offsite copy** | losing the server doesn't lose the backups | fails until set up; the newest copy must be under 26 hours old |
| **Restore test** | the backup can actually be restored | warns when never run or over 30 days old; fails when the last one failed |

```bash
composer server backups --offsite       # SFTP, S3 or DigitalOcean Spaces
composer server backups --test-restore  # restore the newest copy into a throwaway place and check it
```

The offsite copy is spatie's own: its destination gets a second disk, `backup-sftp` or `backup-s3` (Spaces, Amazon S3, B2 and others, with an endpoint), which reads its login from the **server's `.env`**, never from your project:

```dotenv
BACKUP_OFFSITE=s3                         # or sftp; empty = no offsite copy
BACKUP_S3_ENDPOINT=https://nyc3.digitaloceanspaces.com   # empty for Amazon S3
BACKUP_S3_REGION=nyc3
BACKUP_S3_BUCKET=my-backups
BACKUP_S3_KEY=...
BACKUP_S3_SECRET=...
# sftp: BACKUP_SFTP_HOST, _USERNAME, _PORT, _ROOT, _PRIVATE_KEY (a key server-kit makes on the server), _HOST_FINGERPRINT
```

`composer server backups --offsite` asks where, shows and asks before it changes your project (the Flysystem package, the two disks in `config/filesystems.php`, the offsite disk in `config/backup.php`, the names in `.env.example`), deploys, puts the values in the server's `.env`, and checks that a copy arrived. spatie's own cleanup keeps the offsite folder tidy too. If your host's own backups are the copy, say so with `'offsite' => 'host'` in `config/server-kit.php`: health then warns instead of failing.

A server that can write to your offsite storage can usually delete from it too. Prefer storage with snapshots, or a login that may only add files.

The restore test fetches the newest copy from offsite (or from the server when there is none) and checks it: the zip must be whole and hold the database dump and `.env` (without `APP_KEY` its encrypted data can't be read), and a SQLite dump is loaded into a throwaway database (other databases: the dump is read for its tables). Nothing of yours is touched. How often it must be run is `SERVER_KIT_RESTORE_TEST_DAYS` in `.env` (30 if left out; 0 = never ask).

## A backup vault

A dedicated server whose only job is to keep your backups. Make it with `SERVER_KIT_n_TYPE=sftp-backup` and `composer server setup`, then name it in each server that pushes to it:

```dotenv
SERVER_KIT_1_ALIAS=vault
SERVER_KIT_1_TYPE=sftp-backup
SERVER_KIT_1_HOST=198.51.100.7

SERVER_KIT_2_ALIAS=website
SERVER_KIT_2_BACKUP_TO=vault
```

- **Add only.** Each source gets its own key, in its own folder, on SFTP port 2222: it can add files, but not list, read, delete, rename or link. A hacked source can't delete its backups, or anyone else's.
- **Firewall.** Port 2222 is open only to the servers that name the vault in `BACKUP_TO`. SSH (port 22) stays open to your own computers only (`SERVER_KIT_SSH_FROM`), so only your ops project manages it.
- **Sealed.** Every minute each upload is checked (a whole zip), moved to a store the sources can't reach, and removed from the upload folder.
- **Rotation.** The newest backup of each of the last 7 days, 4 weeks, 12 months and 5 years is kept; the rest are removed, and never the newest. Change it with `'vault' => ['retention' => [...], 'quota_mb' => 5000]` in `config/server-kit.php`.
- **Restore check.** Each source's newest backup is opened every `SERVER_KIT_RESTORE_TEST_DAYS` days (30): the zip, the database dump and `.env`, and a SQLite dump is loaded into a throwaway database (MySQL and PostgreSQL dumps are read for now). A dump is a source's own SQL, so it can't reach outside its database.
- **A phone message** (ntfy, the same topic as your login alerts) when a source has sent nothing for 26 hours, and when it is back.
- **Health.** `composer server health --server=vault` shows each source: newest backup, how many are kept, the last restore check, quota.

```bash
composer server vault --server=vault                                   # what it holds
composer server vault --server=vault --add=website --key=website.pub   # let a source in
composer server vault --server=vault --remove=website                  # lock it out (its backups stay)
composer server vault --server=vault --restore=website                 # restore-check now
```

**Another platform.** Put the vault on another hosting platform than the servers it protects, or one outage or one lost account takes both. `health` checks it: it reads who made the server from its firmware (DigitalOcean, Hetzner, AWS, Google, Azure, Vultr and a few more; nothing is looked up elsewhere), or you say it with `SERVER_KIT_n_PROVIDER=hetzner` in .env, which you need for a host it can't tell. A vault on the same platform as a source fails the `platform` check, and `composer server vault --add` refuses it. Another account on the same platform doesn't count: one outage still takes both.

## Your servers live in `.env`

```dotenv
SERVER_KIT_SSH_FROM=198.51.100.25         # who may SSH in

SERVER_KIT_1_ALIAS=shop
SERVER_KIT_1_TYPE=laravel-caddy
SERVER_KIT_1_HOST=203.0.113.10
SERVER_KIT_1_USER=admin
SERVER_KIT_1_SOURCE=git@github.com:you/shop.git
SERVER_KIT_1_URL=https://shop.example.com
SERVER_KIT_1_TAGS=web,production
SERVER_KIT_1_SOFTWARE=ibm-i-odbc,docker   # optional: software recipes, installed by setup and checked by health
```

For nginx, use `SERVER_KIT_1_TYPE=laravel-nginx` with `SERVER_KIT_1_DNS=cloudflare` and `SERVER_KIT_1_DNS_TOKEN=...` (nginx serves HTTPS only, with certificates through DNS). Changing the type of a running server and running `composer server setup shop` swaps its web server.

Keep `.env` out of git. **Several projects?** One separate project can [see all their servers](#where-to-install-it).


## If you are locked out

- **Another key.** Add a backup key before you need one: `composer server key --server=NAME --add=~/.ssh/backup_ed25519.pub`, and keep its private half somewhere that is not this computer. `composer server access --server=NAME` checks that your way in still works; run it now and then.
- **A cloud server.** Use your provider's web console. On DigitalOcean that's the **Recovery Console**: it doesn't go through SSH or the firewall (the Droplet Console does, so the firewall can block it). It needs a password: set root's first with the droplet's *Reset root password*.
- **A Raspberry Pi.** Put the SD card in another computer and add your key to the admin user's `~/.ssh/authorized_keys`. A keyboard and screen can't log in: setup locks the first user's password and the admin user has none.
- **Your address changed** (SSH is allowed only from `SERVER_KIT_SSH_FROM`). From the console: `sudo ufw allow from <new IP> to any port 22 proto tcp`, then put the new address in `SERVER_KIT_SSH_FROM` in `.env`.

## More

- [Reference](docs/REFERENCE.md): every `.env` setting, the Raspberry Pi, several apps on one server, nginx and switching web servers, software recipes, types and config, what health checks, safety.
- [Changelog](CHANGELOG.md): what changed in each version, and what to do about it.
- [Testing](TESTING.md): the unit tests and the selftest on a real server.

Planned: a central project that checks every server on a schedule.

## License

[MIT](LICENSE) © 2026 Paul Bonnette
