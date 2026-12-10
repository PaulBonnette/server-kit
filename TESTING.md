# Testing server-kit on a real server

A procedure you follow by hand, start to finish, on a brand-new DigitalOcean droplet. It proves that setup, deploy, HTTPS, logins, file uploads and file ownership all work, and that Laravel logs no errors. It needs no AI and no extra tools: only `composer server`, `ssh`, `curl`, `nc` and a browser.

It uses the test app, [server-kit-testapp](https://github.com/PaulBonnette/server-kit-testapp): Laravel 13, Filament 5, a login, public and private uploads, and `/selfcheck`, a page where PHP writes to everything the app writes to (database, session, cache, log, both disks, Livewire's upload folder, compiled views). `/selfcheck` returns `"ok": true`, or a 500 and the checks that failed.

Below, `test` is the server's name in `.env`, `203.0.113.9` its IP address and `test.example.com` its domain. Use your own.

For a quicker check without a domain, there's also `composer server selftest` (see the README).

## Once: get the test app

```bash
git clone https://github.com/PaulBonnette/server-kit-testapp ~/server-kit-testapp
```

```bash
cd ~/server-kit-testapp && composer install && cp .env.example .env && php artisan key:generate && npm install
```

server-kit is already in it (`require-dev`, `dev-main`). To test unreleased changes, run `composer update paulbonnette/server-kit` after pushing them, or point Composer at your local checkout:

```bash
composer config repositories.server-kit path ../server-kit && composer update paulbonnette/server-kit
```

(Don't commit that change to the test app.)

## Each run

Write ✓ or ✗ against every **Check**. Stop at the first ✗: that's the bug.

### 1. A fresh droplet

1. In DigitalOcean, rebuild the droplet (or make a new one): **Ubuntu 26.04**, with this PC's SSH key (`~/.ssh/id_ed25519.pub`).
2. Point the domain's A record at the droplet's IP.

**Check:** the domain points at the droplet.

```bash
dig +short test.example.com
```

**Check:** root logs in with your key. (After a rebuild the server has a new host key, so forget the old one first.)

```bash
ssh-keygen -R 203.0.113.9 && ssh-keygen -R test.example.com
```

```bash
ssh root@203.0.113.9 'grep VERSION_ID /etc/os-release'
```

It should print `VERSION_ID="26.04"`.

### 2. Add the server

The first time:

```bash
composer server add test --host=203.0.113.9 --user=root --type=laravel-caddy
```

On later runs it's already in `.env`. Set the login back to root and forget the old host key:

```bash
composer server edit test --user=root --forget-key
```

**Check:** `composer server list` shows `test`, its address and type.

### 3. Health on the new server

```bash
composer server health test
```

**Check:** it runs to the end and lists what a new server lacks (failures here are expected).

### 4. Setup

```bash
composer server setup test
```

Answer yes to each section. Setup makes the admin user first (root logins end), then base, app and firewall.

**Check:** setup ends without an error, and `.env` now has `SERVER_KIT_1_USER=admin`.

**Check:** root and passwords are refused, and admin works:

```bash
ssh -o BatchMode=yes root@203.0.113.9 true; echo "root: $?"
```

```bash
ssh -o PubkeyAuthentication=no -o PreferredAuthentications=password root@203.0.113.9 true; echo "password: $?"
```

```bash
ssh admin@203.0.113.9 'sudo -n true && echo admin ok'
```

The first two must fail (exit 255, "Permission denied"); the last prints `admin ok`.

**Check:** only the expected ports are open, from this PC:

```bash
for p in 22 80 443 3306 5432 6379 9000; do nc -z -w3 203.0.113.9 $p && echo "$p open" || echo "$p closed"; done
```

laravel-caddy: only 22 and 443 open. (laravel-nginx: 22, 80 and 443.)

### 5. Setup again

```bash
composer server setup test
```

**Check:** it says there's nothing to change in each section, and ends without an error.

### 6. Deploy

```bash
composer server deploy test
```

The first time it asks for the app folder (the default, `/var/www/server-kit-testapp`, is fine) and the domain (`test.example.com`), and gives the server a read-only deploy key for the repository.

**Check:** deploy ends with the site answering over HTTPS.

**Check:** the certificate is valid (curl refuses an invalid one) and the home page answers 200:

```bash
curl -sS -o /dev/null -w '%{http_code}\n' https://test.example.com/
```

**Check:** `/selfcheck` says `"ok":true` and `"user":"www-data"`:

```bash
curl -sS https://test.example.com/selfcheck
```

**Check:** private files aren't served. Each must be 403 or 404, never 200:

```bash
for u in /.env /.git/config /composer.json /storage/logs/laravel.log /../.env; do echo "$u $(curl -s -o /dev/null -w '%{http_code}' https://test.example.com$u)"; done
```

### 7. A login

Make the test login (use your own password, 12 characters or more):

```bash
composer server run test -- "cd /var/www/server-kit-testapp && printf %s 'choose-a-password' | sudo -u deploy php artisan testapp:user test@example.com"
```

**Check:** it prints `Login ready: test@example.com`.

In a browser, open `https://test.example.com/admin`.

**Check:** a wrong password shows "These credentials do not match our records", not an error page.

**Check:** the right password opens the dashboard.

### 8. Uploads

Make three test files on this PC:

```bash
head -c 100K /dev/urandom > ~/upload-100k.bin && head -c 10M /dev/urandom > ~/upload-10m.bin && head -c 60M /dev/urandom > ~/upload-60m.bin && head -c 70M /dev/urandom > ~/upload-70m.bin
```

In the panel, **Documents → New document**, three times: give it a title and put the same file in both **Public file** and **Private file**, once for each of the 100 KB, 10 MB and 60 MB files. Save each.

**Check:** each one saves, with no error under the fields and no error page.

**Check:** in the Documents list, the public file's link opens (downloads) the file.

**Check:** the private file's link downloads it while you're logged in.

**Check:** in a private browser window (logged out), the private link goes to the login page, and the public link still works.

**Check:** the 70 MB file is refused with a message under the field ("must not be greater than 65536 kilobytes"), not an error page.

### 9. File ownership

```bash
composer server run test -- "cd /var/www/server-kit-testapp && sudo ls -la storage/app/public/documents storage/app/private/documents storage/app/private/livewire-tmp storage/logs bootstrap/cache"
```

**Check:** every file and folder has the group `www-data` and none is owned by `root`. Folders have the setgid bit (`drwxrws---`), so new files keep the group; files are `-rw-rw----`. (Caddy reads the public files through the `www-data` group: the public link working in step 8 proves it.)

**Check:** `/selfcheck` still says `"ok":true`.

### 10. No errors

```bash
composer server run test -- "sudo grep -c -E '\.(ERROR|CRITICAL|ALERT|EMERGENCY)' /var/www/server-kit-testapp/storage/logs/laravel.log"
```

**Check:** it prints `0` (exit 1, "no matches", is also 0).

```bash
composer server run test -- "sudo journalctl -p err --since '-2h' --no-pager -u caddy -u 'php*-fpm' -u nginx"
```

**Check:** no errors (`-- No entries --`).

```bash
composer server run test -- "sudo grep -ri 'permission denied' /var/www/server-kit-testapp/storage/logs /var/log/caddy /var/log/nginx /var/log/php*-fpm.log 2>/dev/null | tail"
```

**Check:** nothing.

### 11. Deploy again

```bash
composer server deploy test
```

**Check:** it ends without an error, the site answers, and `/selfcheck` says `"ok":true`.

**Check:** in the panel, the three documents are still there and their files open.

**Check:** upload one more document (10 MB in both fields): it saves and opens.

### 12. Reboot

```bash
composer server run test -- sudo reboot
```

Wait a minute.

**Check:** `https://test.example.com/selfcheck` says `"ok":true`, you're still logged in or can log in, and the files open.

### 13. Delete

In the panel, delete one document.

**Check:** it's gone from the list, and its files are gone from the server (the step 9 `ls` no longer shows them).

### 14. Health

```bash
composer server health test
```

```bash
composer server health test --security
```

**Check:** everything ok. Warnings you may see on a test server: one SSH key only (add a backup key with `composer server key test --add=...`), SSH open from one address only.

```bash
composer server health --list
```

**Check:** one line for `test`, with `0 ✗`.

## Each type

Run every step once per supported type, on a freshly rebuilt droplet each time:

| Type | Supported | Step 2 | Notes |
|---|---|---|---|
| `laravel-caddy` | yes | `--type=laravel-caddy` | port 80 closed; Caddy gets the certificate by itself |
| `laravel-nginx` | not yet | `--type=laravel-nginx` | ports 80 and 443; `http://` must redirect to `https://`. setup refuses it until it's supported |

## When a check fails

- Note the step, the command and its output.
- `composer server info test` and `composer server health test` usually say why.
- Fix server-kit, push, `composer update paulbonnette/server-kit` in the test app, rebuild the droplet, and start again from step 1. Steps 1–5 can be skipped when the fix is only in deploy: run step 6 onwards on the same droplet.
