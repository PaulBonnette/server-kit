# Changelog

What changed in each version, and what to do about it. Versions follow [Semantic Versioning](https://semver.org): below 1.0, a new middle number (0.1 to 0.2) can rename or remove things, and a new last number (0.1.0 to 0.1.1) can't. `composer update` stays within the middle number.

## 0.3.0 - 2027-01-01

To update: `composer require --dev paulbonnette/server-kit:^0.3` (`composer update` stays within 0.2). Nothing changes for your sites.

- **New command `composer server redis`:** moves a Laravel site's queues, cache and sessions from its database to Valkey (which works like Redis), and back. It installs Valkey from Ubuntu, closed to everyone outside the server and with a password, tries the app with the new settings before it changes anything, and goes back by itself when the site stops answering. The cache it moves to starts empty. In `.env`: `SERVER_KIT_n_REDIS=valkey` and `SERVER_KIT_n_REDIS_FOR=queue,cache`.
- **New check `redis`,** for sites that use Valkey: it runs, takes the app's password, answers nobody outside, and isn't full.
- **`queue-wait` reads queues in Valkey and Redis too.**
- `selftest` runs one site on Valkey, and switches another to it and back.

## 0.2.2 - 2026-12-31

Nothing to do when you update: `composer update paulbonnette/server-kit`.

- **New check `queue-wait`:** warns when jobs have waited over 10 minutes, and names the queue. It finds a queue that no worker serves, workers that can't keep up, and a site that has jobs but no worker. Queues in the database only. The limit is `'queue_max_wait'` under `app`.
- **Several apps on one server:** `queue`, `scheduler` and `preflight` look at this app's own workers and scheduler only. Another site's workers could hide that this one's had stopped. **You may see a new failure** when that was so.
- **`edit --user` with several sites on one server** names the other sites and asks to change their login too, so after a rebuild one command puts them all back to root. Before, the others kept the old user and server-kit stopped, because the entries disagreed. `selftest` saves the new login for all of them too.
- `selftest` checks that the scheduler and two queues really run, on every site and after a reboot. It turns off the cloud's own login, and excuses what a test site doesn't need.

## 0.2.1 - 2026-12-31

Nothing to do when you update: `composer update paulbonnette/server-kit`.

- **On [Packagist](https://packagist.org/packages/paulbonnette/server-kit):** `composer require --dev paulbonnette/server-kit` is all it takes. You can remove server-kit's lines under `repositories` in your `composer.json`.
- **MySQL and MariaDB on one server are refused:** Ubuntu would remove one to install the other, and the sites that use it would stop. server-kit says so when it reads `.env`, and setup looks on the server first.
- **The first deploy of a Laravel project from a folder** (`SERVER_KIT_n_SOURCE=~/my-project`) works: it stopped at `composer install`, because `bootstrap/cache` wasn't there.
- **Setting up a second site no longer renames the server:** its hostname stays the name of the first site in `.env`.
- **A site whose port is blocked outside the server:** `health` and `deploy` say so, and where to open it, instead of a cURL error. When a site doesn't answer, `leaked-secrets` and `sitemap` point at the `http` check.
- `listening` no longer warns about Caddy's HTTP/3 (udp) for a site on another port than 443.
- **`root-programs` and `permissions` just after a restart:** the search of the disks may take 60 seconds instead of 40, what it found by then counts, and it says that time ran out. It said "could not read the files".
- **One project twice on a server:** the guide and an error message still named `SERVER_KIT_n_PATH`, a setting that is gone. They now say what works: clone the project into a folder with another name and make that the source.
- `selftest` also tests MySQL and PostgreSQL, each with a site of its own on another port of the same server.
- `selftest` saves the test server's new login in the `.env` that lists the server. Run from a folder that manages other projects' servers (`SERVER_KIT_PROJECTS`), it left that `.env` on `root`.

## 0.2.0 - 2026-12-30

### What to do when you update

- **Run setup's base once on every server you have:** `composer server setup --server=NAME --only=base --no-upgrade`. Until then `health` warns about `hardening`, and about `swap` when there is none. `ssh -A` no longer lends your keys to the server after it.
- **`health --warn` is now `--status=warn,fail`, and `--category` is now `--group`.** The old ones say what to type instead. Change them in your cron jobs and scripts.
- **Expect new warnings and failures:** `health` has new checks, listed below. Each says how to fix it or how to excuse it.
- **`composer server excuse --as=normal` is now `--remove`.**
- **`SERVER_KIT_n_ROLE`,** an old setting, is gone: delete that line.

### Safer servers

- **Hardening:** setup's base makes small settings from the CIS list for Ubuntu that a web server can have without anyone noticing, and the new check `hardening` warns when one is missing. They cover SSH (no graphical or agent forwarding, dead connections are closed), the network, the kernel, crash dumps, unused drivers, cron files and shared memory (`/dev/shm`). Settings of your own that are stricter stay. See [Hardening](docs/REFERENCE.md#hardening), and [a fresh server, before and after](README.md#a-fresh-server-before-and-after).
- **New check `package-sources`:** is every place the server gets software from (apt) signed, and one you meant to add? Your own go in `security.package_sources`.
- **New check `root-programs`:** programs that run as root for everyone and are from no package, were changed, or shouldn't have such rights. Your own go in `security.root_programs`.
- **New check `permissions`:** password hashes and SSH keys others can read, login settings others can change, files anyone may change, and files nobody owns.
- **New check `apparmor`:** is Ubuntu's AppArmor on, and do the running programs that have rules follow them?
- **Two checks for a way in nobody meant to leave open:** `listening` (programs others can reach that your firewall settings don't mention) and `accounts` (a second root, an empty password, or another login, such as a cloud server's `ubuntu`; `security.logins` for the ones that belong there).
- **New check and command: `security-txt`.** `composer server security-txt --server=NAME --contact=/contact` gives a site a `security.txt`, which says where people can report a security problem. The contact is `SERVER_KIT_n_SECURITY_CONTACT` in `.env`, and every deploy renews the file. `health` warns when there is none, fails when the page it names doesn't work, and always shows where reports go.
- **New check `contact-test`:** when did a test message to the contact in your `security.txt` last arrive? `composer server security-txt --server=NAME --test` asks you and saves the answer. `health` warns when that is over 30 days ago (`SERVER_KIT_CONTACT_TEST_DAYS`) or never, so every site with a `security.txt` starts with a warning, and fails when the message didn't arrive.
- **IPv6 isn't left open by accident:** `firewall` fails when a server has a public IPv6 address that the firewall doesn't cover. `dns` no longer warns about an IPv6 record that is the server's own.
- **`composer server user --server=NAME --disable=ubuntu`** turns off a login you don't use, such as the one a cloud server comes with; `--enable` turns it on again. It says what the account can do, tests your own login first, asks, and deletes nothing. It refuses the accounts you, your app or the system need.
- **Swap:** setup's base makes a swap file when the server has none (1 to 2 GB, `standards.resources.swap` for another size or `false` for none), and the new check `swap` warns when there is none, when it won't last, or when the server is short of memory: now, or since the last reboot.

### Easier to use, and fixes

- For another project's server, where server-kit isn't installed in that project: `setup`, `deploy`, `sitemap` and `backups` only say so when the project has a `config/server-kit.php` that is left out now.
- **No `INFO` and `WARN` labels any more:** every server-kit command shows a green `✓` or a yellow `!` instead. Your project's other artisan commands look as before.
- **`setup` ends shorter:** its checks look like those of `health`, with the same line that sums them up, and what to remember for the day SSH doesn't let you in is on a line of its own. It mentions a backup key only when a single key gets in. `user` ends the same way.
- **`health` is about a third faster for one server:** four checks run at the same time on the server, with a low priority so your site goes first, and the checks from your computer run next to them. Nothing is cached: every result is fresh.
- **`health --status=warn,fail`** shows only the checks with these results: `ok`, `warn`, `fail`, `skip` or `excused`. **`--not-status=ok`** does the opposite: everything but these. With `--list` it shows only the servers that have such a check. It replaces `--warn`, which now tells you what to type; `--warn` also showed excused checks, as `--not-status=ok,skip` does. Change it in your cron jobs and scripts.
- **`health` ends with how many checks passed:** `✓ 37 checks passed, 1 excused in 7.5s on Dec 30, 2026`
- **`health --group=NAME`** checks one group, by the name `health` shows: `system`, `updates`, `access`, `software`, `app` or `website`. It replaces `--category`, which used other names and now tells you what to type.
- **`health` lists the checks by name within each group.** The groups keep their order: system, updates, access, software, app, website.
- **`Fix` lines work where you read them:** for another project's server (`SERVER_KIT_PROJECTS`), a command that must run in that project starts with `cd ~/shop &&`.
- **`composer server COMMAND --help`** shows that command's own help (`-h`, `-?` and `composer server help COMMAND` do too). It used to show Composer's page about `composer server`.
- **Remove an excuse with `--remove`** (was `--as=normal`): `composer server excuse --server=NAME --check=CHECK --remove`. Without `--check` it lists what is excused. The help starts with examples.
- **`scheduler` and `queue`** no longer count a script that only mentions them as a running one.
- **`health` says under each problem how to excuse it,** with the whole command: under every `Fix`, also to change an excuse or renew one that ended. Its last line is shorter, and a command only has a comment when it tells you something you need for that problem.
- **Long questions are easier to read:** over 60 characters, the answer goes on a line of its own.
- **`-n` works:** `composer server COMMAND -n` no longer stops to ask something. It doesn't mean yes: a command that needs one says which option to add.
- The AI instructions say what is yours to decide: an excuse, a changed SSH host key, a server that can't be reached, a mistake in `.env`. Have them already? `composer server skill --force` writes the new ones (add `--tier=` if yours isn't the middle level).
- The `deployed` check says it shorter: `402eb62, latest on main`.
- `health` shows a server it can't reach like any other problem: what is wrong on one line, then what may be the case and what to do about it, a line each with a `?`. `--list` says it in a few words.
- Dates and times are in your computer's time zone, and an excuse ends on your day. They were in the project's, which is UTC in most Laravel projects: in the evening in America, health said it was tomorrow.
- A mistake in `.env`, here or in a folder `SERVER_KIT_PROJECTS` lists, is told first. When no server could be read because of it, server-kit asked for a first server instead.
- The notice now says that server-kit is in beta. The comment in `.env` changes with it, the next time server-kit writes there.
- `health` ends with the command that excuses a problem, and `backups` and `sitemap` offer "Excuse the error" as a choice.
- `composer server excuse` asks until when, and says less. No end date is now `--until=forever`; `never` still works.
- `health` puts each group's name on a line of its own, with `alias` and `type` under `system`.
- `composer server version` says which server-kit is installed, and `composer server` alone starts with it. (`composer server --version` can't: Composer answers that itself.)
- An excused check takes one line in `health`: `✓ backups  Excused: your reason  (until 2027-01-26)`, in magenta, a colour used only for excuses. What the check found is in `--details`.
- A project that schedules its own backup is told that server-kit can't check it, instead of "there are no backups".

## 0.1.1 - 2026-12-26

- `composer server vault --add=NAME --from=ADDRESS` works for a source that isn't in this project's `.env`. It always stopped with "No server named NAME".

## 0.1.0 - 2026-12-26

The first version. server-kit is still a work in progress: don't rely on it for servers you care about yet.

**What it does**

- **Sets up** Ubuntu 26.04 servers (Debian 13 on a Raspberry Pi) for Laravel behind Caddy or nginx, for Python on a Raspberry Pi, and as a backup vault: users, SSH, firewall, updates, fail2ban, certificates.
- **Deploys** a project from git or a folder, once PHPStan, Pint and its tests pass, and goes back to the previous deploy when the site breaks and no migration ran.
- **Checks** servers with `composer server health`: every problem in plain words, with the command that fixes it.
- **The rest:** backups with test restores, visitor stats, broken links, a nightly sitemap, login alerts, software recipes, and a skill file for AI agents.

**If you used `dev-main` before 0.1.0**

- `composer server fix` is gone: `health` shows the command for each problem.
- The check `leaks` is now `leaked-secrets`. The nightly sitemap job has a check of its own, `sitemap-job`.
- No setting hides a check any more. Removed from `config/server-kit.php`: `checks.skip`, `security.fail2ban`, `security.unattended_upgrades`, `security.min_keys`, `app.scheduler`, `app.sitemap_package` and `standards.composer`. Say why a check may fail instead: `composer server excuse --check=NAME --reason="why"`.
- A `SERVER_KIT_` name in `.env` that server-kit doesn't have stops every command, with the nearest right name.
- To move from `dev-main`: `composer require --dev paulbonnette/server-kit`
