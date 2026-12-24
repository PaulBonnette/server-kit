<?php

namespace PaulBonnette\ServerKit\Deploy;

use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Provision;

/**
 * A certificate for a server that Let's Encrypt can't reach, with the DNS challenge done by hand
 * (SERVER_KIT_n_DNS=manual). certbot runs on the server and, when it needs the TXT record, a hook tells
 * server-kit which one and waits until the record is in place. Caddy serves the files this puts in
 * /etc/caddy/certs. It does not renew itself: run it again within 30 days of the end.
 */
final class ManualCertificate
{
    public const DIR = '/run/server-kit-acme';

    public const HOOK = '/usr/local/lib/server-kit/acme-manual-hook.sh';

    private const PRELUDE = <<<'SH'
    set -e
    asroot() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }

    SH;

    public static function hook(): string
    {
        $d = self::DIR;

        return <<<SH
        #!/bin/sh
        # certbot --manual-auth-hook, written by server-kit: say which TXT record is needed, wait until told to go on.
        d={$d}
        printf '%s\\n%s\\n' "\$CERTBOT_DOMAIN" "\$CERTBOT_VALIDATION" > \$d/records
        : > \$d/waiting
        i=0
        while [ ! -e \$d/continue ] && [ \$i -lt 900 ]; do sleep 2; i=\$((i + 1)); done
        rm -f \$d/continue \$d/waiting
        SH."\n";
    }

    /** Installs certbot and the hook, and starts certbot in the background. */
    public static function start(Server $server): string
    {
        $host = escapeshellarg(Provision::siteHost($server));
        $hook = escapeshellarg(self::hook());
        $d = self::DIR;
        $hookPath = self::HOOK;

        return self::PRELUDE.<<<SH
        command -v certbot >/dev/null || asroot env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq certbot >/dev/null
        echo "step=certbot installed"
        asroot install -d -m 755 /usr/local/lib/server-kit
        printf '%s' {$hook} | asroot tee {$hookPath} >/dev/null
        asroot chmod 755 {$hookPath}
        asroot rm -rf {$d}
        asroot install -d -m 755 {$d}
        asroot sh -c "nohup certbot certonly --manual --preferred-challenges dns --manual-auth-hook {$hookPath} --non-interactive --agree-tos --register-unsafely-without-email --cert-name \\$1 -d \\$1 > {$d}/certbot.log 2>&1 & echo \\$! > {$d}/pid" _ {$host}
        echo "step=asking Let's Encrypt for the certificate"
        SH;
    }

    /** Waits (up to a minute) for the TXT record certbot needs: record=NAME|VALUE, or finished=1 with the log. */
    public static function waitForRecord(): string
    {
        $d = self::DIR;

        return <<<SH
        d={$d}
        for i in \$(seq 1 60); do
          if [ -e \$d/waiting ]; then echo "record=\$(sed -n 1p \$d/records)|\$(sed -n 2p \$d/records)"; exit 0; fi
          if ! kill -0 "\$(cat \$d/pid 2>/dev/null)" 2>/dev/null; then echo "finished=1"; tail -6 \$d/certbot.log 2>/dev/null | sed 's/^/log=/'; exit 0; fi
          sleep 1
        done
        echo "timeout=1"; tail -6 \$d/certbot.log 2>/dev/null | sed 's/^/log=/'
        SH;
    }

    /** The record is in place: let certbot check it, then give Caddy the files. result=ok|failed|timeout. */
    public static function finish(Server $server): string
    {
        $d = self::DIR;
        $raw = Provision::siteHost($server);
        $host = escapeshellarg($raw);
        $certs = Provision::MANUAL_CERTS;

        return self::PRELUDE.<<<SH
        d={$d}; host={$host}
        asroot touch \$d/continue
        for i in \$(seq 1 90); do kill -0 "\$(cat \$d/pid)" 2>/dev/null || break; sleep 2; done
        if kill -0 "\$(cat \$d/pid)" 2>/dev/null; then echo "result=timeout"; exit 0; fi
        live=/etc/letsencrypt/live/\$host
        if asroot test -f \$live/fullchain.pem; then
          asroot install -d -m 750 -o root -g caddy {$certs}
          asroot install -m 644 \$live/fullchain.pem {$certs}/\$host.crt
          asroot install -m 640 -g caddy \$live/privkey.pem {$certs}/\$host.key
          echo "result=ok"
          asroot openssl x509 -enddate -noout -in {$certs}/\$host.crt | sed 's/^/expires=/'
        else
          echo "result=failed"; tail -8 \$d/certbot.log 2>/dev/null | sed 's/^/log=/'
        fi
        SH;
    }
}
