<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Deploy\FinalChecks;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class FinalChecksTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-final-'.bin2hex(random_bytes(4));
        mkdir("{$this->dir}/bin", 0777, true);
        mkdir("{$this->dir}/app");
    }

    protected function tearDown(): void
    {
        Dns::$resolver = null;
        FinalChecks::$tls = null;
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function shop(array $more = [], array $config = [])
    {
        return $this->server($more + ['url' => 'shop.example.com', 'path' => "{$this->dir}/app", 'source' => 'git@github.com:you/shop.git'], $config);
    }

    /** Runs the script with stand-ins for sudo, systemctl and the database clients; returns its lines. */
    private function runScript(string $env, array $stopped = [], bool $loginWorks = true): string
    {
        file_put_contents("{$this->dir}/app/.env", $env);
        $stub = fn (string $name, string $body) => file_put_contents("{$this->dir}/bin/{$name}", "#!/usr/bin/env bash\n{$body}\n") && chmod("{$this->dir}/bin/{$name}", 0755);
        $stub('sudo', 'shift; exec "$@"');
        $stub('systemctl', 'case "$1" in list-units) echo "php8.4-fpm.service loaded active running PHP";; is-active) for s in '.implode(' ', array_map('escapeshellarg', $stopped)).'; do [ "$3" = "$s" ] && exit 3; done; [ "$3" = mariadb ] && exit 3; exit 0;; esac');
        $stub('psql', $loginWorks ? 'exit 0' : 'exit 2');
        $stub('mysql', $loginWorks ? 'exit 0' : 'exit 1');
        $process = Process::fromShellCommandline('bash -s', null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')], FinalChecks::services($this->shop()));
        $process->run();

        return $process->getOutput();
    }

    public function test_the_script_is_valid_bash_and_reports_services_and_a_working_database(): void
    {
        $this->assertTrue((new Process(['bash', '-n'], null, null, FinalChecks::services($this->shop())))->run() === 0);

        $out = $this->runScript("DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=shop\nDB_USERNAME=shop_user\nDB_PASSWORD=secret\n");
        $this->assertStringContainsString('svc=Caddy|active', $out);
        $this->assertStringContainsString('svc=PHP-FPM|active', $out);
        $this->assertStringContainsString('svc=PostgreSQL|active', $out);
        $this->assertStringContainsString('db=PostgreSQL|ok', $out);

        $says = array_column(FinalChecks::serviceResults($out, $this->shop()), 1);
        $this->assertContains('Caddy is running', $says);
        $this->assertContains("PostgreSQL database answers to the app's login", $says);
    }

    public function test_a_stopped_service_and_a_refused_login_are_failures_with_the_fix(): void
    {
        $out = $this->runScript("DB_CONNECTION=mysql\nDB_HOST=localhost\nDB_DATABASE=shop\nDB_USERNAME=u\nDB_PASSWORD=p\n", ['caddy', 'mysql'], false);
        $results = FinalChecks::serviceResults($out, $this->shop());
        $text = json_encode($results);

        $this->assertStringContainsString("Caddy isn't running", $text);
        $this->assertStringContainsString('sudo systemctl start caddy', $text);
        $this->assertStringContainsString("MySQL isn't running", $text);
        $this->assertStringContainsString("MySQL database refuses the app's login", $text);
        $this->assertStringContainsString('composer server deploy web  (resets the user and password', $text);
        $this->assertSame(3, count(array_filter($results, fn ($r) => $r[0] === 'bad')));
    }

    public function test_a_database_on_another_machine_and_a_missing_sqlite_file(): void
    {
        $remote = $this->runScript("DB_CONNECTION=pgsql\nDB_HOST=db.internal\nDB_DATABASE=shop\n");
        $this->assertStringNotContainsString('db=', $remote);

        $sqlite = $this->runScript("DB_CONNECTION=sqlite\nDB_DATABASE={$this->dir}/nothing.sqlite\n");
        $this->assertStringContainsString('db=SQLite|missing', $sqlite);
        $this->assertStringContainsString('SQLite database file is missing', json_encode(FinalChecks::serviceResults($sqlite, $this->shop())));
    }

    public function test_the_port_that_forwards_to_https(): void
    {
        $plain = $this->shop();
        $forwarding = $this->shop(['url' => 'shop.example.com:80,443'], ['http_redirect' => true]);

        $this->assertNull(FinalChecks::forwarderPort($plain), 'port 80 is closed unless the URL forwards');
        $this->assertSame(80, FinalChecks::forwarderPort($forwarding));
        $this->assertSame('ok', FinalChecks::forwarderResult($forwarding, 80, 301, 'https://shop.example.com/')[0]);
        $this->assertSame('bad', FinalChecks::forwarderResult($forwarding, 80, 200, '')[0]);
        $this->assertStringContainsString("doesn't answer", FinalChecks::forwarderResult($forwarding, 80, null, '')[1]);
    }

    public function test_the_certificate_is_judged_by_its_days_left_and_its_error(): void
    {
        $s = $this->shop();
        $now = 1_800_000_000;
        $in = fn (int $days) => ['ok' => true, 'issuer' => "Let's Encrypt", 'expires' => $now + $days * 86400];

        $this->assertSame(['ok', "https certificate valid, from Let's Encrypt, 60 days left", ''], FinalChecks::certificateResult($s, $in(60), 443, $now));
        $this->assertSame('warn', FinalChecks::certificateResult($s, $in(5), 443, $now)[0]);
        $this->assertSame('bad', FinalChecks::certificateResult($s, $in(-2), 443, $now)[0]);
        $bad = FinalChecks::certificateResult($s, ['ok' => false, 'error' => 'SSL certificate verify failed'], 443, $now);
        $this->assertSame('bad', $bad[0]);
        $this->assertStringContainsString('no HTTPS certificate yet on shop.example.com:443', $bad[1]);
        $this->assertStringContainsString("isn't trusted", $bad[1]);

        FinalChecks::$tls = fn () => $in(30);
        $this->assertSame(30, (FinalChecks::probe('shop.example.com', 443)['expires'] - $now) / 86400);
    }

    public function test_where_the_domain_points(): void
    {
        Dns::$resolver = fn () => ['203.0.113.9'];
        $this->assertSame('ok', FinalChecks::dnsResult($this->shop(['host' => '203.0.113.9']))[0]);

        Dns::$resolver = fn () => [];
        $none = FinalChecks::dnsResult($this->shop(['host' => '203.0.113.9']));
        $this->assertSame('bad', $none[0]);
        $this->assertSame('shop.example.com has no valid A record', $none[1]);
        $this->assertStringContainsString('pointing to 203.0.113.9', $none[2]);

        Dns::$resolver = fn () => ['198.51.100.4'];
        $this->assertSame('warn', FinalChecks::dnsResult($this->shop(['host' => '203.0.113.9']))[0]);

        Dns::$resolver = fn () => null;
        $this->assertNull(FinalChecks::dnsResult($this->shop()), 'could not look it up: nothing to say');
        $this->assertNull(FinalChecks::dnsResult($this->shop([], ['dns_check' => false])));
    }

    public function test_a_pi_script_is_valid_bash_and_its_lines_are_judged(): void
    {
        $pi = $this->server(['type' => 'pi-python', 'path' => '/srv/apps/sensors']);
        $this->assertTrue((new Process(['bash', '-n'], null, null, FinalChecks::pi($pi)))->run() === 0);

        $out = implode("\n", [
            'unit=service|web.service|active|0', 'unit=service|poller.service|failed|0', 'unit=service|flaky.service|active|4',
            'unit=timer|read.timer|active|0', 'unit=oneshot|read.service|failed|0', 'clock=no',
        ]);
        $results = FinalChecks::piResults($out, $pi);
        $by = fn (string $level) => array_column(array_filter($results, fn ($r) => $r[0] === $level), 1);

        $this->assertSame(['web.service is running', 'read.timer is waiting for its next run'], $by('ok'));
        $this->assertCount(2, $by('bad'));
        $this->assertStringContainsString("poller.service isn't running (failed)", implode('|', $by('bad')));
        $this->assertStringContainsString('read.service failed the last time it ran', implode('|', $by('bad')));
        $this->assertStringContainsString('flaky.service is running but has restarted 4 times', implode('|', $by('warn')));
        $this->assertStringContainsString("the clock isn't synchronized", implode('|', $by('warn')));
        $this->assertStringContainsString('journalctl -u poller.service', json_encode($results));
        $this->assertSame('warn', FinalChecks::piResults('none=1', $pi)[0][0]);
    }

    public function test_the_pi_script_reads_the_manifest_with_stand_ins(): void
    {
        $pi = $this->server(['type' => 'pi-python', 'path' => '/srv/apps/sensors']);
        $script = FinalChecks::pi($pi);
        $this->assertStringContainsString('/etc/server-kit/units/'.$pi->name, $script);

        // Run it against a manifest of our own, with a fake systemctl.
        $manifest = "{$this->dir}/manifest";
        file_put_contents($manifest, "service app.service\ntimer app.timer\noneshot job.service\n");
        file_put_contents("{$this->dir}/bin/systemctl", "#!/usr/bin/env bash\ncase \"\$1\" in is-active) [ \"\$2\" = app.service ] && echo active || echo inactive;; show) echo 0;; esac\n");
        chmod("{$this->dir}/bin/systemctl", 0755);
        file_put_contents("{$this->dir}/bin/timedatectl", "#!/usr/bin/env bash\necho yes\n");
        chmod("{$this->dir}/bin/timedatectl", 0755);
        $process = Process::fromShellCommandline('bash -s', null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')], str_replace('/etc/server-kit/units/'.$pi->name, $manifest, $script));
        $process->run();

        $this->assertStringContainsString('unit=service|app.service|active|0', $process->getOutput());
        $this->assertStringContainsString('unit=timer|app.timer|inactive|0', $process->getOutput());
        $this->assertStringContainsString('unit=oneshot|job.service|0|0', $process->getOutput());
        $this->assertStringContainsString('clock=yes', $process->getOutput());
    }

    public function test_a_pi_web_page(): void
    {
        $page = $this->server(['type' => 'pi-python-http', 'url' => 'pi.local', 'source' => 'git@github.com:you/pi-sensor.git']);
        $plain = $this->server(['type' => 'pi-python', 'path' => '/srv/apps/sensors']);

        $this->assertSame('http://pi.local/', FinalChecks::pageUrl($page));
        $this->assertNull(FinalChecks::pageUrl($plain), 'no web page on this type');
        $this->assertSame('ok', FinalChecks::pageResult($page, 'http://pi.local/', 200, 40)[0]);
        $this->assertSame('bad', FinalChecks::pageResult($page, 'http://pi.local/', 500, 40)[0]);
        $this->assertStringContainsString("doesn't answer", FinalChecks::pageResult($page, 'http://pi.local/', null, 0)[1]);
    }
}
