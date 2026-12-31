# server-kit reference

The details behind the [README](../README.md).

## Uploads in Laravel

**Uploads:** setup lets PHP take files up to 64 MB (`standards.php.upload_max_filesize`, `post_max_size`). Laravel's disks save uploads with their own modes, which the app user (scheduler, queue workers) can't write, so give the `local` and `public` disks in `config/filesystems.php`:

```php
'permissions' => [
    'file' => ['public' => 0660, 'private' => 0660],
    'dir' => ['public' => 0770, 'private' => 0770],
],
```

The web server reads public files through the group `www-data`. Without this, `health` fails on the folders uploads make.

## Visitors

```bash
composer server stats website              # visitors, pages, referrers, 404s, live in the terminal (q quits)
composer server stats website --html       # the same as a report in your browser (--days=7: the last week)
composer server stats website --trend      # visitors week by week, kept for good (--by=month)
```

From the site's own access log, read on the server with GoAccess: nothing goes to an outside service, and nothing is added to your pages. Addresses are hidden in reports, and the log itself is deleted after 14 days.

## Renaming a server

```bash
composer server rename --old=website --new=portfolio
```

Gives a Laravel server another alias, on the server and then in `.env`: its web server's site file (tested and reloaded, the site stays up), queue workers, the name in login alerts and the hostname. It shows this and asks first, with the real app folder, database and site. **Those stay as they are**: the app finds its database through `DB_DATABASE` in its own `.env` on the server, and its folder is named after the repository, so neither follows the alias. Your own scripts that use the old name are yours to change. If a step fails, the old name is put back and `.env` isn't changed.

- `composer server rename website portfolio` and `composer server edit website --alias=portfolio` do the same. A name you leave out is asked for.
- **Changed the alias in `.env` by hand?** `deploy` notices that the site has another name on the server and offers to finish the rename; the same command does it too.
- `--env-only` changes only `.env`, for a server that isn't set up yet or is gone.
- Python servers, backup servers, and servers that send their backups to one are refused: users, folders or backups there carry the name.

## Attack attempts

```bash
composer server probes website                      # who asked for what, then the new addresses, for you to judge
composer server probes website --evil=/api/config   # put one on the attack list (--harmless=/x: never show it again)
```

server-kit has a list of addresses attackers ask every site for (`/.env`, `/.git`, `/phpinfo.php`, `/telescope`...; anything below one counts too). `health` asks your site for each and fails if one is served, or was in the last day (**leaks**). `stats --trend` shows the attempts by week.

- **You decide what joins the list.** A missing address isn't an attack by itself, so `probes` shows the ones not on it, those asked by a known attacker first. Your answers go into `config/server-kit-probes.json` (`{"/api/config": "evil"}`): commit it.
- **A broken link is one your page really has.** Scanners claim to come from your pages, so `broken-links` reads the page and fails only when the link is there. A link made by a JavaScript file isn't seen; it turns up in `probes` instead.
- **One may stay broken.** `composer server links website --allow=/old-post`: `health` and `links` no longer report it (`--disallow` takes that back). Kept in `config/server-kit-links.json`: commit it.
- The daily counts use the list setup put on the server: after a change, `composer server setup website --no-upgrade`. Days already counted stay as they are. No visitor's address is kept or shown.
- Caddy only, like `stats`. On nginx, `leaked-secrets` still checks the list, and `broken-links` knows what the nightly sitemap job found.

## Servers in .env

```dotenv
SERVER_KIT_SSH_FROM=198.51.100.25         # who may SSH in: IPs or subnets, comma separated; a label helps you remember (home=203.0.113.7,lan=192.168.1.0/24)

SERVER_KIT_1_ALIAS=production             # lowercase; also names the database and its user
SERVER_KIT_1_TYPE=laravel-caddy
SERVER_KIT_1_HOST=203.0.113.9
SERVER_KIT_1_USER=admin                   # required: a server with an alias and a host but no user is refused, and the message gives the fix (composer server edit NAME --user=root)
SERVER_KIT_1_SOURCE=git@github.com:you/example.git   # where the code comes from; the app lives in /var/www/example
SERVER_KIT_1_URL=https://example.com
SERVER_KIT_1_TAGS=web,production          # production: selftest never touches it
SERVER_KIT_1_BRANCH=main                  # what deploy puts on it
SERVER_KIT_1_DATABASE=postgresql          # optional: postgresql, mysql, mariadb or sqlite (default: its type's)
SERVER_KIT_1_SECURITY_CONTACT=/contact    # optional: where people report a security problem (security.txt)
SERVER_KIT_1_QUEUE_WORKERS=2              # optional: queue workers setup runs (default 0)
SERVER_KIT_1_QUEUES=high,default,emails   # optional: every worker serves these, first one first (default: the default queue)
SERVER_KIT_1_REDIS=valkey                 # optional: Valkey for queues and cache instead of the database (see below); none = don't
SERVER_KIT_1_REDIS_FOR=queue,cache        # optional: what it handles: queue, cache, sessions (default: queue,cache)
```

`.env` also gets `SERVER_KIT_NTFY_TOPIC` for login alerts. Keep both out of git.

**A name server-kit doesn't have is refused.** Every command that uses servers first checks each `SERVER_KIT_` name in `.env`, before it connects to one, and stops when one is misspelled, there twice or not in capitals:

```
✗ .env has names that need fixing (edit the file, then run this again):
  SERVER_KIT_1_BRANHC (line 14) is not a server-kit name. Did you mean SERVER_KIT_1_BRANCH?
  SERVER_KIT_1_EXCUSE_SITEMPA (line 15): there is no check called sitempa. Did you mean SERVER_KIT_1_EXCUSE_SITEMAP?
```

It tells names and line numbers, never values. With `SERVER_KIT_PROJECTS` each listed project's `.env` is checked too, and a mistake in one of them stops the command for all, so no server goes missing unnoticed. The old setting `ROLE` was removed: delete that line (`SERVER_KIT_n_TYPE` says what the server is).

### One folder that sees every project

Each setting is written in one place. A project keeps its servers in its own `.env`, and a folder beside them reads those files as if their lines were its own:

```dotenv
SERVER_KIT_PROJECTS=~/shop,~/blog,~/greenhouse
```

A name without a path, such as `greenhouse`, is the folder beside this one. A listed folder needs nothing installed and needn't be a Laravel project. You pick from all the servers here. `deploy` and `setup` of another Laravel project's server don't run here: server-kit prints the line to run in that project's folder, where its code, its `.env`, its `config/server-kit.php` and its own copy of server-kit count. (If server-kit isn't installed there, or the folder isn't a Laravel project, they run here.) Every other command runs here, with this folder's `config/server-kit.php`. A change to a server (the login user, its branch, an address allowed to SSH) is written to the `.env` it came from. A setting for every server that a file doesn't have, such as `SERVER_KIT_SSH_FROM`, comes from this folder. Aliases must differ between files.

## Raspberry Pi (`pi-python`)

*New: tried on one Pi 3 so far. Use one you can reflash.*

A Pi needs **Debian GNU/Linux 13 (trixie), 64-bit (aarch64)**; anything else is refused. Flash the current **64-bit** Raspberry Pi OS with Raspberry Pi Imager, and set a user, your SSH key and the hostname there. On WSL, Imager run on Windows installs the *Windows* key, not the WSL one, so the Pi refuses WSL with `Permission denied (publickey)`: `setup` adds the WSL key through Windows `ssh.exe` (or the password, if the Pi takes one). Log in on the Pi itself once (keyboard and screen) so it finishes its first-boot setup. Then:

```
SERVER_KIT_2_ALIAS=sensors
SERVER_KIT_2_TYPE=pi-python
SERVER_KIT_2_HOST=pi.local
SERVER_KIT_2_USER=pi                       # the Imager user: setup replaces it with the admin user
SERVER_KIT_2_SOURCE=git@github.com:you/greenhouse.git   # or a folder on this computer: ~/greenhouse
SERVER_KIT_2_APT_INSTALL=GPIO              # extra apt packages, on a Laravel server too (ffmpeg,imagemagick). On a Pi: GPIO = pins, I2C, SPI, serial, and switches I2C and SPI on; or names like python3-smbus
```

`composer server setup sensors` treats the Pi's first login like root: it makes the admin user (key-only SSH), checks that it works, then locks the first user out (no password, no sudo, no SSH; the account stays). It also keeps the logs on the SD card but capped, sets up zram swap, and adds the Raspberry Pi archive to the automatic updates. Hardware: `SERVER_KIT_n_APT_INSTALL` lists the apt packages this project needs (setup installs them, and its virtualenv can use them). `GPIO` also switches on I2C and SPI, so it needs no other line. To switch on just one bus, or 1-Wire, use `SERVER_KIT_n_INTERFACES=i2c` (or `spi`, `1wire`, comma separated) with package names instead of `GPIO`.

`composer server setup sensors` gives the project its own user (the alias) and its folder: `/srv/apps/` plus the repository's name, so `git@github.com:you/greenhouse.git` lives in `/srv/apps/greenhouse`. (`/srv` is Linux's standard place for what a machine serves; `apps` is server-kit's own folder in it.) `composer server deploy sensors` then puts the code there, makes its virtualenv and `.env` (made from `.env.example` once, never overwritten), then installs its **systemd units**: the `.service` and `.timer` files in the project's `systemd/` folder, with their `User=`, `Group=` and folder put right for this server. A comment after a value in the project's `.env` (`PORT=80   # web page`) is fine: its services read a copy without them, made each time they start (systemd alone would take the comment as part of the value). A project without a `systemd/` folder gets one unit from `SERVER_KIT_n_COMMAND` (default `main.py`) and `SERVER_KIT_n_RUN_EVERY`: minutes between runs, or `0` for a program that keeps running.

**A browser page: `pi-python-http`.** `pi-python` opens no port but SSH, so a project that only pushes its readings out needs nothing more. A project with a web page (a dashboard on port 80) uses `SERVER_KIT_n_TYPE=pi-python-http` instead: the same, plus port 80 (plain HTTP), open to **the same addresses as SSH**: `SERVER_KIT_SSH_FROM`, or this server's `SERVER_KIT_n_SSH_FROM`. Deploy lets the project's programs listen on port 80 without running as root.

**One project per Pi, as many programs as it needs:** a Pi takes one Python entry in `.env` (a second one with the same `HOST` is refused), so that separate projects can't interfere with each other over the GPIO pins and buses. That one project can run several programs: give each its own `.service` (and `.timer`) in its `systemd/` folder. `composer server health` checks each of them, and the Pi itself: temperature, power (under-voltage) and SD card errors.

## Where the code comes from

Every server, Ubuntu or Pi, has one source for its code, `SERVER_KIT_n_SOURCE` in `.env`:

```
SERVER_KIT_1_SOURCE=git@github.com:you/project.git   # a git repository: the server clones it (a private one gets a read-only deploy key)
SERVER_KIT_2_SOURCE=~/greenhouse                      # a folder on this computer: copied to the server with rsync
```

**Every app server has a `SOURCE`**, so `.env` says where each one's code comes from. Setup and deploy ask for a missing one once, showing both formats, and save your answer; a Laravel server is offered this project's own git remote `origin` (the GitHub address you push to) as the default, which is written into `.env` too. Without a terminal, or with `--yes`, nothing is assumed: they stop and name the line to add.

A **git** source deploys the latest commit of the server's branch, so push first. A **folder** source copies the files as they are now, with no git: what the folder's `.gitignore` lists is left out, and the server keeps its own `.env`, virtualenv, `vendor` and `storage`. Files you delete in the folder are deleted on the server. (`SERVER_KIT_n_REPO` is the old name and still works.) The app's folder on the server follows the source's name and can't be set: `/srv/apps/<name>` for a Python project, `/var/www/<name>` for a Laravel app (`SERVER_KIT_n_PATH` is gone; a leftover line is refused with that explanation).

**A Pi's web page:** a `pi-python-http` server can put a port at the end of its `URL` (`SERVER_KIT_n_URL=greenhouse.local:8080`). That port is the one the project is told to listen on (deploy gives its services `PORT`, after the project's own `.env`, so it wins), the firewall opens it (to your `SSH_FROM` addresses) instead of the type's port 80, and a port below 1024 is allowed for its services. A `pi-python` server takes no port: that type opens only SSH.

## Deploying changes you haven't committed

The server gets what is on origin, so when you have changes or commits that aren't there, deploy offers a menu: `[0]` show them, `[1]` commit and push them, `[2]` deploy without them (the default), `[3]` deploy without the tests (PHPStan and Pint still run). After `[1]` the menu comes back with what is left, so you pick how to deploy the pushed code. With nothing to push there is no menu. With `--yes` it deploys without them and says how to include them. `composer server deploy NAME --commit-and-push` (`--commit` for short) lists them, shows them line by line if you want, and only when you agree commits everything `.gitignore` doesn't leave out, pushes, and carries on deploying. It points out files that look like they hold passwords or keys. Say no and nothing is committed or pushed.

## The front-end build

The build runs on this computer, never on the server; only the finished files are uploaded. When your project folder is exactly the commit being deployed (on it, nothing changed, no new files git doesn'"'"'t ignore), it builds right there with your own `vendor/` and `node_modules/` (no install when `node_modules/` exists), and the server'"'"'s `VITE_*` values go in the build'"'"'s environment, not into your `.env`. Otherwise it builds a clean checkout of the commit, which has no `vendor/` and no ignored files. A build that imports from `vendor/` (Flux, Livewire, Ziggy) needs the first case. A failed build shows the exit code, the `node` it used and its last lines.

## The database at deploy

When the app'"'"'s database runs on this server (`DB_CONNECTION` pgsql, mysql or mariadb, `DB_HOST` 127.0.0.1 or localhost), deploy logs in the way the app will before the migrations: "✓ database login works". If that fails it starts the service if it is stopped, creates the user and database if missing, sets the user'"'"'s password to the `DB_PASSWORD` in `.env`, grants it its own database (and PostgreSQL'"'"'s `public` schema), and tries again: "✓ database user … reset to the password in .env". Only that app'"'"'s user and database are touched. A database on another machine, or names with odd characters, is left alone.

## Testing before a deploy

Deploy asks first, before anything is pushed or checked, and the push uses the answer too:

```
Testing
  [0] Skip
  [1] PHPStan and Pint only (~1m)
  [2] PHPStan, Pint and Laravel Tests (~5m) (default)
```

The times are what the last runs took on this computer. A commit that passed for the push is not checked again by the deploy ("✓ checks already passed for 1e90df8"). `--skip-tests` is `[1]`; `--yes` is `[2]`. A Pi has no test question.

## Which branch a server deploys

A server deploys one branch (`SERVER_KIT_n_BRANCH`, `main` if left out), and only from the same branch on your computer. On another branch deploy asks:

```
You're on invoice-pdf, but staging deploys main:
  [0] Stop: change nothing (default)
  [1] Switch to main, then continue
  [2] Deploy invoice-pdf to staging from now on (changes SERVER_KIT_n_BRANCH in .env)
```

`[1]` runs `git switch main`; if git refuses (changes of yours would be overwritten) it says so and suggests committing them or `git stash`. `[2]` is the same as `composer server branch invoice-pdf --server=staging`. With `--yes` or without a terminal nothing is asked: deploy says which branch you are on and the two commands that fix it. To put a branch back: `composer server branch main --server=staging`.

## Checks before a push or deploy

A Laravel project must pass three standards before `composer server deploy` touches the server, and before `git push` when the [hook](#the-pre-push-hook) is installed.

| Standard | Catches | What runs | Switch off (`config/server-kit.php`) |
|---|---|---|---|
| PHPStan | likely bugs | `vendor/bin/phpstan analyse` | `app.phpstan` |
| Pint | formatting | `vendor/bin/pint --test` | `app.pint` |
| Tests | what your tests cover | see below | `app.tests` |

All three are on. A project's `composer.json` can't switch them off. The checks are about the commit in question (or a copy of the source folder), so a fix you haven't committed doesn't count.

- **No `phpstan.neon`:** server-kit writes one (level 5, `app` and `routes`) into your project, checks with it right away and asks you to commit it. For a source in another repository it only uses it for the check.
- **A weak `phpstan.neon`:** a `level` below 5 in the file is refused. A level set in an included file, and baseline files, are not looked at.
- **PHPStan or Pint missing:** `larastan/larastan` or `laravel/pint` is added to your project as a dev package, and you're told. A server never gets either: deploy installs with `composer install --no-dev`.
- **Code that isn't formatted:** `deploy` offers to run `vendor/bin/pint` for you. Then commit and deploy again.
- **No tests:** you're warned, not refused.

Python projects are not checked.

### The pre-push hook

```bash
composer server hooks install    # status (the default), install or remove
composer server hooks gitignore  # add the lines that keep .env and its copies out of git
composer server check            # the same checks by hand, on your latest commit
```

git runs the hook on your computer before it sends anything. PHPStan and Pint run on every branch, tests only for branches a server deploys (`main` and `master` when there is no server yet), so unfinished work can still be pushed elsewhere. With `ci`, tests are left to CI.

Before all that, and also when tests are skipped, it stops a push that has `.env` or a copy of it (`.env.swp`, `.env.save`, `.env.bak`...) in any commit on its way out, even one deleted again later, or whose committed `.gitignore` would let one in. `deploy --commit-and-push` stops on such a file before it commits.

`deploy` offers the hook when a project lacks it, and `health` warns. An existing pre-push hook of your own is never replaced: you're shown the line to add. git doesn't send hooks to GitHub, so each computer installs its own, and `git push --no-verify` skips it. The check at deploy is the one that counts.

### How the tests run

| | Where it runs | Good for |
|---|---|---|
| Nothing to set | your computer, with your PHP | a project whose tests need only PHP |
| Its own commands | your computer, however the commands say, for example in containers | Sail, MySQL, Redis, anything unusual |
| `ci` | GitHub; deploy only asks whether it passed | large or shared projects |

A project chooses in its own `composer.json`, so the choice travels with the code:

```json
"extra": {
    "server-kit": { "before_deploy": ["sh scripts/check.sh"] }
}
```

`composer.json` has the last word. `app.before_deploy` in `config/server-kit.php` sets the same thing for every project that doesn't say. `null` means nothing extra: the tests still run while `app.tests` is true.

### Nothing to set

With a `phpunit.xml` or `phpunit.xml.dist`, `php artisan test` runs. The clean copy is set up first, with `composer install`, a `.env` made from `.env.example` with a new key, and the front-end build. Your own `.env` and database are not used, so tests must run from what is in the repository.

### Its own commands

Each command runs with `sh` in the clean copy, in order, and must exit 0. When the list comes from `composer.json`, the commands install what they need. (For PHPStan and Pint, server-kit installs the packages in the clean copy with your computer's Composer, ignoring missing PHP extensions.) (A list in `config/server-kit.php` gets the setup above first.) A command is stopped after 60 minutes. While a command runs you see that it is working: on a terminal one line that changes (seconds so far and the last thing it printed), otherwise a line every 30 seconds; each finished step says how long it took. Each command's time is kept on this computer (in `~/.cache/server-kit`, never in the project or on a server), and the middle of the last five runs is what you are told to expect: "these checks usually take about 2 minutes here" before they start, "usually 45 seconds" at each step, and "still running, 40s of 45 seconds" while it runs. The first time there is nothing to say yet, and it says so. Add `-v` to `deploy` or `check` to watch the output as it comes; without it you see the end of the output when something fails.

The commands get:

| Variable | What it is |
|---|---|
| `SERVER_KIT_COMMIT` | the commit being checked (empty for a folder source) |
| `COMPOSE_PROJECT_NAME` | when the project has a compose file: a name of their own, so they never touch the containers you develop with |
| `WWWUSER`, `WWWGROUP` | with a compose file: your user and group, as Sail expects |

Whatever happens, server-kit then removes the containers, volumes and networks under that name.

**A Sail project** needs two small files, and `"before_deploy": ["sh scripts/check.sh"]` in its `composer.json`. This example uses MySQL and Redis: change the service names to yours.

`scripts/check.sh` installs the packages with the `composer:2` image, starts the services and runs the tests in the Sail container. (server-kit runs PHPStan and Pint itself.)

```sh
#!/bin/sh
set -e
export WWWUSER="${WWWUSER:-$(id -u)}" WWWGROUP="${WWWGROUP:-$(id -g)}"
# Never the name of the stack you develop with: this script deletes its containers and volumes at the end.
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-checks-$$}"

[ -f .env ] || cp .env.example .env
mkdir -p "$HOME/.cache/composer"
docker run --rm -u "$WWWUSER:$WWWGROUP" -e COMPOSER_HOME=/tmp -e COMPOSER_CACHE_DIR=/cache \
    -v "$HOME/.cache/composer:/cache" -v "$PWD:/app" -w /app \
    composer:2 install --no-interaction --no-progress --ignore-platform-reqs

dc() { docker compose -f compose.yaml -f compose.checks.yaml "$@"; }
trap 'dc down --volumes --remove-orphans' EXIT
trap 'exit 130' INT TERM

dc up -d --wait mysql redis
dc run --rm laravel.test sh -c 'php artisan key:generate --force && php artisan test'
```

`compose.checks.yaml` takes away the published ports, so the checks can run while the project is up, and waits until MySQL really accepts connections:

```yaml
services:
    laravel.test:
        ports: !reset []
    mysql:
        ports: !reset []
        healthcheck:
            test: ['CMD', 'mysqladmin', 'ping', '-h127.0.0.1', '-p${DB_PASSWORD}']
            interval: 3s
            retries: 60
    redis:
        ports: !reset []
```

These commands run on your computer with your rights, like the front-end build does. Only deploy projects you trust.

### CI

```json
"extra": {
    "server-kit": { "before_deploy": "ci" }
}
```

Nothing runs on your computer. Deploy asks GitHub about exactly the commit it is going to deploy, and refuses when CI failed, is still running, or never ran. To also require certain jobs, name them as GitHub shows them: `{ "ci": ["tests", "phpstan"] }`.

This needs a git source on GitHub, and the [GitHub CLI](https://cli.github.com) logged in on your computer (`gh auth login`). CI has to run the tests itself; server-kit only reads the result. PHPStan and Pint still run on your computer.

## A password in front of a staging site

```bash
composer server edit staging --basic-auth=friend:a-long-password   # on
composer server setup staging                                      # puts it on the server
composer server edit staging --basic-auth=-                        # off, then setup again
```

Caddy or nginx asks for the user name and password before the app sees the request, so a staging copy (or anything not ready) stays out of search engines and away from strangers. The password lives only in `.env` on this computer (`SERVER_KIT_n_BASIC_AUTH=user:password`, at least 8 characters): the server gets a bcrypt hash of it, and setup finds nothing to change the second time. Health, deploy, rollback, `links` and the exposed-files check use the password for you; `links` sends it to the site's own host and never to another site.

Paths that other services call and can't type a password (a payment webhook, the app's `/up`) stay open. List them in `config/server-kit.php`: `'app' => ['basic_auth_open' => ['/up', '/webhooks/*']]` (exact, or a folder ending in `/*`). The `basic-auth` health check asks the site twice, without and with the password, and fails when anyone can walk in or when the server holds a different password than `.env`.

Certificates are not affected: Caddy and certbot get them below the level where the password is asked.

## Deploying without the tests or without CI, and missing PHP extensions

`composer server deploy NAME --skip-tests` leaves out the tests for that deploy (Pest or PHPUnit, whatever `before_deploy` runs, or the list in the project's `composer.json`), for tests that take long and you know pass. PHPStan and Pint still run, the rollback still protects the site, and the deploy says the tests were skipped. It is for one deploy: `app.tests` stays on, so the next deploy runs them.

`before_deploy: "ci"` makes deploy wait for the commit's CI to have passed. When CI isn't running (it is off for this repository unless you start it) or you need the code on the server now: `composer server deploy NAME --skip-ci`. PHPStan and Pint still run; the tests are not shown to have passed, and it says so.

If the app needs a PHP extension the server lacks, deploy stops before Composer's long message and says which one: `zip extension not installed. Have you run "composer server setup NAME"?`. Standard extensions (`standards.php.extensions`: bcmath, ctype, curl, dom, fileinfo, gd, intl, mbstring, openssl, pdo, tokenizer, xml, zip) are installed by `composer server setup NAME`, so a server set up before one joined the list needs setup again. One that isn't standard is named on a second line ("… isn't a standard PHP extension for server-kit. Add it to standards.php.extensions in config/server-kit.php"): it goes into that list first. When this computer's PHP is the one that lacks it (the checks run the project here), it says so and gives the apt command.

## For AI agents

```bash
composer server skill                    # the middle level, written where your agent looks
composer server skill --tier=observer    # or admin
composer server skill --for=both --force
```

Writes `.claude/skills/server-kit/SKILL.md` (Claude Code) and/or `.agents/skills/server-kit/SKILL.md` (Codex, Cursor, OpenCode): the folders that exist, or `--for=claude|agents|both`. It teaches an agent to start with `health --list`, to read the first ✗ first, to quote the fix command a check gives, and to keep secrets out of the conversation. The file holds no addresses, names or keys, so it can be committed.

| Level | The agent may |
|---|---|
| `observer` | look: `list`, `info`, `health`, `audit`, `access`, `links`, `stats`, `config --all` |
| `debugger` (default) | also read logs and state on a server with read-only commands (`run`), and run the project's own checks |
| `admin` | also change servers (`setup`, `deploy`, `rollback`, `edit`, ...), saying what it will run and waiting for your yes at each step |

The file also recommends `composer server deploy` for putting code on a server: it runs your tests and PHPStan first, builds the front end, puts the old code back if the site stops answering, and shows every step, so you can follow it. It doesn't forbid anything: if you ask for another way, the agent says what that skips and does as you decide.

A skill is advice the agent follows, not a lock. The command also prints the permission rules for Claude Code's `.claude/settings.json`: what the level may run without asking, what asks first (`run`, and everything that changes a server), and what is refused (`selftest`, `ssh`, and everything above the level). Merge them into the permissions you already have; server-kit never edits your settings.

## PHP workers

Ubuntu starts PHP-FPM with 5 workers, which is the first limit a busy site hits: the sixth visitor at the same moment waits. Setup sizes the pool from the server's RAM instead: **25% of the RAM for PHP, divided by 40 MB a busy worker**, between 5 and 200 (a 1 GB server gets 6, 2 GB gets 12, 4 GB gets 25). The rest is left for a database, Redis, queue workers and the system; a server that runs only PHP can take more with `memory_share` (up to 90). It writes only the `pm.*` lines of `www.conf` (dynamic: a quarter ready at the start, up to a third idle, `pm.max_requests = 500` so a leaking worker is recycled), only when they differ, and only keeps them if `php-fpm -t` passes. Run setup again after resizing a server. Change the rules in `config/server-kit.php`:

To set `worker_mb` from a number instead of a guess, measure the workers of a server while its site is busy: `composer server workers NAME`. It reads each worker's own share of memory and says what to put in the config (and how many workers that gives the server). It changes nothing.

```php
'standards' => ['php' => ['fpm' => [
    'memory_share' => 30,     // % of the RAM for PHP: lower it when the database lives on the same server
    'worker_mb' => 60,        // what one busy worker takes: higher for big requests
    'max_children' => null,   // or a fixed number
    'manage' => true,         // false: leave the pool alone
]]]
```

Don't edit the pool by hand: setup would put its numbers back. The `php-fpm` health check tells you when workers ran out, and what the RAM allows.

## Rollback

Every deploy is noted on the server (a small file inside `.git`: when, which commit, which migrations it ran). To put a Laravel server back at the deploy before the current one:

```bash
composer server rollback shop            # shows what it will do and asks
composer server rollback shop --list     # the deploys the server remembers
composer server rollback shop --to=3f9c1ab
```

It puts the code back, reinstalls Composer packages and Laravel's caches around it, restarts the queue workers and reloads PHP-FPM, then fetches the site. Rolling back twice goes further back, not forward again.

- **Migrations are not undone.** Undoing one can delete data, so it says which ran since and leaves that to you (`php artisan migrate:rollback --step=N`, with the command to run). The older code then runs on the newer database, which is fine when migrations only added things.
- **Front-end files** stay as the last deploy built them.
- **After a failed deploy it goes by itself**, when the site answers with a server error (HTTP 5xx), the deploy came from git, and that deploy ran no migrations. With migrations it stops and tells you. Turn it off with `app.rollback_on_failure` = false.
- **Not possible** for code copied from a folder (there is no earlier version on the server), or an app that keeps its own `current` symlink of releases: it says so. Servers deployed before this existed remember nothing yet; each deploy from now on is noted.
- After a rollback `health` says the server is behind its branch (it is). Fix the problem, then deploy again.

## The URL: https, ports and forwarding

`SERVER_KIT_n_URL` says where the site answers. **https:// is implied** when missing and **:443** when there is no port, so `example.com` is `https://example.com`. **Port 80 stays closed** unless the URL says otherwise.

| URL | Means |
|---|---|
| `example.com` | encrypted, port 443; port 80 closed |
| `test.com:3243` or `https://test.com:3243` | encrypted on 3243 |
| `http://test.com:55` | unencrypted on 55 (no certificate) |
| `http://test.com:80` | unencrypted on 80 |
| `example.com:80,443` | encrypted on 443, and port 80 forwards to it |
| `https://test.com:70,500` | encrypted on 500, and port 70 forwards to it |

With two ports **the first is unencrypted and forwards to the second, which is encrypted** (the `http://` or `https://` typed doesn't change that). Invalid, and every command stops with the line to write instead: `https://test.com:80` and `test.com:80` (port 80 can't have a certificate), `http://test.com:443` (443 is for https), the same port twice, or `443,80`.

The forward is a permanent redirect to `https://` (the bare and `www.` names alike); nothing is served over plain http on that port. The https site also sends `Strict-Transport-Security` (one year), so a browser that has visited goes straight to https, and keeps doing so for that year even if you change your mind. It also sends `Referrer-Policy: strict-origin-when-cross-origin`, so other sites are told your domain but not which page a visitor came from; a header your app sends itself wins. So is a baseline `Content-Security-Policy` (`frame-ancestors 'self'; base-uri 'self'; object-src 'none'`): other sites can't put yours in a frame. It doesn't limit scripts or styles; for that, send a stricter policy from your app. `X-Content-Type-Options: nosniff` and `X-Frame-Options: SAMEORIGIN` are sent the same way.

```php
'app' => ['http_redirect' => false],   // set by the URL; port 80 stays closed, no HSTS header
```

A server set up before this keeps its old firewall until `composer server setup --server=NAME` (it closes port 80 unless the URL forwards it), and then `composer server deploy` (Caddy). A domain where another app serves plain http on the forwarding port gets no forward.

## Several Laravel apps on one server

Each app is its own entry in `.env`, with the same `HOST`. The port it answers on goes at the end of its `URL` (`example.com:4430`; see the table above for the rules). Different domains can all use 443; the same domain needs a port each:

```
SERVER_KIT_1_ALIAS=shop
SERVER_KIT_1_TYPE=laravel-caddy
SERVER_KIT_1_HOST=203.0.113.9
SERVER_KIT_1_URL=example.com                               # https://example.com
SERVER_KIT_1_SOURCE=git@github.com:you/shop.git

SERVER_KIT_2_ALIAS=blog
SERVER_KIT_2_TYPE=laravel-caddy
SERVER_KIT_2_HOST=203.0.113.9
SERVER_KIT_2_URL=example.com:4430                          # https://example.com:4430
SERVER_KIT_2_SOURCE=git@github.com:you/blog.git
```

The same project can run twice on one server, for example production and a feature branch to try there. The app's folder on the server follows the name of the source, so the second copy needs a source with another name: a clone of the repository in a folder on this computer, on the branch you want.

```bash
git clone --branch invoice-pdf git@github.com:you/shop.git ~/shop-feature
```

Name that folder as the source, and give the entry its own domain or port. This one goes to `/var/www/shop-feature`:

```
SERVER_KIT_3_ALIAS=feature
SERVER_KIT_3_TYPE=laravel-caddy
SERVER_KIT_3_HOST=203.0.113.9
SERVER_KIT_3_URL=example.com:4431
SERVER_KIT_3_SOURCE=~/shop-feature
```

A folder is copied as it is now, so run `git pull` in it before you deploy.

A port other than 443 needs a `laravel-caddy` server (nginx serves 443 only), and a certificate that does not depend on port 443 (a DNS provider, see below) unless another app on the machine uses 443.

Setup gives each app its own Caddy file (`/etc/caddy/sites/<alias>.caddy`), its own queue workers (`server-kit-queue-<alias>@N`) and its own scheduler line, and opens the firewall for every app's port. It refuses a layout that can't work, and says what to change: two apps with the same domain and port, two apps in the same folder, or no app on 443 (Let's Encrypt checks the domain there). Before it changes anything, deploy and setup also read the server's own Caddy and nginx files and stop if another site already serves that domain and port. If you change an alias in `.env`, the old alias's site file is still there, and you're told so instead of running the app twice. A Pi runs one Python project (two Python entries on one host are refused), so that projects don't interfere over GPIO. All apps on a host still share one app user (`deploy`) and one PHP-FPM pool.

**One entry per machine:** entries with the same `HOST` and SSH port are one machine, so they must agree about it. If their `USER`, `TYPE`, `IDENTITY` or `SSH_FROM` differ, every command stops when `.env` loads, naming the entries and the line to make the same. Leaving a setting out in one of them is fine. `composer server user` updates every entry for the machine when it switches the login. `composer server edit --user=root`, after you rebuild the server, names the other sites on it and asks to change them too; answer no and nothing changes. Without a terminal (`-n`) it changes them all and says so.

## Valkey for queues and cache

A new Laravel app keeps its queues, cache and sessions in its database, and for most sites that is enough. When a site has many jobs, or reads its cache all the time, Valkey takes that work off the database:

```bash
composer server redis --server=production
```

It asks what should handle them, installs what is needed and switches the app over. Without questions: `--use=valkey --for=queue,cache` (or `queue,cache,sessions`: everyone has to log in again, once), and `--use=none` to go back. The choice is saved in `.env`, so `setup` and `deploy` do the same on a new server.

**What is Valkey?** Redis as it was before its license changed in 2024, continued by the Linux Foundation. To Laravel it is Redis: the same driver (`redis`) and the same `REDIS_` lines in `.env`. Ubuntu's own team keeps it up to date, and its fixes come with the nightly updates. server-kit doesn't install Redis itself.

**Switching is safe to try.** Nothing changes while jobs still wait in the old queue: it says how many. The app must read and write with the new settings before its `.env` changes, only the lines that matter change, and when the site stops answering, the old `.env` comes back by itself. The cache it moves to is emptied first, so nothing old from an earlier time shows up; your app fills it again by itself.

**On the server:** it answers on the server itself only, with a password that server-kit makes. It may use 10% of the RAM, at least 64 MB (`'redis_memory_share'`, or `'redis_max_memory'` in MB, under `app`). When that is full, cached items and sessions go first, and a job is never dropped. Every change is on the disk within a second, so waiting jobs are still there after a restart. Several sites share one Valkey, up to 32, each with databases of its own: clearing the cache of one leaves the others alone.

**A Redis somewhere else**, like a paid service: put its `REDIS_` lines in the app's `.env` yourself, and server-kit leaves them alone. **Horizon** works: install it in your app, and set `'queue_command' => 'horizon'` under `app`.

## Certificates behind a firewall

Normally Let's Encrypt checks your domain by connecting to the server on port 443, so the server must be reachable from the internet. A server on your own network, or behind a firewall you don't want to open, can't pass that. It can still get a certificate every browser trusts, with no warning, through your domain's DNS: Caddy proves it owns the domain by adding a record there, so nothing connects in.

Deploy and setup ask when the domain points only at private addresses and nothing says how the certificate comes: `[0] Skip (I'll take care of it)`, `[1] Cloudflare DNS (default)`, `[2] Manual DNS`. The answer is saved in `.env` as `SERVER_KIT_n_DNS=none`, `cloudflare` or `manual` and not asked again. `1` shows what to set where in Cloudflare, asks for the token (hidden) and saves it as `SERVER_KIT_n_DNS_TOKEN`. `0` and `2` need no token. With no answer saved (`--yes`, no terminal), deploy goes on and ends with a `!` warning, under `Final checks`, saying `SERVER_KIT_n_DNS` isn't set and what to answer.

**Manual DNS** (`SERVER_KIT_n_DNS=manual`): `composer server certificate NAME` installs certbot on the server, shows the TXT record to add at your DNS provider (`_acme-challenge.example.com` and its value), waits until you press Enter and it is visible, then lets Let's Encrypt check it and gives Caddy the certificate (`/etc/caddy/certs`). It does not renew itself: Let's Encrypt certificates last 90 days, so run it again within 30 days of the end. Final checks warns from 30 days before. Until the first certificate exists the site is left out of Caddy, so deploy says so.

You need:

- A domain whose DNS is on **Cloudflare** (the free plan is enough). If it is registered elsewhere (Namecheap, Network Solutions...), keep it there and change its nameservers to the two Cloudflare gives you. Only Cloudflare is supported for now.
- A Cloudflare API token limited to that one zone: My Profile → API Tokens → Create Token → Custom, with **Zone → Zone → Read** and **Zone → DNS → Edit**, for the zone of your domain.

```bash
composer server edit shop --dns=cloudflare --dns-token=THE_TOKEN
composer server deploy shop
```

In `.env` that is two lines (the token is never shown by server-kit):

```
SERVER_KIT_1_DNS=cloudflare
SERVER_KIT_1_DNS_TOKEN=...
```

The domain can point at a private address such as `192.168.1.50`: the certificate doesn't depend on where it points. Make its record **DNS only** (the grey cloud) so people reach your server, not Cloudflare's proxy. Anyone who should open the site needs to reach that address: your network, or a VPN.

**What deploy does on the server:**

- Replaces Debian's Caddy, which has no DNS plugins, with one built by Caddy's own download service that has the Cloudflare plugin. Debian's is kept beside it, so `apt upgrade` doesn't put it back. When Debian's Caddy later becomes newer, the next `setup` or `deploy` builds the plugin version again, and `health` warns until then. (amd64 and arm64.)
- Keeps the token in `/etc/caddy/dns.env`, readable only by root and Caddy, and gives it to Caddy as an environment variable. It is removed again when no app on the server uses it.
- Writes the site with `tls` through Cloudflare, asking Cloudflare's own DNS to confirm the record. Port 80 stays closed. The first certificate takes a minute or two, so deploy waits up to three.

**What health checks:** `caddy` (the plugin is there, the token file is private, Debian's Caddy isn't newer) and `dns-token` (Cloudflare still accepts the token, and it reaches your domain's zone). A token that was revoked or too narrow is found now, not when a renewal fails.

All the apps on one server share one token, so give each the same token (one that can edit all their zones). To go back to Let's Encrypt over port 443: `composer server edit shop --dns=-` and deploy.

## nginx, and switching web servers

`laravel-nginx` is the same server as `laravel-caddy` with nginx in front of PHP-FPM, for sites that want nginx's tuning options. Everything else (users, firewall, deploy, backups, checks, software recipes) is the same.

- **HTTPS only, port 443 only.** nginx can't get certificates by itself, so certbot does, through the DNS provider: no port but 443 is ever open, and browsers show no warning. That needs `SERVER_KIT_n_DNS=cloudflare` and `SERVER_KIT_n_DNS_TOKEN` (see [Certificates behind a firewall](#certificates-behind-a-firewall)); setup says so and stops when they are missing.
- **Renewal:** certbot's timer renews the certificate and a hook reloads nginx. The token is in `/etc/letsencrypt/server-kit-cloudflare.ini`, readable only by root. `health` has an `nginx` check: running, restarted by systemd, `nginx -t`, the site, days left, the timer, the token file, failed renewals.
- **One file a site:** `/etc/nginx/conf.d/server-kit-NAME.conf`. A new one is tested with `nginx -t` first; a bad one is put back as it was. Only `index.php` runs (an upload in `storage` never does), dotfiles are never served, and the headers match Caddy's.
- **Not there yet:** `composer server stats` (its access log is Caddy's), sites on a port other than 443, and plain http.

To change a server's web server, change its type and run setup:

```bash
composer server edit shop --type=laravel-nginx
composer server setup shop
```

Setup shows what it found and asks. Then the new config is made and tested **while the old web server keeps serving**; only then is the old one stopped and removed, and the new one started (a few seconds). The old one's settings stay on the server (`/etc/caddy`, its certificates in `/var/lib/caddy`, or `/etc/nginx`), so a mistake is undone by setting the type back and running setup again. `sudo apt-get purge caddy` (or `nginx`) deletes them for good. Without the switch, setup and deploy refuse to start a web server beside the other one, and say how to switch; `health` fails when both run.

## Software recipes

Vendor software that isn't in Ubuntu (or that you want newer): an ODBC driver, Chrome for PDFs, Docker, Tailscale, a newer PostgreSQL client. Pick it per server in `.env`, and `setup` installs it and `health` checks it:

```
SERVER_KIT_1_SOFTWARE=ibm-i-odbc,ffmpeg
SERVER_KIT_1_IBMI_HOST=192.168.1.50      # optional: where your IBM i is, so health can check it is reachable
```

```bash
composer server setup shop
composer server edit shop --software=ibm-i-odbc,ffmpeg     # the same thing, from the command line
```

Thirty recipes ship as examples under `software` in `config/server-kit.php` (read the comment above them for every setting): IBM i and Microsoft ODBC drivers, Oracle Instant Client, PostgreSQL and MySQL clients, MongoDB, Redis, InfluxDB, Elasticsearch, Meilisearch, RabbitMQ, FFmpeg, ImageMagick, LibreOffice, Tesseract, Chrome, wkhtmltopdf, ClamAV, Docker, Tailscale, cloudflared, nginx, Python from deadsnakes, Mosquitto, node exporter, Grafana, Datadog, AWS CLI, rclone and Litestream. Your own go in the same section.

How it stays safe:

- A recipe has one source: Ubuntu's packages, a vendor's **signed** apt repository (its key is kept for that repository alone, `signed-by`), or a **pinned file** (`url` and `sha256`). A file whose checksum isn't the one you tested is refused and nothing is installed.
- A repository with `trusted=yes` is refused. IBM's, for one, has no signature, so its `.deb` is pinned instead.
- Nothing is piped into a shell. Names, paths and addresses in a recipe are checked before they reach a script.
- A pinned file doesn't update by itself. To move to a newer one, test it, then change `url` and `sha256` together.
- Taking a name out of the list doesn't uninstall anything.

`health` shows one `software` line per server: packages installed, the pinned file is the one installed, the files and commands the recipe names work (`checks`), services run, the addresses it needs are reachable from the server, and a **warning** when the vendor's repository has a newer version (fix: `composer server setup NAME`).

A recipe is only as current as its addresses: vendors move files and rotate keys. When `setup` says it can't download something, it says which address, and the recipe is the place to change it.

## Types and config

A server's type says what it is. server-kit grows one type at a time:

| Type | | For |
|---|---|---|
| `laravel-caddy` | supported | Laravel behind Caddy over HTTPS: medium to heavy load websites |
| `laravel-nginx` | planned | Laravel behind nginx: high-volume websites |
| `pi-python` | supported, new | Python on a Raspberry Pi: sensors that push data out, no port open but SSH |
| `pi-python-http` | supported, new | The same, with a browser page on port 80 for your `SSH_FROM` addresses |

The standards live in the package, so `composer update` brings new checks and fixes. **A normal project needs no config file: everything about a server is in `.env`.** Only to change a standard, `composer server config` writes a short `config/server-kit.php` that holds **only what your project does differently**: every line starts as a comment showing the standard value. The common changes:

```php
'checks' => ['add' => [App\Health\QueueDepth::class]],   // your own checks
'types' => ['laravel-caddy' => ['services' => ['ssh', 'caddy', 'php*-fpm', 'cron', 'postgresql']]],
'services' => ['my-dashboard' => ['8080/tcp' => '192.168.1.0/24']],   // a port the firewall opens
'security' => ['login_alerts' => ['admin' => 'first-time']],
```

**The database:** `postgresql`, `mysql` or `mariadb` in a type's services (or `SERVER_KIT_n_DATABASE`) and setup installs it, reachable from the server only, and deploy points the app at it. Otherwise the app uses SQLite. Sites on one server can each have their own, for example one with MySQL and one with PostgreSQL. Not MySQL and MariaDB together: Ubuntu removes one to install the other, so server-kit refuses that. SQLite, MySQL and PostgreSQL are tested on a real server before a release; MariaDB isn't yet.

## What health checks

Checks are shown in groups, from the machine up to the website. Within a group they are in alphabetical order. When several fail, start with the highest group: a problem there is often the cause of those below it.

- **system:** operating system, disk, memory, load, clock
- **updates:** pending and security updates, reboot needed, automatic updates on
- **access:** the firewall matches the config and SSH isn't open to everyone, SSH keys only and no root login, the admin and app users, a backup key, fail2ban, login alerts reach your phone
- **software:** the type's services run (named, e.g. `postgresql`), PHP and its extensions, **`basic-auth`** (a site with a password refuses a visitor without it and welcomes one with it), **`php-fpm`** (visitors waiting: how often PHP ran out of workers (`pm.max_children`) in the last 24 hours, requests stopped for taking too long, crashed workers, and whether that many workers fit in the RAM; it says how many do, and where to change it), Composer
- **app:** the production `.env` (`APP_DEBUG` off, a key, who can read it), **`preflight`** (what a Laravel app gets wrong the day it goes live: keys defined twice in `.env`, placeholder or guessable values, mail going to the log, sessions or cache that forget, jobs running inside the request, payment keys in test mode on a production site, migrations not run, queue workers older than the cached config, a missing `public/storage` link; only the names of keys are shown, never values; `app.preflight_migrations` = false stops it asking the app about migrations), a Python project's `.env` values that are blank on the server but set on your computer, **the server has the latest of its branch** (warns when a deploy was forgotten), **storage the app user and PHP can both write** (www-data owns storage, the app user bootstrap/cache, setgid 2770 folders, 0660 files), the scheduler, queue workers (with several apps on a server, only this app's own count), **`queue-wait`** (jobs that wait too long, see below), **`redis`** (when the site uses Valkey: it runs, takes the app's password, answers nobody outside the server, can write to the disk and has memory left, and the app really uses it for what `.env` says), scheduled jobs, **backups** (Laravel: spatie/laravel-backup, set up by `composer server backups`; fails without it and when the newest zip is over 26 hours old or empty), **offsite** (spatie's second disk, SFTP or S3/Spaces from the server's `.env`; the newest copy under 26 hours; fails until set up, `'offsite' => 'host'` warns instead), **restore-test** (`composer server backups --test-restore` within `restore_test_days`, 30 by default, `SERVER_KIT_RESTORE_TEST_DAYS` in `.env`; 0 = off)
- **website:** DNS points here, Caddy and its certificate, the site answers, **no private file is served** (`.env` and its backups, `.git`, the SQLite database, dumps and archives, tokens, Laravel's debug tools) and **nothing private is in `public/`**, the sitemap, and 404s, with broken links and attack attempts

**`queue-wait`** asks the app which jobs are ready to run and still wait. It warns when one has waited over 10 minutes (`'queue_max_wait'` under `app`), and names the queue: `emails: 12 jobs waiting, the oldest for 3 hours`. That finds a queue missing from `SERVER_KIT_n_QUEUES`, whose jobs wait forever while everything else looks fine, workers that can't keep up, and a site that has jobs but no worker. A delayed job counts from when it may run. It reads queues in the database, Laravel's default, and in Valkey or Redis; for others it says `not checked`, because they don't say how long a job has waited.

`--group=system` checks one group, or several: `--group=system,updates`. It is faster, and the first line says `system only`. `--security` shows only **updates** and **access**, plus the private-file checks. A failed check says how to fix it.

**Every result is fresh.** `health` keeps nothing for a next run: a saved "all fine" is what someone who broke in would want you to see. To be quick it runs four checks at a time on each server, with a low priority so your site goes first. Checks on a server ask the server itself, so someone who is root there can make it lie: `health` finds what was left open or changed, it can't prove that nobody got in.

**Show only some results** with `--status`. All checks still run, the summary still counts all of them, and `health` still exits 1 on a failure it doesn't show:

| `--status=` | Shows |
|---|---|
| `fail` | failures |
| `warn` | warnings |
| `skip` | skipped checks, with the reason |
| `excused` | excused checks |
| `ok` | checks that passed |

Name more than one with commas: `composer server health --status=warn,fail`.

`--not-status` takes the same values and does the opposite: it leaves those out. `--not-status=ok` shows everything that didn't pass, and `--not-status=ok,skip` the warnings, failures and excused checks. Use one of the two options, not both.

Any other value is refused, with the list of valid ones. With `--list` it lists only the servers that have such a check (and any that can't be reached), with a `Skipped` column when you ask for those. With `--json` it leaves out the other checks.

## Excuse a check, and say why

Sometimes a failure is all right on one server. Say why, and it no longer counts (`health` shows the command under each problem, after `→ Excuse`):

```bash
composer server excuse                                            # asks which check, why, and until when
composer server excuse --check=sitemap --reason="done elsewhere"   # excused for a month
composer server excuse --server=website --check=sitemap --reason="new site in March" --as=warning --until=2027-03-01
composer server excuse --server=all --check=sitemap --reason="new sites in March"   # on every server
composer server excuse --check=sitemap --remove                    # the check counts again
composer server excuse --remove                                   # lists what is excused, to choose from
```

| Option | | Left out |
|---|---|---|
| `--server` | which server, or `all` | your only one, or it asks |
| `--check` | the check's name in `health` | it asks, and lists the checks that don't pass now |
| `--reason` | why it is all right | it asks; without one nothing changes |
| `--as` | `excused`: no problem, `health` doesn't exit 1 for it. `warning`: a failure becomes a warning. | `excused` |
| `--until` | the last day it counts, or `forever` | it asks when it asks why, else one month from today |
| `--remove` | takes the excuse out: the check counts again. With `--check`, or it lists what is excused | |

`health` shows this command under each problem, and `composer server backups` and `composer server sitemap` offer it as a choice.

Without a terminal nothing is asked: a missing check or reason is refused, with an example.

```
  website
            ✓ sitemap         Excused: done elsewhere  (until 2027-01-26)
```

- **No reason, no excuse.** A line in `.env` without one is ignored: the ✗ stays and `health` says the reason is missing.
- **It never goes quiet.** The check still runs, and `health` counts it and shows your reason every time, unless you ask for other results only (`--status=warn,fail`). `--details` adds what the check found: look now and then, since a reason can stop being true. `--list` has an `Excused` column.
- **After its last day**, on your computer's clock, the failure is back, with your old reason and the command to excuse it again, so you decide again.
- When the check passes, `health` says the excuse isn't needed.
- `leaked-secrets` can only become a warning: it looks for several kinds of leak, and a new one must not go unnoticed.
- **For all servers:** `--server=all` covers every server in that `.env`, also those you add later. A server's own excuse comes first. It is removed for all of them at once (`--server=all --check=CHECK --remove`).
- **No setting hides a check.** `checks.skip`, `security.fail2ban`, `security.unattended_upgrades`, `security.min_keys`, `app.scheduler`, `app.sitemap_package` and `standards.composer` are gone from `config/server-kit.php`, and `null` or `0` no longer switches off `app.http_path`, `app.certificate_min_days` or `SERVER_KIT_RESTORE_TEST_DAYS`. `app.dns_check` is for setup and deploy only: `false` serves a domain that points at a load balancer, and `health` still checks it.

It is kept in the project's `.env` on this computer, by the check's name with `_` for `-`. Nothing goes on the server or into git, so a teammate or CI still sees the failure:

```
SERVER_KIT_1_EXCUSE_LOGIN_ALERTS="no phone until March"
SERVER_KIT_1_EXCUSE_LOGIN_ALERTS_AS=warning             # only for a warning; left out: excused
SERVER_KIT_1_EXCUSE_LOGIN_ALERTS_SINCE=2026-12-26       # only information
SERVER_KIT_1_EXCUSE_LOGIN_ALERTS_UNTIL=2027-03-01       # left out: no end
SERVER_KIT_ALL_EXCUSE_SITEMAP="new sites in March"      # ALL: every server in this .env
```

**Every check has a name of its own**, in lowercase letters, digits and dashes, not ending in `-as`, `-since` or `-until`. `health` fails (`names`) when a check your project adds has none, or one that is taken, and doesn't run it until that is put right.

## A sitemap for search engines

```bash
composer server sitemap website
```

Gives a Laravel site a sitemap that stays up to date, with [spatie/laravel-sitemap](https://github.com/spatie/laravel-sitemap) (PHP 8.4 and up). The first time it changes the project on this computer, after showing what and asking: the package, a command (`app/Console/Commands/GenerateSitemap.php`), its schedule (every night at 03:00, in `routes/console.php`), and a line in `.gitignore` and `public/robots.txt`. Then it offers to deploy that and make the first sitemap. If you deploy later, deploy makes the first one itself. Run it again at any time to make the sitemap now.

The command visits the site at `APP_URL` and lists the pages it finds links to. Redirects, downloads, broken pages, private ones (`/login`, `/admin`...) and pages with `noindex` are left out. If the site doesn't answer, the old sitemap stays. The links it finds broken go into `storage/app/broken-links.json`, for `health`. The command is the project's own: change `belongs()` to leave out more.

`health` has three checks for this:

**`sitemap-job`: is it kept up to date?** It fails when no job in Laravel's schedule makes the sitemap, or it is over a week old (`'sitemap_days'`), so the job doesn't run. It warns when the package isn't installed, or hasn't made a sitemap yet.

**`sitemap`: is what's in it right?** It fails when there is no sitemap, or it lists addresses on another domain (a wrong `APP_URL`), the same one twice, private pages, `/up` (Laravel's health page), pages `robots.txt` shuts out, or more than 50000. It warns when `robots.txt` is missing, doesn't name the sitemap or shuts every search engine out.

**`broken-links`** fails when a page of the site links to an address on it that doesn't work. It knows from the nightly job, which visits every page it can reach, and from visitors who ran into one in the last day (Caddy only). Each is tried again first, so a repair shows at once. A page that needs a login isn't broken. `composer server links website` looks at everything now, pictures and scripts too.

**A site that makes its own sitemap** says so. What is in it is still checked, and `broken-links` only knows what visitors ran into:

```bash
composer server excuse --check=sitemap-job --until=forever --reason="the site makes its own sitemap"
```

A site behind a password (`BASIC_AUTH`) isn't asked for the package: search engines can't see it.

## Hardening

`setup` makes these settings with the base, and `health` (`hardening`) warns when one is missing. They come from the [CIS list for Ubuntu](https://www.cisecurity.org/benchmark/ubuntu_linux/).

| | What | Where |
|---|---|---|
| SSH | no graphical forwarding (X11) or agent forwarding, 60 seconds to log in, dead connections closed after about 2 minutes, only root can read `sshd_config`, no checksums with SHA-1 or 64 bits | `/etc/ssh/sshd_config.d/01-server-kit-hardening.conf` |
| Network | the server doesn't send redirects, nor takes them from its gateways: only routers need that | `/etc/sysctl.d/90-server-kit.conf` |
| Network | SYN cookies, no routes from others or chosen by the sender, a check on where traffic comes from, and a line in the log for impossible addresses | the same file; for the log also `/etc/ufw/sysctl.conf`, where Ubuntu's firewall switches it off when it starts |
| Kernel | programs get random places in memory, can't see the kernel's addresses and messages or read each other's memory, and only root loads programs into the kernel (BPF), which are protected against abuse. Links and files in shared folders are protected | the same file |
| Crash dumps | off, with Ubuntu's crash reports (`apport`): a dump can hold passwords from memory | the same file |
| Kernel modules | file systems and protocols a server doesn't use can't be loaded. On a virtual server also USB storage and FireWire. One that is in use is left alone | `/etc/modprobe.d/server-kit.conf` |
| Cron files | only root can read `/etc/crontab` and `/etc/cron.*` | |
| Shared memory | no programs can be started from `/dev/shm`, where programs share data and everyone may write | `/etc/fstab` |

Ubuntu already has most of the kernel's and the second row's settings. `setup` writes only those that are too loose, so stricter ones of your own stay. When a file that is read later sets one too, `setup` names it. Without agent forwarding, `ssh -A` no longer lends your keys to the server: `git pull` there needs a key of its own, as `deploy` makes. Two things are left alone because servers need them: passing traffic on between networks (Docker, VPNs), and programs making their own sandboxes (Chrome).

An existing server gets them the next time you run setup. Only this, without updates:

```bash
composer server setup --server=website --only=base --no-upgrade
```

The SSH settings are tested before they take effect. Then a new login is tried, and they are taken back if it fails. `/etc/fstab` is only replaced when the new one passes its check (`findmnt --verify`), and a line of your own for `/dev/shm` is left alone. Services that were running already with a private view of the disks may follow at their next restart.

**This doesn't make a server CIS compliant.** Left out on purpose: a password for sudo (server-kit needs sudo without one), SSH tunnels switched off (people use them for the database), at most 4 login attempts (fail2ban does that), separate partitions, `auditd` and AIDE.

## Who and what can get in

Two checks look for a way in that nobody meant to leave open.

**`listening`** reads which programs wait for connections from outside, and compares them with the ports your firewall settings open. It warns about a program that only the firewall keeps private (a database on all addresses, say), and fails for another program than expected on the SSH or web ports, and for a port Docker opened around the firewall. What listens on the server itself only (`127.0.0.1`) is fine.

**IPv6:** many cloud servers have a public IPv6 address, whether you use it or not. `firewall` fails when the server has one and the firewall doesn't cover it, because everything that listens would be open there. Your site doesn't need IPv6: with only an A record for your domain, all visitors come over IPv4, and there is one way in to look after. An IPv6 record (AAAA) is fine when it is one of the server's own addresses. `dns` warns about any other. server-kit doesn't test whether your site answers over IPv6.

**`accounts`** reads who can log in. It fails for a second root or an empty password, and warns about any login besides server-kit's own user. Cloud servers often come with one (`ubuntu`, `debian`) that has your first key and may become root: a key you remove from the admin user would still work there. To turn it off:

```bash
composer server user --server=website --disable=ubuntu
```

It says how that account can log in, when it was made, its last login, and what it runs, tests a new login as your admin user, and asks. Nothing is deleted: the account expires and gets no shell, so neither its key nor a password lets anyone in. Its cron jobs stop, programs it runs keep running. To turn it on again, as it was:

```bash
composer server user --server=website --enable=ubuntu
```

It refuses accounts you need: the user server-kit logs in as, the admin user, the one your app runs as, `root`, accounts of the system or a program, and logins in `security.logins`. Deleting an account is left to you, because that can't be undone.

A login that should be there goes in `config/server-kit.php`:

```php
'security' => ['logins' => ['anna']],
```

**`apparmor`** reads whether Ubuntu's AppArmor is on. It limits what a program may do, even as root, so a break-in into that program gets no further than its rules. The check fails when it is off, and warns about a running program that has rules but doesn't follow them: they were switched off, only report, or were loaded after it started. **Most programs have no rules, also Caddy, PHP and SSH.** That is how Ubuntu comes, so it is no warning. A Raspberry Pi with AppArmor off is skipped: Raspberry Pi OS comes that way.

**`root-programs`** looks at every disk of the server for programs with extra rights: they run as root, or another user, for everyone, as `sudo` does. It fails for one that no package installed, that differs from what its package installed, or that packages don't give such rights (`bash`, say). It is what someone who broke in often leaves behind to become root again. Container images are left out, and rights given another way (Linux capabilities) are not looked at. A program of your own that needs extra rights goes in `config/server-kit.php`:

```php
'security' => ['root_programs' => ['/usr/local/bin/backup']],
```

**`permissions`** fails when others can read the password hashes or the server's own SSH keys, or can change user lists, `sudo` rules, SSH settings or login keys. It warns about files and folders everyone may change, and files no user owns. The two checks share one search of the disks.

**`package-sources`** looks at where the server gets its software. A package's scripts run as root, and updates install by themselves, so whoever controls a source can become root. It fails for a source whose signature isn't checked, for `apt` set to accept unsigned packages, and when others can change the list of sources or the keys. It warns about a source server-kit doesn't know, and about a vendor's key that is trusted for every source. Known are Ubuntu, Debian, Raspberry Pi, DigitalOcean's own, and those of the software in `SERVER_KIT_n_SOFTWARE`. Your own go in `config/server-kit.php`:

```php
'security' => ['package_sources' => ['packages.example.com']],
```

An `http://` address is fine by itself: the signature shows that a package wasn't changed on the way. Packages installed by hand from a file, and software from Composer, npm, pip or snap, are not looked at.

Someone who is root on your server can hide from these checks. They show what was left open, they don't prove that nobody got in.

## Swap

Swap is disk space the server uses when its memory runs out. Without it, Linux stops a program to free memory, often the database. It is a safety net for a short peak (`composer install`, a system update), not a replacement for memory: disk is much slower.

`setup` makes `/swapfile` with the base when the server has no swap yet:

- **Size:** as much as the memory, at least 1 GB and at most 2 GB, and never more than a tenth of the free disk space. If that leaves less than 1 GB, it makes none and says so.
- **Settings:** only root can read it, it is back after a reboot, and it is used only when memory runs short (`vm.swappiness = 10`).
- **Left alone:** swap that is already there keeps its size. A Raspberry Pi gets compressed swap in memory (zram) instead, because a swap file wears out the SD card.

Another size, in `config/server-kit.php`:

```php
'standards' => ['resources' => ['swap' => '4G']],   // or false for none
```

It counts when the file is made. To change the size of one that is there, remove it first, at a quiet moment (it needs enough free memory for what is in it), then run setup:

```bash
composer server run --server=website -- "sudo swapoff /swapfile && sudo rm /swapfile"
```

```bash
composer server setup --server=website --only=base --no-upgrade
```

`health` (`swap`) says `Healthy usage` when nothing is wrong, or `Healthy so far` on the first day after a reboot. Used swap alone is fine: Linux parks data there that nobody needs. It counts how long programs have waited for memory since the last reboot (`--details` shows it), so you see a shortage at night too. It warns when that is 1% of the time or more (about 15 minutes a day, counted once the server has been up for a day), when it was 10% or more of the last 5 minutes, and when Linux stopped a program for lack of memory in the last 7 days. Those mean the server needs more memory, not more swap.

What was in memory, passwords too, can end up in the swap file, and a snapshot of the whole server includes it.

## Where people report a security problem

```bash
composer server security-txt --server=website --contact=/contact
```

Gives a Laravel site a `/.well-known/security.txt` ([the standard](https://www.rfc-editor.org/rfc/rfc9116)): someone who finds a security problem looks there for how to tell you. `--contact` is a page of the site, a full `https://` address, or an email address (which everyone can then read, also who sends spam). It is kept in `.env`:

```dotenv
SERVER_KIT_1_SECURITY_CONTACT=/contact
```

- **It asks every time,** with the contact in `.env` filled in: Enter keeps it. Not with `--contact`, nor with `-n` or `--yes`, which use the one in `.env`.
- **No contact, no file.** The page must work: one that is gone or needs a login is refused, and nothing changes.
- **It is made on the server,** not in your project, and is valid for 360 days. Every deploy renews it, unless its contact page doesn't work: then deploy says so and leaves the old file.
- **A `security.txt` in your project wins.** server-kit leaves it as it is, and only checks it.

`health` (`security-txt`) reads the file from outside, opens the page it names, and shows on every run where reports go:

```
  website
            ✓ security-txt    reports go to https://example.com/contact, valid until Dec 22, 2027
```

| It finds | Result |
|---|---|
| no file; it ends within 30 days; `.env` names another contact than the file | warning |
| the contact page is gone, broken or needs a login; the file has ended, or has no contact or no end date | failure |

An email address is `(not tested)`: only sending mail would show that it works. A site without a domain or https, or behind a password, isn't checked.

### Does a message arrive?

A form that opens can still lose every message, when the mail behind it is broken. Only you can find out, so server-kit asks:

```bash
composer server security-txt --server=website --test
```

It names the contact in your live `security.txt`. Send a message there, and answer when you have looked: `y` or `n` is saved with today's date, Enter saves nothing. The answer is kept on the server, so every computer sees the same one. It can't be answered with `-n` or `--yes`.

| `health` (`contact-test`) | Result |
|---|---|
| never tested, last tested more than 30 days ago, or the contact changed since | warning |
| the last message did not arrive | failure |

Another number of days, for all servers, in `.env`: `SERVER_KIT_CONTACT_TEST_DAYS=60`.

## Safety

- **Two users.** server-kit logs in as `admin` (sudo, your keys). The app runs as `deploy` (no sudo, no SSH login), so a bad package can't reach root.
- **No copy of `.env` left behind.** Every deploy and rollback deletes the copies of `.env` editors leave (vim's `.env.swp`, nano's `.env.save`, `.env~`...) from the app's folder, and says so when one is in your repository. `.env.bak`, `.env.old` and `.env.backup` stay: someone made those on purpose.
- **No copy of `.env` in git.** `deploy` adds the lines your `.gitignore` lacks for `.env` and all those copies, and says which. `health` (`leaked-secrets`) tells you when your GitHub project leaks credentials: a copy that was pushed, even if deleted since, with a secret your `.env` still uses. It asks GitHub, without logging in, whether the project is public (✗) or private (!). It names the settings, never their values, and compares with the `.env` on this computer, not the server's.
- **No copy of `.env` on the server.** `leaked-secrets` also names those in the app's folder, and checks that the website doesn't hand one out. It says `none` and how many checks it made, or lists the files. What an editor left is deleted by the next deploy, or by the command it shows.
- **You can't lock yourself out.** `user` and `setup` test a fresh login before keeping any SSH or firewall change, and undo it if it fails. Add a backup key (`composer server key production --add=~/.ssh/backup_ed25519.pub`); `health` warns until you do. If SSH fails anyway: see [If you are locked out](../README.md#if-you-are-locked-out).
- **Login alerts.** A message through [ntfy](https://ntfy.sh) when root or admin logs in, or a login fails. `composer server alerts --test` proves it works.

## The selftest

Before a release, test server-kit on a brand-new server and a test domain, from any project:

```bash
composer server selftest test --domain=test.example.com
```

It deploys its own test app ([server-kit-testapp](https://github.com/PaulBonnette/server-kit-testapp): Laravel, Filament, a login, uploads), not your project, then checks setup, deploy, logins and uploads, most other commands, and finally the logs and files for security problems. It never runs on a server marked production, and stops before changing anything unless the server is brand-new and the domain points at it. See [TESTING.md](../TESTING.md).

## Development

```bash
composer install
composer test
```

## Backup vault (type `sftp-backup`)

`app` is `vault`; services `ssh` (22/tcp from `admin`) and `vault` (2222/tcp from `backup-sources`: the hosts of the servers whose `SERVER_KIT_n_BACKUP_TO` names it). Setup installs `/usr/local/sbin/server-kit-vault`, `/etc/server-kit/vault.conf`, four systemd timers (`server-kit-vault-ingest` every minute, `-rotate` 04:30, `-alert` hourly, `-restore` 05:30 for sources due) and `/etc/ssh/sshd_config.d/90-server-kit-vault.conf` (a `backupclients` group chrooted to `/srv/vault/clients/bk-NAME`, `internal-sftp -P remove,rmdir,rename,posix-rename,symlink,link`, keys in `/srv/vault/keys/bk-NAME` that the source can't change). Sealed backups are in `/srv/vault/store/NAME`, root only. Settings: `vault.retention` (daily 7, weekly 4, monthly 12, yearly 5), `vault.quota_mb` (5000 per source), `vault.max_age_hours` (26).

`SERVER_KIT_n_PROVIDER` names a server's hosting platform; the **platform** check (on vaults and on servers with `BACKUP_TO`) reads it from the server's DMI (`sys_vendor`, `product_name`, the chassis tag for Azure, a Pi's model) when .env doesn't say, warns when .env and the firmware disagree, and fails a vault on the same platform as a source.

Health runs the usual server checks and **vault**: the four timers are active, and for each source its newest backup is under `max_age_hours` old, the last restore check did not fail, it is under 90% of its quota and its last upload was not refused; a source named in `BACKUP_TO` that was never let in (`composer server vault --add`) is a warning.

## A plain http site that redirects to https

At the end of deploy, a site served as plain http that answers with a redirect to https is reported: `answers 301 and sends visitors to https://…, even though this site is plain http.` Deploy then looks, read-only, for what does it: `APP_URL=https` in the app's `.env`, `forceScheme(` or `forceHttps(` in the app, and Caddy or nginx files naming the domain with a redirect to https. What it finds is listed as `Found: 1) …`. When it finds nothing, it says it may be caused by the application forwarding, a left-over Caddy or nginx file, or browser caching, and doesn't claim one.

## Final checks

The last thing deploy does for a Laravel server, under the heading `Final checks`:

- the web server (Caddy or nginx), PHP-FPM and Redis (when the app uses it on this server) are running;
- the app's database answers to the login in its `.env` (PostgreSQL, MySQL or MariaDB on this server; SQLite: the file is there);
- the site answers, with its status and time;
- the https certificate is valid, who issued it and how many days are left (a warning under 14);
- the port that forwards to https (`:80,443` in the URL) really does send visitors there;
- the domain has an A record (`no valid A record` is a failure), and a domain that points at a private address with no DNS provider gets the warning last.

A Raspberry Pi gets its own `Final checks`: each program deploy registered is running (a long-running one that has restarted 3 times or more is a warning), each timer is waiting for its next run, the last run of each timed program succeeded, the clock is synchronized (a Pi has none of its own), and a `pi-python-http` page answers.

A line that fails shows the command that fixes it right under it. Any failure ends deploy with a failing exit code; only the site not answering also rolls back.

## How the output reads

Every command prints in sections: a bold heading with `▸` in front, and under it every line indented two spaces, each with a mark that says at a glance how it went:

| Mark | Colour | Meaning |
|---|---|---|
| `✓` | green | good: done, or checked and fine |
| `!` | yellow | warning: look at it, but it didn't stop anything |
| `✗` | red | failure: it needs fixing |
| `✓` | magenta | excused: a health check that doesn't pass, and you said why that is all right ([excuses](#excuse-a-check-and-say-why)) |
| `?` | yellow | a question: it waits for your answer |
| `?` | cyan | in `health`, under a server it can't reach: what may be the case, and what to do then |
| `☞` | cyan | something to remember, after `setup` and `user` |
| `…` | gray | in progress |

The command that fixes a `!` or `✗` is on the line under it, indented one level more. There are no `INFO`, `WARN` or `ERROR` badges. The `health` table keeps its own layout, also at the end of `setup`: each group's name is on a line above its checks.

A server `health` can't reach has one line that says what is wrong, and under it what may be the case. Which one it is, only you can tell:

```
✗ Unreachable Server "pi" · admin@192.168.1.51
  access
            ✗ connect         No route to host (port 22)
              ? Switched off  check that it's on, and on your network
              ? New address   composer server edit pi --host=NEW-ADDRESS
              ? Locked out    https://github.com/PaulBonnette/server-kit#if-you-are-locked-out
```

When it says that the server's SSH host key changed and you didn't rebuild the server, don't connect: another machine may be answering at that address.

Dates and times are in your computer's time zone, whatever your Laravel project uses.
