# server-kit

**AI can pierce a hole in your website's security in seconds. You need the tools to know your site is locked down AI-tight.**

server-kit sets up your servers securely, puts your project on them, and tells you in plain words what's wrong and the command that fixes it. Laravel on Ubuntu, Python on a Raspberry Pi.

> [!WARNING]
> **Work in progress. Do not use this yet.** Commands, config and behaviour will change without notice. Don't rely on it to tell you a server is secure, and don't point it at servers you care about. [MIT license](LICENSE): **no warranty of any kind**.

## Why it matters

**In the age of AI, you can't afford a mistake.** Every server has to get all of this right, and keep it right:

- **Patched:** updates installed, and the server restarted when they need it.
- **Permissions:** the app can write only what it has to, and only the right users can read your `.env`.
- **Locked doors:** key-only logins, no root, a firewall that opens only what you use.
- **Nothing private on show:** no `.env`, database, backup or debug page anyone can fetch.

server-kit sets these up and checks them. AI can set up a server too, but one mistake and your server is hacked.

An AI answers from scratch every time. It can give you a command that works and still leaves a door open, and you only find out if you know what to look for. server-kit does it the same way every time, then checks the server itself instead of trusting that it went well.

- **Bots never stop.** They try every server on the internet for every mistake, all day: a password login, a readable `.env`, a debug page, a missed update.
- **Mistakes are quiet.** The site loads, the sensor reads, and nobody notices that updates stopped or data isn't arriving.
- **You can't check what you don't know.** More people ship apps than ever, many without ever having run a server. server-kit knows the list, and checks it whenever you ask.
- **You can't easily lock yourself out.** A new login or firewall rule is tested first, and undone if it fails.

**Use your AI with it.** Every problem comes with plain words and the command that fixes it, and `--json` lets an assistant read the results. The AI helps, server-kit checks, you decide.

It works over plain SSH with your own keys. No server-kit agent runs on your servers, there is no account to sign up for, and your list of servers stays in `.env` on your computer.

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

The servers below are made up: a shop, a blog, a test copy and a Raspberry Pi in a greenhouse.

**What do I have?** (`composer server list`, instant)

```
Server      Domain            Address             Tags             Ports   Type            Path
shop        shop.example.com  admin@203.0.113.10  web, production  22 443  laravel-caddy   /var/www/shop
blog        blog.example.com  admin@203.0.113.11  web              22 443  laravel-caddy   /var/www/blog
staging     test.example.com  admin@203.0.113.12  test             22 443  laravel-caddy   /var/www/shop
greenhouse  no domain         admin@192.168.1.50  sensors          22 80   pi-python-http  /srv/apps/greenhouse
```

**Is everything all right?** (`composer server health --list`)

```
Server      Domain            Address             Tags             Open ports  Pass  Warn  Fail
shop        shop.example.com  admin@203.0.113.10  web, production  22 443      31
blog        blog.example.com  admin@203.0.113.11  web              22 443      29    2
staging     test.example.com  admin@203.0.113.12  test             22 443      27    2     2
greenhouse  no domain         admin@192.168.1.50  sensors          22 80       20

2 healthy · 1 with warnings · 1 failing
The details, and how to fix each problem: composer server health --server=staging,blog
```

**Ports** are what your config opens; **Open ports** are what the server's firewall has open now. In a terminal, white is open to anyone and gray only to your addresses.

**What's wrong, and how do I fix it?** (`composer server health --server=staging`, shortened)

```
✗ staging admin@203.0.113.12 · laravel-caddy  27 ok · 2 warnings · 2 failed
  ...
  access    ✗ firewall      SSH (22/tcp) is open to everyone
                            → Allow SSH only from your addresses: composer server setup --server=staging --no-upgrade
  ...
  app       ✗ app-env       APP_DEBUG is on: error pages show secrets
                            → Edit it: composer server env --server=staging  (it rebuilds the config cache after a change)
            ! deployed      out of date: a1b2c3d is 3 commits behind main on origin (e4f5a6b)
                            → Deploy it: composer server deploy staging
  ...
```

## What you get

| | |
|---|---|
| **A locked-down server** | key-only SSH, no root login, firewall, fail2ban, automatic security updates, a message on your phone when someone logs in |
| **A working app** | web server with HTTPS, PHP, Composer, database, queue workers, scheduler; or Python with its services and timers |
| **One-command deploys** | from git or a folder; your front end is built on your computer |
| **A health check** | updates, access, services, the app's settings, DNS, certificate, private files that are public, broken links |
| **Visitor numbers** | from the server's own log: nothing added to your pages, nothing sent to another company |
| **Raspberry Pi** | the same care for sensors and gadgets, plus temperature, power and SD card checks |

## Install

The package isn't on Packagist yet. In your Laravel project's `composer.json`:

```json
"repositories": [{ "type": "vcs", "url": "https://github.com/PaulBonnette/server-kit" }]
```

```bash
composer require --dev paulbonnette/server-kit:dev-main
```

Allow the plugin when Composer asks: it adds `composer server`. You need `ssh` where you run it (on the host, not inside Sail).

## A new server, start to finish

Make an **Ubuntu 26.04** cloud server that root logs in to with your SSH key, then:

```bash
composer server add
```

```bash
composer server setup shop
```

```bash
composer server deploy shop
```

```bash
composer server health
```

`add` asks for the address, a name and a type. `setup` asks before each part and is safe to run again. Point your domain at the server and the HTTPS certificate arrives by itself.

**A Raspberry Pi** is the same three steps, with type `pi-python` (or `pi-python-http` for a web page). It needs Debian 13 (trixie), 64-bit: the current 64-bit Raspberry Pi OS. See [Raspberry Pi](docs/REFERENCE.md#raspberry-pi-pi-python).

## Every day

```bash
composer server health --list
```

| Command | What it does |
|---|---|
| `health` | checks everything; `--list`, `--warn`, `--security`; exits 1 on a failure, so cron or CI can run it |
| `list`, `info` | your servers; what's on each one |
| `deploy`, `branch` | put the project on a server; choose its branch |
| `env`, `cache` | edit a server's `.env` (Laravel or Python); rebuild Laravel's config cache |
| `ssh`, `run` | a shell on a server; one command on several at once |
| `stats`, `links` | visitors; does every link work |
| `add`, `edit`, `user`, `setup` | add or change a server and prepare it |
| `key`, `access`, `alerts` | backup keys; test that you can log in; phone alerts |
| `config`, `selftest` | change a standard; test server-kit on a brand-new server |

Each is `composer server <command>`. Name a server, a tag, a list (`shop,blog`) or `all`.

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
```

Keep `.env` out of git. **Several projects?** Let one folder see them all, with each server still written in one place:

```dotenv
SERVER_KIT_PROJECTS=~/shop,~/blog,greenhouse
```


## If you are locked out

- **Another key.** Add a backup key before you need one: `composer server key --server=NAME --add=~/.ssh/backup_ed25519.pub`, and keep its private half somewhere that is not this computer. `composer server access --server=NAME` checks that your way in still works; run it now and then.
- **A cloud server.** Use your provider's web console. On DigitalOcean that's the **Recovery Console**: it doesn't go through SSH or the firewall (the Droplet Console does, so the firewall can block it). It needs a password: set root's first with the droplet's *Reset root password*.
- **A Raspberry Pi.** Put the SD card in another computer and add your key to the admin user's `~/.ssh/authorized_keys`. A keyboard and screen can't log in: setup locks the first user's password and the admin user has none.
- **Your address changed** (SSH is allowed only from `SERVER_KIT_SSH_FROM`). From the console: `sudo ufw allow from <new IP> to any port 22 proto tcp`, then put the new address in `SERVER_KIT_SSH_FROM` in `.env`.

## More

- [Reference](docs/REFERENCE.md): every `.env` setting, the Raspberry Pi, several apps on one server, types and config, what health checks, safety.
- [Testing](TESTING.md): the unit tests and the selftest on a real server.

Planned: `laravel-nginx`, deploy rollback, and a central project that checks every server on a schedule.

## License

[MIT](LICENSE) © 2026 Paul Bonnette
