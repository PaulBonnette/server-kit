<?php

namespace PaulBonnette\ServerKit\Deploy;

/**
 * Shell scripts for `server:deploy`. They print key=value lines, `step=...` for
 * progress and `error=...` on failure, and run as the server user.
 */
final class DeployScripts
{
    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }

    SH;

    /**
     * Run $script as $user (the app user) instead of the login user, through
     * passwordless sudo. Null, or already logged in as $user: run it as is.
     */
    public static function asUser(?string $user, string $script): string
    {
        if ($user === null) {
            return $script;
        }
        $u = escapeshellarg($user);

        // The script is the heredoc: bash -s reads it, in the user's home folder.
        return <<<SH
        u={$u}
        cd /
        if [ "\$(id -un)" = "\$u" ]; then
          exec bash -c 'cd "\$HOME" && exec bash -s' <<'SERVER_KIT_AS_USER'
        {$script}
        SERVER_KIT_AS_USER
        else
          exec sudo -n -u "\$u" -H bash -c 'cd "\$HOME" && exec bash -s' <<'SERVER_KIT_AS_USER'
        {$script}
        SERVER_KIT_AS_USER
        fi
        SH;
    }

    /** Is the server set up, and what is in the app folder? Git is asked as $appUser, who owns the clone. */
    public static function probe(string $path, ?string $appUser = null): string
    {
        $dir = escapeshellarg($path);
        $git = $appUser === null ? 'git' : 'asapp git';
        $asapp = $appUser === null ? '' : 'asapp() { if [ "$(id -un)" = '.escapeshellarg($appUser).' ]; then "$@"; else sudo -n -u '.escapeshellarg($appUser).' -H "$@"; fi; }';

        return self::PRELUDE.$asapp."\n".<<<SH
        echo "user=\$(id -un)"
        echo "root=\$([ "\$(id -u)" = 0 ] && echo yes || echo no)"
        for tool in caddy nginx php git composer; do
          echo "has_\$tool=\$(command -v \$tool >/dev/null && echo yes || echo no)"
        done
        if [ ! -d {$dir} ]; then echo "folder=missing"
        elif [ -d {$dir}/.git ]; then echo "folder=clone"; echo "origin=\$({$git} -C {$dir} remote get-url origin 2>/dev/null || true)"
          echo "branch=\$({$git} -C {$dir} branch --show-current 2>/dev/null || true)"; echo "commit=\$({$git} -C {$dir} log -1 --format=%h 2>/dev/null || true)"
        elif [ -z "\$(ls -A {$dir})" ]; then echo "folder=empty"
        else echo "folder=other"
        fi
        SH;
    }

    /** Can the server read the repository at $url (without asking for a password)? */
    public static function canRead(string $url): string
    {
        $url = escapeshellarg($url);

        return <<<SH
        if GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND='ssh -o BatchMode=yes' git -c credential.helper= ls-remote {$url} HEAD >/dev/null 2>&1; then
          echo "read=yes"
        else
          echo "read=no"
        fi
        SH;
    }

    /**
     * A key for this repo only, an SSH alias that uses it, and the git host's
     * key in known_hosts (GitHub's is built in; other hosts are trusted on first use).
     */
    public static function deployKey(GitRemote $repo, string $comment): string
    {
        $key = escapeshellarg($repo->keyFile());
        $alias = $repo->alias();
        $host = escapeshellarg($repo->host);
        $comment = escapeshellarg($comment);
        $known = $repo->isGitHub()
            ? 'grep -qxF '.escapeshellarg(GitRemote::GITHUB_HOST_KEY).' ~/.ssh/known_hosts || echo '.escapeshellarg(GitRemote::GITHUB_HOST_KEY).' >> ~/.ssh/known_hosts'
            : "ssh-keygen -F {$host} >/dev/null || ssh-keyscan -t ed25519 {$host} 2>/dev/null >> ~/.ssh/known_hosts";

        return self::PRELUDE.<<<SH
        mkdir -p ~/.ssh && chmod 700 ~/.ssh
        touch ~/.ssh/config ~/.ssh/known_hosts && chmod 600 ~/.ssh/config
        key="\$HOME/.ssh/"{$key}
        if [ ! -f "\$key" ]; then ssh-keygen -q -t ed25519 -N '' -C {$comment} -f "\$key"; echo "step=key made"; fi
        if ! grep -qx 'Host {$alias}' ~/.ssh/config; then
          printf '\\nHost %s\\n  HostName %s\\n  User git\\n  IdentityFile %s\\n  IdentitiesOnly yes\\n' '{$alias}' {$host} "\$key" >> ~/.ssh/config
        fi
        {$known}
        echo "pubkey=\$(cat "\$key.pub")"
        SH;
    }

    /**
     * The app's .env, created only when there isn't one: a copy of .env.example
     * (if the project has one) with APP_ENV, APP_DEBUG=false, APP_URL, a new
     * APP_KEY. The key is made on the server and never printed. Owned by
     * the app user, readable by www-data (PHP-FPM), no one else. An existing
     * .env is never touched. Runs as the login user (it needs sudo for the owner).
     *
     * The database user and password are the server's settings when given
     * (they reach the server inside this script, on stdin, never on a command
     * line); otherwise the user is named after the database and the password is
     * random, made on the server.
     *
     * @param  array<string, string>  $values  KEY => value to set (APP_ENV, APP_URL, ...)
     */
    public static function env(string $path, string $owner, array $values, string $database = 'app', ?string $username = null, ?string $password = null): string
    {
        $db = escapeshellarg($database);
        $dbUser = escapeshellarg($username ?? $database);
        $dbPass = escapeshellarg((string) $password);
        $dir = escapeshellarg($path);
        $who = escapeshellarg($owner);
        $list = escapeshellarg(implode(', ', array_keys($values)));
        $sets = '';
        foreach ($values as $key => $value) {
            $sets .= 'set_env '.escapeshellarg($key).' '.escapeshellarg($value)."\n";
        }

        return self::PRELUDE.<<<SH
        d={$dir}
        [ -d "\$d/current" ] && d="\$d/current"
        if asroot test -e "\$d/.env"; then echo "env=kept"; echo "step=.env already there: left as it is"; exit 0; fi

        umask 077   # the copies being edited hold the key: this user only
        new=\$(mktemp)
        if [ -f "\$d/.env.example" ]; then cat "\$d/.env.example" > "\$new"; from=".env.example"; else from="nothing (no .env.example)"; fi
        # KEY=value: replaced where the line is (even commented out), added at the end otherwise. Values never reach a command line.
        set_env() {
          k="\$1" v="\$2"
          if grep -qE "^#?[[:space:]]*\$k=" "\$new"; then
            K="\$k" V="\$v" awk 'BEGIN { k = ENVIRON["K"]; v = ENVIRON["V"] } \$0 ~ "^#?[[:space:]]*" k "=" && !done { print k "=" v; done = 1; next } { print }' "\$new" > "\$new.tmp" && cat "\$new.tmp" > "\$new" && rm -f "\$new.tmp"
          else
            printf '%s=%s\n' "\$k" "\$v" >> "\$new"
          fi
        }
        {$sets}
        set_env APP_KEY "base64:\$(head -c 32 /dev/urandom | base64)"
        added="new APP_KEY"

        # The database: its name, and for a server database a random password, set up
        # on this server when that database runs here. Passwords go in on stdin only.
        db={$db} dbuser={$dbUser} pass={$dbPass}
        conn=\$(sed -n 's/^DB_CONNECTION=//p' "\$new" | tail -1 | tr -d '"\r')
        case "\${conn:-sqlite}" in
          sqlite)
            file="\$d/database/database.sqlite"
            set_env DB_DATABASE "\$file"
            asroot install -d -m 2775 -o {$who} -g www-data "\$d/database"
            if ! asroot test -e "\$file"; then asroot install -m 664 -o {$who} -g www-data /dev/null "\$file"; fi
            added="\$added; SQLite database \$file (writable by www-data)"
            ;;
          mysql|mariadb|pgsql)
            if [ -z "\$pass" ]; then pass=\$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n'); how="a random password"; else how="its password"; fi
            set_env DB_HOST 127.0.0.1
            set_env DB_DATABASE "\$db"
            set_env DB_USERNAME "\$dbuser"
            set_env DB_PASSWORD "\$pass"
            if [ "\$conn" = pgsql ] && command -v psql >/dev/null && systemctl is-active -q postgresql; then
              asroot runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 >/dev/null <<SQL
        DO \\\$\\\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '\$dbuser') THEN CREATE ROLE "\$dbuser" LOGIN; END IF; END \\\$\\\$;
        ALTER ROLE "\$dbuser" PASSWORD '\$pass';
        SELECT 'CREATE DATABASE "\$db" OWNER "\$dbuser"' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '\$db')\\gexec
        SQL
              added="\$added; PostgreSQL database \$db and user \$dbuser with \$how"
            elif [ "\$conn" != pgsql ] && command -v mysql >/dev/null && { systemctl is-active -q mysql || systemctl is-active -q mariadb; }; then
              asroot mysql <<SQL
        CREATE DATABASE IF NOT EXISTS \\`\$db\\`;
        CREATE USER IF NOT EXISTS '\$dbuser'@'localhost';
        ALTER USER '\$dbuser'@'localhost' IDENTIFIED BY '\$pass';
        GRANT ALL PRIVILEGES ON \\`\$db\\`.* TO '\$dbuser'@'localhost';
        SQL
              added="\$added; MySQL database \$db and user \$dbuser with \$how"
            else
              added="\$added; DB_DATABASE \$db, DB_USERNAME \$dbuser and \$how"
              echo "step=! no \$conn server runs here: create database \$db and user \$dbuser with the DB_PASSWORD in .env (read it with sudo), or point DB_HOST at your database"
            fi
            ;;
        esac

        asroot install -m 640 -o {$who} -g www-data "\$new" "\$d/.env"
        rm -f "\$new"
        echo "env=made"
        echo "env_from=\$from"
        echo "env_values="{$list}
        echo "env_set=\$added"
        echo "step=.env created from \$from, with a new APP_KEY (owner {$owner}, readable by www-data, no one else)"

        SH;
    }

    /**
     * The commit the server's clone is at (commit=...), and the values a front-end
     * build reads from .env: VITE_* and what they usually refer to (APP_NAME,
     * APP_URL). Those end up in the browser anyway, so they aren't secret.
     */
    public static function buildInfo(string $path, ?string $appUser = null): string
    {
        $dir = escapeshellarg($path);
        $git = $appUser === null ? 'git' : 'sudo -n -u '.escapeshellarg($appUser).' -H git';

        return self::PRELUDE.<<<SH
        d={$dir}; [ -d "\$d/current" ] && d="\$d/current"
        echo "commit=\$(cd / && { {$git} -C "\$d" rev-parse HEAD 2>/dev/null || git -C "\$d" rev-parse HEAD 2>/dev/null || true; })"
        if asroot test -r "\$d/.env"; then asroot grep -E '^(VITE_[A-Z0-9_]*|APP_NAME|APP_URL)=' "\$d/.env" | sed 's/^/env:/' || true; fi
        SH;
    }

    /**
     * Put a front-end build in place: every file but the manifest first, then the
     * manifest in one rename, so pages never point at files that aren't there yet.
     * Files from earlier builds that this one doesn't have stay $keepDays days
     * (pages still open in a browser ask for them), then go. Owned by $owner,
     * readable by www-data. The build arrives inside this script, base64.
     */
    public static function assets(string $path, string $owner, string $folder, string $archiveBase64, int $keepDays = 7): string
    {
        $dir = escapeshellarg($path);
        $sub = escapeshellarg(trim($folder, '/'));
        $who = escapeshellarg($owner);
        $keep = max(0, $keepDays);

        return self::PRELUDE.<<<SH
        d={$dir}; [ -d "\$d/current" ] && d="\$d/current"
        b="\$d/"{$sub}
        t=\$(mktemp -d); trap 'rm -rf "\$t"' EXIT
        base64 -d > "\$t/build.tgz" <<'SERVER_KIT_ASSETS'
        {$archiveBase64}
        SERVER_KIT_ASSETS
        mkdir "\$t/new" && tar -xzf "\$t/build.tgz" -C "\$t/new"
        (cd "\$t/new" && find . -type f | sed 's|^\./||' | sort) > "\$t/list"
        asroot install -d -m 2775 -o {$who} -g www-data "\$b"
        # Everything but the manifest, then the manifest by rename.
        (cd "\$t/new" && find . -type d | sed 's|^\./||' | grep -v '^\.\$' || true) | while read -r sub; do asroot install -d -m 2775 -o {$who} -g www-data "\$b/\$sub"; done
        grep -vxE '(\.vite/)?manifest\.json' "\$t/list" | while read -r f; do asroot install -m 644 -o {$who} -g www-data "\$t/new/\$f" "\$b/\$f"; done
        for m in manifest.json .vite/manifest.json; do
          if [ -f "\$t/new/\$m" ]; then asroot install -m 644 -o {$who} -g www-data "\$t/new/\$m" "\$b/\$m.new" && asroot mv -f "\$b/\$m.new" "\$b/\$m"; fi
        done
        echo "uploaded=\$(wc -l < "\$t/list")"
        # Earlier builds' files: kept {$keep} days, then removed. Never a file this build has.
        old=0
        for f in \$(cd "\$b" && asroot find . -type f -mtime +{$keep} | sed 's|^\./||'); do
          if ! grep -qxF "\$f" "\$t/list"; then asroot rm -f "\$b/\$f"; old=\$((old + 1)); fi
        done
        asroot find "\$b" -mindepth 1 -type d -empty -delete 2>/dev/null || true
        asroot rm -f "\$d/public/hot"
        echo "purged=\$old"
        echo "step=assets: \$(wc -l < "\$t/list") files in {$folder}; \$old older than {$keep} days removed"
        SH;
    }

    /** rsync on the server, for a source that is a folder on this computer. */
    public static function ensureRsync(): string
    {
        return self::PRELUDE.<<<'SH'
        if ! command -v rsync >/dev/null; then
          asroot env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends rsync >/dev/null
          echo "step=rsync installed"
        fi
        SH;
    }

    /** Make the app folder if it's missing: owned by $owner (default: the login user), group www-data. */
    public static function folder(string $path, ?string $owner = null): string
    {
        $dir = escapeshellarg($path);
        $who = $owner === null ? '"$(id -un)"' : escapeshellarg($owner);

        return self::PRELUDE.<<<SH
        if [ ! -d {$dir} ]; then
          asroot mkdir -p {$dir}
          asroot chown {$who}:www-data {$dir} 2>/dev/null || asroot chown {$who} {$dir}
          asroot chmod 2775 {$dir}
          echo "step=made {$path}"
        fi
        SH;
    }

    public static function cloneInto(string $url, string $path, string $branch = 'main', ?string $commit = null): string
    {
        // The commit that was checked, even if the branch has moved on since.
        $pin = $commit === null ? '' : 'git reset -q --hard '.escapeshellarg($commit)."\n";

        $dir = escapeshellarg($path);
        $url = escapeshellarg($url);
        $branch = escapeshellarg($branch);

        return self::PRELUDE.<<<SH
        cd {$dir}
        GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND='ssh -o BatchMode=yes' git clone -q --branch {$branch} {$url} .
        {$pin}echo "step=cloned (\$(git log -1 --format='%h %s' | cut -c1-60))"
        SH;
    }

    /**
     * Bring the clone to $commit, the tip of $branch on origin (run as the app user,
     * who owns it). Refuses when tracked files were changed on the server: those
     * changes would be lost. Untracked and ignored files (.env, vendor, storage) stay.
     */
    public static function update(string $path, string $branch, string $commit): string
    {
        $copies = self::pastEditorCopies();
        $dir = escapeshellarg($path);
        $b = escapeshellarg($branch);
        $c = escapeshellarg($commit);

        return self::PRELUDE.<<<SH
        cd {$dir}; [ -d current ] && cd current
        git config core.fileMode false   # storage is made group-writable: not a change to the code
        before=\$(git rev-parse HEAD)
        if [ "\$before" = {$c} ] && [ "\$(git branch --show-current)" = {$b} ]; then echo "step=code already at \$(git log -1 --format='%h %s' | cut -c1-60)"; exit 0; fi
        if ! git diff --quiet HEAD -- . {$copies} 2>/dev/null; then
          echo "error=files were changed on the server and would be lost: \$(git diff --name-only HEAD -- . {$copies} | head -3 | tr '\\n' ' ')(see them: cd {$path} && git diff; undo them: git checkout -- .)"; exit 1
        fi
        GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND='ssh -o BatchMode=yes' git fetch -q origin {$b}
        git checkout -q -B {$b} {$c}
        git branch -q --set-upstream-to=origin/{$b} {$b} 2>/dev/null || true
        echo "step=code updated: \$(git log -1 --format=%h "\$before")..\$(git log -1 --format='%h %s' | cut -c1-60) (\$(git rev-list --count "\$before"..HEAD 2>/dev/null || echo ?) commits)"
        SH;
    }

    /**
     * Read-only, as the login user: why a plain http site (port 80) answers with a redirect to https. One
     * cause=KIND|DETAIL line for each thing found: app-url (APP_URL in the app's .env is https), app-code
     * (the app forces https), web (a Caddy or nginx file that names the domain and sends it to https).
     */
    public static function redirectCause(string $path, string $host): string
    {
        $dir = escapeshellarg($path);
        $host = escapeshellarg($host);

        return self::PRELUDE.<<<SH
        host={$host}
        cd {$dir} 2>/dev/null && { [ -d current ] && cd current || true; }
        url=\$(asroot sed -n 's/^APP_URL=//p' .env 2>/dev/null | tail -1 | tr -d '"\r ' || true)
        case "\$url" in https://*) echo "cause=app-url|\$url" ;; esac
        asroot grep -rnE 'forceScheme\(|forceHttps\(' app bootstrap routes 2>/dev/null | head -3 | while IFS= read -r l; do echo "cause=app-code|\$l"; done || true
        for f in /etc/caddy/sites/*.caddy /etc/caddy/Caddyfile /etc/nginx/sites-enabled/* /etc/nginx/conf.d/*.conf; do
          [ -f "\$f" ] || continue
          if asroot grep -qF "\$host" "\$f" 2>/dev/null && asroot grep -qE 'redir https|return (301|302|307|308) https|rewrite .* https://' "\$f" 2>/dev/null; then echo "cause=web|\$f"; fi
        done
        exit 0
        SH;
    }

    /**
     * Run as the login user (the app user has no sudo), before install(). When the app's database runs on this server (pgsql, mysql or mariadb on 127.0.0.1):
     * log in the way the app will. If that fails, set the database user up again from the .env (start the service
     * if it is stopped, create the user and database if missing, set the password the .env has, grant the app its
     * own database), and try again. Only this app's own user and database are touched. Other hosts are left alone.
     */
    public static function database(string $path, string $name): string
    {
        $dir = escapeshellarg($path);

        return self::PRELUDE."cd {$dir} 2>/dev/null && { [ -d current ] && cd current || true; } || exit 0\n".str_replace('@SERVER@', $name, <<<'SH'
        envval() { asroot sed -n "s/^$1=//p" .env 2>/dev/null | tail -1 | tr -d '"\r'; }
        dbconn=$(envval DB_CONNECTION); dbhost=$(envval DB_HOST)
        case "$dbconn:${dbhost:-127.0.0.1}" in
          pgsql:127.0.0.1|pgsql:localhost|pgsql:::1|mysql:127.0.0.1|mysql:localhost|mariadb:127.0.0.1|mariadb:localhost)
            dbname=$(envval DB_DATABASE); dbuser=$(envval DB_USERNAME); dbpass=$(envval DB_PASSWORD); dbport=$(envval DB_PORT)
            ident() { [ -n "$1" ] && printf '%s' "$1" | grep -qE '^[A-Za-z0-9_]+$'; }
            if [ "$dbconn" = pgsql ]; then client=psql; dbport=${dbport:-5432}; else client=mysql; dbport=${dbport:-3306}; fi
            if ident "$dbname" && ident "$dbuser" && [ -n "$dbpass" ] && command -v "$client" >/dev/null 2>&1; then
              db_login() {
                if [ "$dbconn" = pgsql ]; then PGPASSWORD="$dbpass" PGCONNECT_TIMEOUT=5 psql -h 127.0.0.1 -p "$dbport" -U "$dbuser" -d "$dbname" -tAc 'select 1' >/dev/null 2>&1
                else MYSQL_PWD="$dbpass" mysql -h 127.0.0.1 -P "$dbport" -u "$dbuser" "$dbname" -e 'select 1' >/dev/null 2>&1; fi
              }
              db_up() {
                if [ "$dbconn" = pgsql ]; then pg_isready -q -h 127.0.0.1 -p "$dbport"; else systemctl is-active -q mysql || systemctl is-active -q mariadb; fi
              }
              if db_login; then
                echo "step=database login works ($dbname as $dbuser)"
              else
                if ! db_up; then
                  if [ "$dbconn" = pgsql ]; then units=postgresql; else units="mysql mariadb"; fi
                  for u in $units; do
                    if systemctl cat "$u" >/dev/null 2>&1 && asroot systemctl restart "$u" >/dev/null 2>&1; then
                      for i in 1 2 3 4 5 6 7 8 9 10; do db_up && break; sleep 1; done
                      if db_up; then echo "step=$u was not running: started it"; break; fi
                    fi
                  done
                fi
                db_up || { echo "error=the database isn't running here. Start it with: sudo systemctl start postgresql (or mysql), or install it: composer server setup @SERVER@"; exit 1; }
                if [ "$dbconn" = pgsql ]; then
                  q=$(printf '%s' "$dbpass" | sed "s/'/''/g")
                  asroot runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 >/dev/null <<SQL
        DO \$\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '$dbuser') THEN CREATE ROLE "$dbuser" LOGIN; END IF; END \$\$;
        ALTER ROLE "$dbuser" LOGIN PASSWORD '$q';
        SELECT 'CREATE DATABASE "$dbname" OWNER "$dbuser"' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '$dbname')\gexec
        ALTER DATABASE "$dbname" OWNER TO "$dbuser";
        GRANT ALL PRIVILEGES ON DATABASE "$dbname" TO "$dbuser";
        \c "$dbname"
        GRANT ALL ON SCHEMA public TO "$dbuser";
        SQL
                else
                  q=$(printf '%s' "$dbpass" | sed -e 's/\\/\\\\/g' -e "s/'/''/g")
                  asroot mysql >/dev/null <<SQL
        CREATE DATABASE IF NOT EXISTS \`$dbname\`;
        CREATE USER IF NOT EXISTS '$dbuser'@'localhost';
        ALTER USER '$dbuser'@'localhost' IDENTIFIED BY '$q';
        GRANT ALL PRIVILEGES ON \`$dbname\`.* TO '$dbuser'@'localhost';
        SQL
                fi
                if db_login; then
                  echo "step=database user $dbuser reset to the password in .env, with access to $dbname"
                else
                  echo "error=the database login for $dbuser still fails after setting it up again. Check DB_HOST and DB_PORT in .env (this server's database answers on 127.0.0.1, port $dbport), then run: composer server deploy @SERVER@"; exit 1
                fi
              fi
            fi
            ;;
        esac
        SH);
    }

    /**
     * Install the app in its folder, as the app user: Composer packages (no dev),
     * group-writable storage, the storage link, migrations, Laravel's caches, and
     * a signal to queue workers to restart with the new code.
     */
    /** @param  list<string>  $standard  the extensions every server of this project gets from setup (standards.php.extensions) */
    public static function install(string $path, string $kind = 'deploy', string $name = 'NAME', array $standard = []): string
    {
        $standardList = implode(' ', array_values(array_filter(array_map('strtolower', array_map('strval', $standard)), fn ($e) => preg_match('/^[a-z0-9_]+$/', $e) === 1)));
        $dir = escapeshellarg($path);
        $setup = preg_match('/^[A-Za-z0-9._-]+$/', $name) ? $name : 'NAME';
        $kind = $kind === 'rollback' ? 'rollback' : 'deploy';

        return self::PRELUDE.<<<SH
        cd {$dir}; [ -d current ] && cd current
        run() { what=\$1; shift; if ! out=\$("\$@" 2>&1); then echo "error=\$what failed: \$(printf '%s' "\$out" | grep -v '^\s*\$' | tail -3 | tr '\\n' ' ' | cut -c1-400)"; exit 1; fi; }
        if [ -f composer.json ]; then
          # A PHP extension the app needs and this server lacks: said plainly, with what to do, before Composer's long message.
          missing=\$(composer check-platform-reqs --no-dev 2>/dev/null | awk '\$1 ~ /^ext-/ && \$NF == "missing" {sub(/^ext-/, "", \$1); printf "%s ", \$1}' || true)
          if [ -n "\$missing" ]; then
            ext_word() { case "\$1" in *" "*) echo extensions ;; *) echo extension ;; esac; }
            std=' {$standardList} '; have=''; other=''
            for e in \$missing; do case "\$std" in *" \$e "*) have="\$have \$e" ;; *) other="\$other \$e" ;; esac; done
            have=\${have# }; other=\${other# }; msg=''
            # A standard one is only missing because setup hasn't run since it joined the list: say just that.
            [ -z "\$have" ] || msg="\$have \$(ext_word "\$have") not installed. Have you run \"composer server setup {$setup}\"?"
            [ -z "\$other" ] || msg="\${msg:+\$msg\\n}\$other isn't a standard PHP extension for server-kit. Add it to standards.php.extensions in config/server-kit.php, then run \"composer server setup {$setup}\"."
            echo "error=\$msg"; exit 1
          fi
          # A folder copied from another computer comes without these, and Laravel needs them during composer install.
          (umask 007; mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache)
          run 'composer install' composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress
          echo "step=composer installed (no dev packages)"
        fi
        # From here on, files are written for the group www-data (PHP-FPM) too. Owners and modes
        # are put right with sudo afterwards (Provision::storagePermissions).
        umask 007
        [ -e public/storage ] || run 'storage:link' php artisan storage:link --no-interaction
        out=\$(php artisan migrate --force --no-interaction 2>&1) || {
          if printf '%s' "\$out" | grep -qiE 'password authentication failed|access denied for user'; then
            echo "error=migrations failed: the database refused the login in .env (DB_USERNAME, DB_PASSWORD). If the database runs here, deploy again and it is set right; if DB_HOST is another machine, fix the password there."; exit 1
          fi
          echo "error=migrations failed: \$(printf '%s' "\$out" | grep -v '^\s*\$' | tail -3 | tr '\\n' ' ' | cut -c1-400)"; exit 1
        }
        n=\$(printf '%s\\n' "\$out" | grep -c 'DONE' || true)
        echo "step=migrations: \$( [ "\$n" = 0 ] && echo 'nothing new' || echo "\$n run")"
        names=\$(printf '%s\\n' "\$out" | grep 'DONE' | sed -E 's/^[[:space:]]*([^[:space:]]+).*/\\1/' | tr '\\n' ',' | sed 's/,\$//')
        run 'artisan optimize' php artisan optimize --no-interaction
        echo "step=Laravel's caches rebuilt (config, routes, views, events)"
        php artisan queue:restart --no-interaction >/dev/null 2>&1 || true
        # What this deploy did, for `composer server rollback`: when, which commit, which migrations ran (kept inside .git).
        if gd=\$(git rev-parse --git-dir 2>/dev/null); then
          printf '%s %s %s %s\\n' "\$(date +%s)" "\$(git rev-parse HEAD)" "\${names:--}" {$kind} >> "\$gd/server-kit-deploys" || true
        fi
        SH;
    }

    /**
     * Read-only, as the app user: where the code is now and what deploys there were (kept in .git by install()).
     * head=, branch=, dirty= (tracked files changed on the server), layout=git|symlink|none, and one
     * deploy=EPOCH|COMMIT|KIND|MIGRATIONS|SUBJECT line per deploy, oldest first.
     */
    public static function history(string $path): string
    {
        $copies = self::pastEditorCopies();
        $dir = escapeshellarg($path);

        return self::PRELUDE.<<<SH
        cd {$dir} 2>/dev/null || { echo "layout=none"; exit 0; }
        if [ -L current ]; then echo "layout=symlink"; exit 0; fi
        [ -d current ] && cd current
        if ! gd=\$(git rev-parse --git-dir 2>/dev/null); then echo "layout=none"; exit 0; fi
        echo "layout=git"
        echo "head=\$(git rev-parse HEAD)"
        echo "branch=\$(git branch --show-current)"
        echo "dirty=\$(git diff --name-only HEAD -- . {$copies} 2>/dev/null | wc -l)"
        if [ -f "\$gd/server-kit-deploys" ]; then
          tail -n 50 "\$gd/server-kit-deploys" | while read -r t c m k; do
            s=\$(git log -1 --format=%s "\$c" 2>/dev/null | tr '|' '/' | cut -c1-70); [ -n "\$s" ] || s='(no longer in the repository)'
            echo "deploy=\$t|\$c|\${k:-deploy}|\$m|\$s"
          done
        fi
        SH;
    }

    /**
     * Put the code back at $commit, as the app user (install() then rebuilds around it). Refuses when tracked files
     * were changed on the server. The commit must still be in the clone, or in origin.
     */
    public static function rollback(string $path, string $branch, string $commit): string
    {
        $copies = self::pastEditorCopies();
        $dir = escapeshellarg($path);
        $b = escapeshellarg($branch);
        $c = escapeshellarg($commit);

        return self::PRELUDE.<<<SH
        cd {$dir}; [ -d current ] && cd current
        git config core.fileMode false
        if ! git diff --quiet HEAD -- . {$copies} 2>/dev/null; then
          echo "error=files were changed on the server and would be lost: \$(git diff --name-only HEAD -- . {$copies} | head -3 | tr '\\n' ' ')(undo them: cd {$path} && git checkout -- .)"; exit 1
        fi
        before=\$(git log -1 --format=%h)
        if ! git cat-file -e {$c}^{commit} 2>/dev/null; then
          GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND='ssh -o BatchMode=yes' git fetch -q origin 2>/dev/null || true
        fi
        if ! git cat-file -e {$c}^{commit} 2>/dev/null; then echo "error=commit {$c} is no longer on this server or in origin: it can't be rolled back to"; exit 1; fi
        git checkout -q -B {$b} {$c}
        echo "step=code put back: \$before -> \$(git log -1 --format='%h %s' | cut -c1-60)"
        SH;
    }

    /**
     * What editors leave next to .env, as shell patterns. Not .env.bak, .env.old or .env.backup: no editor makes
     * those by itself, so someone did on purpose.
     */
    public const EDITOR_COPIES = [
        '.env.sw[a-z]',                     // vim: .env.swp, then .env.swo, .env.swn... when there is one already
        '..env.un~',                        // vim's undo file
        '.env.save', '.env.save.[0-9]*',    // nano, when it is killed or the connection drops
        '.env~',                            // the backup of vim, Emacs, Kate, gedit, joe...
        '#.env#',                           // Emacs autosave
        '..env.kate-swp',                   // Kate
    ];

    /** For git diff: everything but those copies. */
    private static function pastEditorCopies(): string
    {
        return implode(' ', array_map(fn ($p) => escapeshellarg(':(exclude)'.$p), self::EDITOR_COPIES));
    }

    /**
     * The copies of .env editors make (EDITOR_COPIES), with every secret in them:
     * gone after each deploy and rollback, wherever they came from (left by an edit on the server, or committed by
     * mistake). Run as the app user, who owns the folder. When git tracks one, its absence isn't a change made on the
     * server: update() and rollback() look past it.
     */
    public static function removeEditorCopies(string $path): string
    {
        $patterns = str_replace('#', '\\#', implode(' ', self::EDITOR_COPIES));
        $dir = escapeshellarg($path);

        return self::PRELUDE.<<<SH
        cd {$dir}; [ -d current ] && cd current
        for f in {$patterns}; do
          [ -e "\$f" ] || [ -L "\$f" ] || continue
          rm -f "\$f"
          echo "step=\$f deleted: an editor's copy of .env, with its secrets"
          if git ls-files --error-unmatch "\$f" >/dev/null 2>&1; then
            echo "step=! \$f is in your repository too: git rm --cached '\$f', add it to .gitignore, commit, and change the secrets it holds"
          fi
        done
        SH;
    }

    /** PHP-FPM keeps old code in its opcache: reload it (as the login user, with sudo). */
    public static function reloadPhp(): string
    {
        return self::PRELUDE.<<<'SH'
        for unit in $(systemctl list-units --type=service --no-legend --plain 'php*-fpm.service' | awk '{print $1}'); do
          asroot systemctl reload "$unit" && echo "step=${unit%.service} reloaded (new code from the next request)"
        done
        SH;
    }

    /**
     * Rebuild Laravel's config cache, as the app user. With a cache, Laravel doesn't read .env at
     * all: a change to it counts only from the next time this runs.
     */
    public static function configCache(string $path): string
    {
        $dir = escapeshellarg($path);

        return self::PRELUDE.<<<SH
        cd {$dir}; [ -d current ] && cd current
        if ! out=\$(php artisan config:cache --no-interaction 2>&1); then
          echo "error=config:cache failed: \$(printf '%s' "\$out" | grep -v '^\s*\$' | tail -3 | tr '\\n' ' ' | cut -c1-300)"; exit 1
        fi
        echo "step=config cache rebuilt: the app uses the .env as it is now"
        SH;
    }

    /** What is in the app's .env, as a checksum (read with sudo: it belongs to the app user): env_sum=..., or env_sum=none. */
    public static function envChecksum(string $path): string
    {
        $dir = escapeshellarg($path);

        return self::PRELUDE.<<<SH
        d={$dir}
        [ -d "\$d/current" ] && d="\$d/current"
        if asroot test -f "\$d/.env"; then echo "env_sum=\$(asroot sha256sum "\$d/.env" | cut -d' ' -f1)"; else echo "env_sum=none"; fi
        SH;
    }
}
