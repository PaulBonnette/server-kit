<?php

namespace PaulBonnette\ServerKit\Deploy;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\UserSetup;

/**
 * Shell scripts for deploying a Python project (types with 'app' => 'python'): its own
 * user, a virtualenv, its .env, and systemd units. A machine runs one Python project
 * (Provision::hostProblem refuses a second), so that separate projects can't interfere with
 * each other over the GPIO pins and buses. That one project may have many programs.
 *
 * The units come from the project: its `systemd/` folder (the .service and .timer
 * files it ships, with their User=, Group= and folder put right for this server).
 * A project without one gets a unit made from SERVER_KIT_n_COMMAND and
 * SERVER_KIT_n_RUN_EVERY: minutes between runs, or 0 for a program that keeps running.
 *
 * Scripts print `step=...` and `error=...` like the others.
 */
final class PythonDeploy
{
    /** Hardware groups the project's user joins, when the machine has them. */
    public const HARDWARE_GROUPS = ['gpio', 'i2c', 'spi', 'dialout', 'video'];

    public const MANIFESTS = '/etc/server-kit/units';

    /** On the server: copies a project's .env without the comments after its values (resources/clean-env.sh). */
    public const CLEAN_ENV = '/usr/local/lib/server-kit/clean-env';

    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }

    SH;

    /** Restart the project's programs that keep running, so they read a changed .env. */
    public static function restart(Server $server): string
    {
        $manifest = escapeshellarg(self::MANIFESTS.'/'.$server->name);

        return self::PRELUDE."\n".<<<SH
        [ -f {$manifest} ] || exit 0
        while read -r kind n; do
          if [ "\$kind" = service ]; then asroot systemctl try-restart "\$n" </dev/null; echo "step=restarted \$n"; fi
        done < {$manifest}
        SH;
    }

    /** The user the project runs as (python.user), named after the server by default. */
    public static function user(Server $server): string
    {
        $user = UserSetup::validateName((string) $server->setting('python.user', $server->name));
        if ($user === (string) $server->setting('security.user', 'admin')) {
            throw new InvalidArgumentException("The project's user would be {$user}, the admin user: it must not have sudo. Set python.user to another name.");
        }

        return $user;
    }

    /**
     * Where the project lives: /srv/apps/ plus its source's name (git@github.com:you/pi-sensor.git or ~/pi-sensor → /srv/apps/pi-sensor),
     * so the folder follows the project and not a choice made at the keyboard. With no source to name it, it is the alias.
     */
    public static function path(Server $server): string
    {
        return $server->path ?? '/srv/apps/'.$server->name;
    }

    /** Minutes between runs (0 = always running), or null when the project doesn't say. */
    public static function runEvery(Server $server): ?int
    {
        $every = $server->setting('python.run_every');

        return $every === null || $every === '' ? null : max(0, (int) $every);
    }

    /**
     * The project's user, its home (for its deploy key), its hardware groups and its folder.
     * Run by the login user, with sudo. Safe to run again.
     */
    public static function prepare(Server $server): string
    {
        $user = escapeshellarg(self::user($server));
        $path = escapeshellarg(self::path($server));
        $groups = implode(' ', self::HARDWARE_GROUPS);

        return self::PRELUDE.<<<SH
        u={$user}
        d={$path}
        if id "\$u" >/dev/null 2>&1; then
          echo "step=user \$u already exists"
        else
          asroot useradd --system --create-home --home-dir "/var/lib/\$u" --shell /usr/sbin/nologin --user-group "\$u"
          echo "step=made user \$u (it runs the project: no password, no sudo)"
        fi
        for g in {$groups}; do
          if getent group "\$g" >/dev/null && ! id -nG "\$u" | tr ' ' '\\n' | grep -qx "\$g"; then
            asroot usermod -aG "\$g" "\$u"; echo "step=\$u joined the \$g group (hardware access)"
          fi
        done
        if [ ! -d "\$d" ]; then asroot mkdir -p "\$d"; echo "step=made \$d"; fi
        asroot chown "\$u:\$u" "\$d"
        asroot chmod 755 "\$d"
        SH;
    }

    /**
     * As the project's user, in its folder: the virtualenv (rebuilt when system site packages
     * were switched), its requirements, and a .env from .env.example, only when there is none.
     */
    public static function install(Server $server): string
    {
        $path = escapeshellarg(self::path($server));
        $site = $server->setting('python.system_site_packages', false) ? 'true' : 'false';
        $flag = $site === 'true' ? '--system-site-packages' : '';
        $venv = escapeshellarg(trim((string) ($server->setting('python.venv') ?: '.venv'), '/'));

        return self::PRELUDE.<<<SH
        cd {$path}
        v={$venv}
        run() { what=\$1; shift; if ! out=\$("\$@" 2>&1); then echo "error=\$what failed: \$(printf '%s' "\$out" | grep -v '^\\s*\$' | tail -3 | tr '\\n' ' ' | cut -c1-400)"; exit 1; fi; }
        if [ -f "\$v/pyvenv.cfg" ] && ! grep -qiE '^include-system-site-packages\\s*=\\s*{$site}' "\$v/pyvenv.cfg"; then
          rm -rf "\$v"; echo "step=virtualenv rebuilt: system site packages switched {$site}"
        fi
        # a virtualenv that stopped half-made has no pip: start it again
        if [ -d "\$v" ] && ! "\$v/bin/python" -m pip --version >/dev/null 2>&1; then
          rm -rf "\$v"; echo "step=virtualenv was broken: made again"
        fi
        if [ ! -x "\$v/bin/python" ]; then
          run 'python3 -m venv' python3 -m venv {$flag} "\$v"
          echo "step=virtualenv \$v made ({$site} for system site packages)"
        fi
        if [ -f requirements.txt ]; then
          run 'pip install' "\$v/bin/python" -m pip install -q --disable-pip-version-check -r requirements.txt
          echo "step=requirements installed (requirements.txt)"
        elif [ -f pyproject.toml ] || [ -f setup.py ]; then
          run 'pip install' "\$v/bin/python" -m pip install -q --disable-pip-version-check .
          echo "step=the project installed (pip install .)"
        else
          echo "step=no requirements.txt or pyproject.toml: nothing to install"
        fi
        if [ -f .env ]; then
          echo "env=kept"; echo "step=.env was already there: left as it is"
        elif [ -f .env.example ]; then
          install -m 600 .env.example .env
          echo "env=made"; echo "step=.env made from .env.example (only you and the project can read it): fill in its secrets"
        else
          echo "env=none"
        fi
        if [ -f .env ]; then chmod 600 .env; fi
        SH;
    }

    /** The units made for a project that ships none: [file name => text]. */
    public static function generatedUnits(Server $server): array
    {
        $user = self::user($server);
        $path = self::path($server);
        $name = $server->name;
        $venv = trim((string) ($server->setting('python.venv') ?: '.venv'), '/');
        $command = (string) $server->setting('python.command', 'main.py');
        $every = self::runEvery($server) ?? 0;
        $oneshot = $every > 0;

        $service = <<<UNIT
        # Written by server-kit (deploy): changes here are replaced.
        [Unit]
        Description={$name}
        After=network-online.target time-sync.target
        Wants=network-online.target time-sync.target

        [Service]
        Type=%TYPE%
        User={$user}
        Group={$user}
        WorkingDirectory={$path}
        EnvironmentFile=-{$path}/.env
        ExecStart={$path}/{$venv}/bin/python {$command}
        %RESTART%
        UNIT;
        $service = str_replace(['%TYPE%', '%RESTART%'], $oneshot
            ? ['oneshot', "TimeoutStartSec=".max(60, $every * 60)]
            : ['simple', "Restart=always\nRestartSec=5"], $service);
        if (! $oneshot) {
            $service .= "\n\n[Install]\nWantedBy=multi-user.target";
        }

        $units = ["{$name}.service" => $service."\n"];
        if ($oneshot) {
            $units["{$name}.timer"] = <<<UNIT
            # Written by server-kit (deploy): changes here are replaced.
            [Unit]
            Description={$name}: every {$every} minutes

            [Timer]
            OnBootSec=1min
            OnUnitInactiveSec={$every}min
            AccuracySec=1s

            [Install]
            WantedBy=timers.target

            UNIT;
        }

        return $units;
    }

    /**
     * Put the project's units in /etc/systemd/system, and the list of them in
     * /etc/server-kit/units/{alias} (what health checks), then start them: timers
     * enabled, long-running programs restarted with the new code. Units the project no
     * longer has are stopped and removed. Run by the login user, with sudo.
     */
    public static function units(Server $server): string
    {
        $path = escapeshellarg(self::path($server));
        $user = escapeshellarg(self::user($server));
        $alias = escapeshellarg($server->name);
        $manifest = self::MANIFESTS.'/'.$server->name;
        $memory = $server->setting('python.memory_max');
        if ($memory !== null && ! preg_match('/^\d+[KMG]$/i', (string) $memory)) {
            throw new InvalidArgumentException("python.memory_max '{$memory}' is not a size like 200M.");
        }
        $limit = strtoupper((string) $memory);
        // A type that opens port 80 (pi-python-http): the project's programs run as a plain user, so they
        // are allowed to listen on ports below 1024. Nothing else widens.
        $http = in_array('http', (array) $server->setting('standards.services', []), true);
        // A :PORT at the end of the source: the project's PORT. A second environment file in the drop-in comes after
        // the unit's own EnvironmentFile (the project's .env) and so wins, without editing the project's .env.
        $port = $server->setting('python.port');
        $portFile = '/etc/server-kit/ports/'.$server->name.'.env';
        $dropin = ($memory === null ? '' : "MemoryMax={$limit}\\n")
            .($port === null ? '' : "EnvironmentFile={$portFile}\\n")
            .($http ? 'AmbientCapabilities=CAP_NET_BIND_SERVICE\\nCapabilityBoundingSet=CAP_NET_BIND_SERVICE\\n' : '');
        // Every service reads a copy of the project's .env made without comments after values, just before it
        // starts: systemd would take such a comment as part of the value. It comes after the unit's own
        // EnvironmentFile, so it wins; the port's file comes after it.
        $cleaner = self::CLEAN_ENV;
        $cleanerText = escapeshellarg(rtrim((string) file_get_contents(dirname(__DIR__, 2).'/resources/clean-env.sh')));
        $portSetup = $port === null ? '' : 'asroot install -d -m 755 /etc/server-kit/ports; printf "PORT=%s\\n" '.(int) $port.' | asroot tee '.escapeshellarg($portFile).' >/dev/null';
        $limitBlock = <<<SH
          if [ "\${n##*.}" = service ]; then
            asroot install -d -m 755 "/etc/systemd/system/\$n.d"
            r="server-kit-\${n%.service}"
            { printf '[Service]\\nRuntimeDirectory=%s\\nExecStartPre=-/bin/sh {$cleaner} %s/.env /run/%s/env\\nEnvironmentFile=-/run/%s/env\\n' "\$r" "\$d" "\$r" "\$r"
              printf '{$dropin}'; } | asroot tee "/etc/systemd/system/\$n.d/server-kit.conf" >/dev/null
          fi

        SH;

        $generated = '';
        foreach (self::generatedUnits($server) as $file => $text) {
            $generated .= 'printf %s '.escapeshellarg($text).' > "$tmp/'.$file."\"\n";
        }

        return self::PRELUDE.<<<SH
        d={$path}; u={$user}; alias={$alias}
        manifest={$manifest}
        tmp=\$(mktemp -d); trap 'rm -rf "\$tmp"' EXIT
        shopt -s nullglob
        project=("\$d"/systemd/*.service "\$d"/systemd/*.timer)
        if [ "\${#project[@]}" -gt 0 ]; then
          for f in "\${project[@]}"; do
            n=\$(basename "\$f")
            # the folder the unit was written for: its own WorkingDirectory
            w=\$(sed -n 's/^WorkingDirectory=//p' "\$f" | head -1)
            cmd=(sed -e "s|^User=.*|User=\$u|" -e "s|^Group=.*|Group=\$u|")
            if [ -n "\$w" ]; then
              if printf '%s' "\$w" | grep -qE '^/[A-Za-z0-9_./-]+\$'; then cmd+=(-e "s|\$w|\$d|g")
              else echo "step=! \$n: its WorkingDirectory has characters server-kit won't rewrite: edit it by hand"; fi
            fi
            "\${cmd[@]}" "\$f" > "\$tmp/\$n"
          done
          echo "step=\${#project[@]} unit file(s) from the project's systemd folder"
        else
        {$generated}  echo "step=the project has no systemd folder: units made from its command and how often it runs"
        fi

        # What each is, for health: timer, oneshot (run by a timer), service (keeps running).
        : > "\$tmp/manifest"
        for f in "\$tmp"/*.service "\$tmp"/*.timer; do
          n=\$(basename "\$f"); base=\${n%.*}
          case "\$n" in
            *.timer) kind=timer ;;
            *) if grep -qE '^Type=oneshot' "\$f"; then kind=oneshot; else kind=service; fi ;;
          esac
          printf '%s %s\\n' "\$kind" "\$n" >> "\$tmp/manifest"
        done

        # Units this project had before and no longer has.
        if [ -f "\$manifest" ]; then
          while read -r kind n; do
            [ -n "\$n" ] || continue
            if ! grep -qx "\$kind \$n" "\$tmp/manifest"; then
              asroot systemctl disable --now "\$n" >/dev/null 2>&1 </dev/null || true
              asroot rm -f "/etc/systemd/system/\$n" "/etc/systemd/system/\$n.d/server-kit.conf"
              echo "step=\$n removed: the project no longer has it"
            fi
          done < "\$manifest"
        fi

        {$portSetup}
        asroot install -d -m 755 /usr/local/lib/server-kit
        printf '%s\\n' {$cleanerText} | asroot tee {$cleaner} >/dev/null
        for f in "\$tmp"/*.service "\$tmp"/*.timer; do
          n=\$(basename "\$f")
          asroot install -m 644 "\$f" "/etc/systemd/system/\$n"
        {$limitBlock}        done
        asroot install -d -m 755 /etc/server-kit/units
        asroot install -m 644 "\$tmp/manifest" "\$manifest"
        asroot systemctl daemon-reload

        failed=0
        while read -r kind n; do
          case "\$kind" in
            timer) asroot systemctl enable --now "\$n" >/dev/null 2>&1 </dev/null; echo "step=\$n on (a timer)" ;;
            service) asroot systemctl enable "\$n" >/dev/null 2>&1 </dev/null; asroot systemctl restart "\$n" </dev/null; echo "step=\$n restarted" ;;
            oneshot) if ! grep -qx "timer \${n%.service}.timer" "\$tmp/manifest"; then asroot systemctl enable "\$n" >/dev/null 2>&1 </dev/null; fi ;;
          esac
        done < "\$tmp/manifest"

        # Give the long-running ones a moment to fail, if they are going to.
        sleep 3
        while read -r kind n; do
          if [ "\$kind" = service ] || [ "\$kind" = timer ]; then
            if systemctl is-active -q "\$n"; then echo "step=\$n is running"
            else failed=1; echo "error=\$n is not running: \$(asroot journalctl -u "\$n" -n 3 --no-pager -q 2>/dev/null </dev/null | cut -c1-200 | tr '\\n' ' ')"; fi
          fi
        done < "\$tmp/manifest"
        [ "\$failed" = 0 ] || exit 1
        SH;
    }
}
