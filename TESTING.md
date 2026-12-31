# Testing server-kit

Two kinds of tests:

- **Unit tests** (`composer test`): every command and script, on this computer, without a server. `tests/parallel.sh` runs them many at a time. GitHub runs them on PHP 8.3 to 8.6 when asked, before a release: `gh workflow run tests`.
- **The selftest** (`composer server selftest`): server-kit, start to finish, on a real brand-new server. Run it before a release, and after any change to setup or deploy.

## Before a push

Once on each computer where you work on server-kit itself:

```bash
composer hooks
```

From then on `git push` first makes sure that no `.env` or copy of it is in the commits on their way out, and that PHPStan (likely bugs, level 5), Pint (formatting) and the unit tests pass on a clean copy of the pushed commit. By hand, before you commit: `composer check` does the same on a clean copy of what is in the folder now (all that git doesn't ignore). To format the code: `composer format`.

**Nothing is tested twice, and nothing goes out untested.** Code that passed is remembered by git's fingerprint of all its files, with the package versions and PHP's (`tests/clean.sh`). So after `composer check`, `git add -A` and `git commit`, the push goes through at once. If anything differs, even one character, the push tests it first. `git push --no-verify` skips it once.

## The selftest

Run it from **any** project with server-kit installed. It doesn't deploy your project: it deploys [server-kit-testapp](https://github.com/PaulBonnette/server-kit-testapp) (Laravel 13, Filament 5, a login, public and private uploads), so every run tests the same app.

### What you need

1. **A brand-new server.** A DigitalOcean droplet works well: **Ubuntu 26.04**, with this computer's SSH key (`~/.ssh/id_ed25519.pub`). Rebuild it before every run: the selftest stops, and changes nothing, on a server that isn't brand-new.
2. **A domain pointing at it.** An A record for a test domain (e.g. `test.example.com`) with the droplet's IP. The selftest stops, and changes nothing, if it points anywhere else.
3. **The server in your project's `.env`**, logging in as root, with its type:

   ```bash
   composer server add test --host=203.0.113.9 --user=root --type=laravel-caddy
   ```

   After a rebuild, it's already there: set the login back to root and forget the old host key.

   ```bash
   composer server edit test --user=root --forget-key
   ```

   It asks whether to change the other sites on that server too: say yes, and they can stay in your `.env`.

   Never tag it `production`, or call it `production` or `prod`: the selftest refuses those.
4. **On this computer:** `ssh`, `git`, `npm` (the test app's front end is built here) and, to remove the deploy key afterwards, `gh` logged in to GitHub.

5. **A fresh name each time you rebuild.** Let's Encrypt gives one name 5 certificates in 7 days, and every rebuild asks for a new one. A DNS record for `*.example.com` that points to the server lets every run use another name: `t1.example.com`, then `t2.example.com`.

### Run it

```bash
composer server selftest test --domain=test.example.com
```

It checks the server is new and the domain points at it, gets the test app, and asks you to type the server's name. From there it runs on its own (about half an hour, mostly uploads and apt), printing ✓ for each check and stopping at the first ✗ with the reason.

### What it checks

**1. Setup**
- health on the new server finds what a new server lacks
- `user`: the admin user with sudo; root can't log in
- `setup`: base, app, firewall, login alerts
- sshd: root login, passwords, keyboard-interactive and empty passwords all off
- `user --disable`: the cloud's own login (`ubuntu`) can't log in any more
- open ports, scanned from this computer: only SSH and the web ports (22, 80 and 443); **port 80 only redirects to https**
- health after setup, `health --list`
- `setup` again: nothing to change, no reboot, PHP's upload limits left alone

**2. Deploy**
- `deploy` of the test app to the domain, front end built here
- HTTPS answers 200 with a valid certificate; `http://` doesn't answer
- `/selfcheck`: PHP, running as `www-data`, writes the database, session, cache, log, both disks, Livewire's upload folder and compiled views (a file ownership mistake fails here)
- health after deploy; `deploy` again, health again
- what a test site doesn't need (backups, a sitemap, a `security.txt`, real email) is excused, so health must say `excused` there: the check still finds it missing

**3. The app**
- a login made on the server; the Filament panel asks for it
- a wrong password is refused, the right one logs in
- the scheduler: a task that runs every minute really ran; a job in each of two queues is done by the worker, all as the app's own user
- a job in a queue that no worker serves: health (`queue-wait`) finds it
- uploads of 100 KB, 10 MB and 60 MB to the public and private disks, each fetched back and compared byte for byte
- a 70 MB upload is refused (422 or 413), not an error
- logged out: public files open, private ones go to the login
- `deploy` again: every upload is still there, and a new one works
- reboot: everything comes back by itself, the scheduler and the queues too, uploads still there, a new one works, health
- deleting a document deletes both its files from the server

**4. Every other command**
- `list --ping`: the server, its type and domain, and it answers
- `info`: type, domain, operating system
- `run`: a command's output, and a failing command's exit code
- `path` and `branch`: shown as set
- `edit`: tags saved to `.env`, then cleared
- `key --add`: a throwaway backup key logs in with sudo; `access --key`: every key gets in; the key is removed again and yours still works
- `links`: every link on the test app's pages works
- `alerts --test`: a message on your phone (skipped without an ntfy topic)
- `stats --trend`: the daily visitor summaries are in place
- `ssh` isn't run (it opens a shell): try `composer server ssh test` yourself

**5. Security**
- a `.php` file uploaded to public storage is served as a file, **never run**
- the site never serves `.env`, `.git`, composer files, `artisan`, logs, the database or private storage
- the logs since the selftest started: no errors in Laravel's log, Caddy's or nginx's, or PHP-FPM's, and no "permission denied"
- the app's files: nothing owned by root, nothing writable by everyone, `.env` unreadable by others, storage group `www-data` with setgid folders and group-writable files, no PHP in `public/` except `index.php`, `public/storage` linking to `storage/app/public`
- `health --security`: no failures

**6. Databases: more sites on the same server**

The first site has SQLite. Two more copies of the test app go on the same server and domain: one on port 4430 with **MySQL**, one on 4431 with **PostgreSQL**. They are deployed from a folder on this computer, so that each has a name of its own. The PostgreSQL site has its queues, cache and sessions in **Valkey** from its first setup on; the MySQL site is switched to Valkey with `redis --use=valkey` and back, and its jobs run each time. A job that waits in Valkey is still there after the reboot.

- `setup` and `deploy` of each, with a certificate that is valid on its port
- a login and an upload on each; the database server itself is asked whether they are in it, and not in SQLite
- the scheduler and both queues run on each site, with a worker of its own
- `deploy` again: they are still there
- the sites stay apart: each refuses the logins of the others, and all keep working when another one is deployed
- one site's worker is stopped: health says so for that site, not for the others
- open ports from this computer: only the sites, never a database (3306, 33060, 5432)
- a reboot: every site, database, scheduler and worker comes back by itself; health of all three

**MariaDB isn't tested on a real server.** Ubuntu can't have it beside MySQL, so it would need a run of its own.

### When it passes

Your `.env` logs in to the server as admin, your `known_hosts` has its new host key, and the deploy key is gone from the test app's repository. The server stays set up with the three sites; rebuild it before the next run.

### When it fails

It says which check failed and why. Fix server-kit, then either:

- **carry on from after setup** on the same server (when the fix isn't in `user` or `setup`):

  ```bash
  composer server selftest test --resume
  ```

- or **start again**: rebuild the droplet, `composer server edit test --user=root --forget-key`, and run it again.

To test changes before pushing them, point your project at your local server-kit checkout:

```bash
composer config repositories.server-kit path ../server-kit && composer update paulbonnette/server-kit
```

### Each type

Run it once per type, on a freshly rebuilt server each time (`composer server edit test --type=...`):

| Type | Supported | Open ports | Certificates |
|---|---|---|---|
| `laravel-caddy` | yes | 22, 80 (redirect only), 443 | Caddy, by itself |
| `laravel-nginx` | not yet (the selftest refuses it) | 22, 443 | Let's Encrypt, DNS challenge |

### By hand, in a browser (optional)

The selftest logs in and uploads over plain HTTP. To see the panel itself after it passes: make yourself a login, then open `https://test.example.com/admin` and add a document with a file in each field.

```bash
composer server run test -- "cd /var/www/server-kit-testapp && printf %s 'choose-a-password' | sudo -u deploy php artisan testapp:user you@example.com"
```

## The checks before a push or deploy

`vendor/bin/phpunit --testsuite Real` makes a new Laravel app with server-kit in it and tries real PHPStan, Pint, tests and `git push` into a local repository, then a refused deploy. It needs the network and takes a few minutes; CI runs it.

To try a Sail project by hand, give it the two files under [Its own commands](docs/REFERENCE.md#its-own-commands) and deploy it with Docker running. To see a refusal, break a test, commit, push and deploy: the server must be left as it was. The selftest itself switches these checks off.

## Certificates through the DNS provider

Not covered by the selftest: it needs a real domain on Cloudflare and an API token. By hand, on a droplet: put `SERVER_KIT_n_DNS=cloudflare` and `SERVER_KIT_n_DNS_TOKEN` in `.env`, deploy, then check that the site opens with no warning, that `health` passes `caddy` and `dns-token`, that port 80 is closed, and that a wrong token is refused with a clear message. Then `composer server edit NAME --dns=-`, deploy, and Caddy is back on port 443 certificates.

## Backups: offsite copy and restore test

On a real Laravel server (a droplet is enough; the offsite storage can be a Spaces bucket or any SFTP login):

1. `composer server backups`: installs spatie in the project, schedules the full backup, makes the first one.
2. `composer server backups --offsite`: answer the prompts (SFTP: give it the public key). It changes the project (asking), deploys, puts `BACKUP_*` in the server's `.env` and checks that a copy arrived.
3. `composer server health`: `backups` and `offsite` pass; `restore-test` warns until the next step.
4. `composer server backups --test-restore`: it fetches from offsite and says what it restored; `health` then passes.
5. Break it: change `BACKUP_S3_SECRET` with `composer server env`, then `health` must fail `offsite` and name the fix; `composer server backups --offsite` puts it right.

The unit tests cover the checks, the generated shell and PHP (linted), the config patches and the restore check on real zips; the Flysystem disks themselves are only exercised on a server.

## A backup vault

Two droplets (the vault, and a source), your computer's address in `SERVER_KIT_SSH_FROM`:

1. `.env`: the vault as `SERVER_KIT_n_TYPE=sftp-backup`, and `SERVER_KIT_m_BACKUP_TO=vault` on the source.
2. `composer server setup --server=vault`: installs the script, four timers, SFTP on 2222, the firewall. `composer server health --server=vault` then says "no source is let in yet" (a warning).
3. On the source, make a key (`sudo -u deploy ssh-keygen -t ed25519 -f ~/.ssh/backup_ed25519`), fetch its `.pub`, then `composer server vault --server=vault --add=SOURCE --key=FILE.pub`.
4. On the source, from the app's folder, with `BACKUP_SFTP_*` pointing at the vault port 2222, folder `/`: `php artisan backup:run`. (`composer server backups --offsite` will do this for you in the next phase.)
5. After a minute `composer server vault --server=vault` shows the backup; `--restore=SOURCE` checks it; `health` passes.
6. Try to break in: from the source, `sftp -P 2222 bk-SOURCE@vault` then `ls` (nothing), `rm`, `rename`: all refused. From anywhere else, port 2222 doesn't answer.

The unit tests run the vault script on temporary folders (ingest, rotation, status, alerts, restore, the hostile dump) and check the generated sshd settings, units and setup script (`bash -n`); sshd, systemd, the chroot and the firewall are only exercised on a real server.

## Software recipes

The unit tests check every example recipe (`tests/Unit/SoftwareTest.php`): it is valid, its script passes `bash -n`, and a recipe with an unsigned repository, a missing checksum or shell characters is refused.

The scripts were also run, as root, in a fresh Ubuntu 26.04 container (`sk-fresh-ubuntu`): ibm-i-odbc (twice, the second changes nothing), ffmpeg, rclone, wkhtmltopdf, tailscale, docker, postgresql-client, google-chrome and mosquitto installed; the `software` health command read ibm-i-odbc, rclone, tailscale and ffmpeg correctly. Not run for real: the other recipes, and anything with systemd services (a container has none).

By hand on a droplet:

1. `SERVER_KIT_n_SOFTWARE=ibm-i-odbc,tailscale` in `.env`, then `composer server setup NAME`. Every recipe says `step=NAME installed`. Run it again: nothing is downloaded again.
2. `composer server health NAME`: the `software` line is Pass. Set `SERVER_KIT_n_IBMI_HOST` to an address that doesn't answer: Fail, saying so.
3. A pinned file with the wrong `sha256` in `config/server-kit.php`: setup stops with "the file downloaded is not the one pinned" and installs nothing.
4. Addresses in the recipes were checked in December 2026. Check again before relying on a recipe: **the `redis` recipe doesn't install**: Redis withdrew its signing key on December 16, 2026 after a break-in, and the recipe still names the old one, so setup stops with an error, MySQL's `mysql-8.4-lts` suite and Datadog's key are as the vendors document them but were not installed here.

## nginx and the web server switch

The unit tests (`tests/Unit/NginxTest.php`) check the scripts (`bash -n`), that the token is written once and only to a root-only file, that the other web server is never touched without the switch, that it is removed only after `nginx -t` passed, and the health check.

The scripts were run in a fresh Ubuntu 26.04 container with real nginx, Caddy and PHP-FPM, and a stand-in `systemctl` and `certbot` (the container has no systemd, and certbot can't reach Cloudflare): Caddy serving → setup without the switch refuses and says how to switch → with the switch, nginx is tested, Caddy is removed (settings kept, `deinstall ok config-files`) and nginx serves PHP over HTTPS on 443 only (`/x.php` 404, `/.env` 403, security headers, nothing on port 80) → the same back to Caddy, nginx's site file kept. That run found a real bug (a duplicate `server_tokens`) which left Caddy serving, as designed.

Not run for real: certbot against Cloudflare, certbot's renewal timer and deploy hook, nginx under systemd. By hand on a droplet with a Cloudflare zone:

1. `SERVER_KIT_n_TYPE=laravel-nginx`, `_DNS=cloudflare`, `_DNS_TOKEN=...`, then `composer server setup NAME`. The certificate is received, the site answers over HTTPS with no browser warning, and `ufw status` shows 443 only.
2. `sudo certbot renew --dry-run` succeeds; `systemctl list-timers certbot.timer` shows the next run. `composer server health NAME`: the `nginx` line is Pass.
3. Change the type back to `laravel-caddy` and run setup: it asks, swaps, and `/etc/nginx` is still there.

## Preflight check

`tests/Unit/PreflightTest.php` runs the check's real shell command (awk and all) on this computer against a temporary app folder, and checks that only key names are ever shown, never values. `migrate:status` output (`Ran` / `Pending`) was checked on a real Laravel app. Not run against a real server: the migration check as the app user (`runuser`), and queue worker start times (`/proc`).

## Rollback

`tests/Unit/RollbackTest.php` runs the real scripts against a real git repository on this computer (ssh stands in as a local shell): deploys are noted with their migrations, the target is the deploy before the current one, rolling back twice goes further back, changes made on the server stop it, a vanished commit is said so, and the command lists, refuses with migrations in the way (`--auto`), asks, and rolls back. Not run on a real server: the sudo steps (storage owners, PHP-FPM reload) and the automatic rollback after a failed deploy (a 5xx from the site). To try it by hand: deploy, then push a commit that breaks the site (a `throw` in `routes/web.php`), deploy again: it should say the site fails and go back by itself; `composer server rollback NAME --list` shows both.

## PHP-FPM pressure

`tests/Unit/PhpFpmTest.php` judges what the check reads. Its shell command was run in an Ubuntu container against a real running PHP-FPM (worker count, `pm.max_children` from the pool file, worker memory), with stand-ins for `systemctl` and `journalctl` that gave it a log of three "reached pm.max_children" lines and one timed-out request. Not run with real systemd and a real log: reading the journal as root. To see it on a droplet, run a load test (for example `ab -n 2000 -c 50 https://your-site/`) with the default of 5 workers, then `composer server health NAME`.

## PHP worker sizing

`tests/Unit/FpmWorkersTest.php` runs setup's real script on a pretend `/etc/php` and `/proc/meminfo`: the numbers for 256 MB to 64 GB, no change on a second run, a change after a resize, a fixed number, a pool that fails `php-fpm -t` put back, and switching it off. It was also run in an Ubuntu container against a real `php-fpm` (5 workers became 94 on 7.5 GB; a second run changed nothing; `php-fpm -t` passed). Not run: under systemd (the reload), and under real load. On a droplet: setup, then `grep ^pm /etc/php/*/fpm/pool.d/www.conf`, then a load test and `composer server health NAME`.

## The AI skill file

`tests/Unit/SkillTest.php` checks each level names only what it may run, the file is a valid skill with no addresses or keys, the permission rules never allow and deny the same command, and where it writes (and that it leaves an existing file alone). Not tested: an agent actually following it. Try it: `composer server skill --tier=observer`, then ask Claude Code in the project to fix a server (it should explain and hand you the command, not run it), and `--tier=debugger` to see it read a log with `run`.

## Basic auth

`tests/Unit/BasicAuthTest.php` checks the hash (bcrypt, the same every time, matches the password), that the password itself never reaches a script, the open paths, bad settings explained with their fix, the requests that carry the password (and the crawler sending it to the site's own host only), and the health check's three outcomes. The generated config was also run for real in an Ubuntu container, on real Caddy and real nginx: without the password 401, with it 200, a wrong one 401, `/up` and `/webhooks/x` 200 for anyone, a second run changing nothing, and taking the password out putting the site back open (nginx's password file removed). Not run: under systemd on a droplet, with a real certificate, or behind Cloudflare's proxy.

## Progress while the checks run

`tests/Unit/PreDeployChecksTest.php` runs a slow command (4 seconds, printing as it goes) and checks the progress reports: a tick about every second carrying the last line it printed, one report when it ends with its time, none for a command that fails, and that getting the code is announced. The real run was on a portfolio project through `server:check`, with its eight steps each ending with their time. Not seen: the one line that changes on a real terminal during a minutes-long test run (it is the same code path, with a carriage return).

## APT_INSTALL on every server type

`tests/Unit/AptInstallTest.php`: a Laravel server installs its packages after PHP (script checked with `bash -n`), a Pi still takes the GPIO group, odd names and the GPIO group on a Laravel server are refused with the fix, the `apt-packages` check names what is missing, `server:edit --apt-install` and `--basic-auth` write and clear their `.env` lines (the edit option for basic auth was missing until now), and software recipes on a Pi say when one is built for another machine. Not run: apt installs on a real Laravel server or a real Pi.

The skill file's deploy recommendation (and that nothing is forbidden) is checked in `tests/Unit/SkillTest.php`.

## Check timings, --skip-ci, missing extensions

`tests/Unit/PreDeployChecksTest.php`: the middle of five runs, per project; the first run says it has nothing to expect yet and the second says "usually"; `--skip-ci` lets a project that asks for CI deploy and says what was skipped. `tests/Unit/MissingExtensionTest.php` uses a real Composer project that needs an extension nobody has: the deploy script stops with the extension's name and `composer server setup NAME`, and the checks here say which extension this computer lacks. Not seen: the real server that failed on zip (it couldn't be reached from here, so why it lacked zip is not known; the standard list has always had zip).

`--skip-tests`: `tests/Unit/PreDeployChecksTest.php` has a project whose test command fails: a normal deploy stops, with the flag it deploys, the command never starts, and the skip is said. Not tried on a real Pest suite.

One line a step: on a real pseudo-terminal (`script`) the check printed `… command`, then rewrote it as `✓ command (4s)` or `✗ command` on the same line, with the seconds so far while it ran. The final screen had one line per step. Without a terminal (or with `-v`, whose output is on screen) the lines follow each other, so a step still takes two lines there.

Setup says up front that it asks a few questions first and changes nothing until they are answered, then prints "Starting now on NAME: base, app." (and what was left out). Checked on a pseudo-terminal with a stand-in ssh: blank answers = yes, "no" for the firewall left it out and said so.

Setup asks everything before it changes anything: login alerts (ntfy), base, app, web-server switch, firewall (SSH address, switch on, remove stray rules) and the reboot at the end. Then "Noted. Starting now". Checked on a pseudo-terminal with a stand-in ssh: the questions came in that order, answering them all led straight into the run with no question after "Noted". Not asked up front: the Pi first-login question, the sudo offer and "Continue?" before an admin user is created (they come first, because the rest logs in as that user).

Setup questions are option lists (notifications, base, application, firewall) with "Leave as is" only for what is already on the server (a read-only probe, no .env flag). Checked the first run on a pseudo-terminal with a stand-in ssh; the later-run list and mixed choices were not shown before this commit.

Failures never show an "ERROR" badge: every components->error() comes through src/Console/Components.php (bound in the service provider) and prints a red ✗ then the message. FailureLookTest checks it, and the full suite passed (486 tests). Messages that gave no way out now say what to run.

The SSH-address question is a list: keep what the server allows now (when that covers this computer), only this computer, or leave the firewall. Checked on a pseudo-terminal against a stand-in server that allows a /24 range which includes this computer.

Every setup list has "Leave as is" as 0. The SSH list: 1 is the existing networks (default; a warning when they leave this computer out), and "Add IP" is offered only when they do (then it is the default).

On a first install "Leave as is" is not offered (nothing to leave), and the other numbers stay where they are: the list starts at [1]. Checked on a pseudo-terminal with a stand-in server that has nothing installed.

A firewall that already matches the config (and allows this computer) is not asked about: "✓ Firewall unchanged: SSH from …". The reboot question is a 0/1 list right after the base answer. The .env line is said only when .env really changed. Checked on a pseudo-terminal with a stand-in server.

Deploy with commits or changes not on origin shows a 0/1/2 menu (show, push and deploy, deploy without). The yes/no questions in deploy are 0 No / 1 Yes lists. Checked by tests (DeployTest) and not yet on a real terminal.

The push inside deploy --commit-and-push (or menu option 1) announces itself ("pushing to origin/main: the pre-push check runs first…"), shows the hook output as it comes (on a terminal the same live line the check shows), says how long it usually takes from the last push, and ends with "✓ pushed (5s)". Checked on a pseudo-terminal with a slow pre-push hook.

The deploy menu: 1 commits and pushes (visibly) and then shows the menu again with [2] Deploy and [3] Deploy without the tests; with nothing to push there is no menu. Covered by DeployTest.

The site port is at the end of SERVER_KIT_n_URL (shop.example.com:4430), nothing on SOURCE. Tests: SourceTest (url port read, refused when out of range or http on a non-80 port or on a server with no web page, Caddy block and firewall for each port, a Pi page port, one repository twice for two branches). Not tried on a real server: a certificate for a port other than 443.

Deploy on another branch than the server deploys: a 0/1/2 menu (stop, switch, make this branch the servers). Covered by DeployTest, including git refusing to switch with unsaved changes.

Deploy's database step is tested with stand-ins for psql, pg_isready, sudo and runuser (DatabaseCheckTest). The selftest runs it on a real MySQL and PostgreSQL. Not tried there: the reset of a user, the PostgreSQL 15 public-schema grant, a stopped service.

## How is the site reached? (private network)

`tests/Unit/ReachQuestionTest.php` answers setup's first question (default 2 for a private address, 1 for a public one; a wrong-shaped token is refused; the token is written to `.env` and never printed). `ReachProblemTest.php` covers the early check, `DeployWarnTest.php` that its warning comes last, `ReachTest.php` the steps and the default. Not run against a real Cloudflare zone.

## Final checks

`tests/Unit/FinalChecksTest.php` runs the services script with stand-ins for `sudo`, `systemctl`, `psql` and `mysql` (stopped service, refused login, database elsewhere, missing SQLite file) and judges the certificate, forwarding port and DNS results. The Pi script is run against a manifest of its own with a stand-in `systemctl`. The TLS connection itself and the scripts were not run against a real server or Pi.

## Certificate question and manual DNS

`ReachQuestionTest.php` answers the question (none, Cloudflare with a token, manual; a public domain is not asked; an answer is not asked twice). `ManualCertificateTest.php` checks the scripts are valid bash, runs the certbot hook (tells which TXT record, waits, goes on), and checks the Caddy config for manual DNS. Not tested: certbot and Let's Encrypt on a real server, and the interactive `composer server certificate` flow.
