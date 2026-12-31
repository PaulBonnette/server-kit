<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Firewall\FirewallPlan;
use PaulBonnette\ServerKit\Firewall\FirewallPolicy;
use PaulBonnette\ServerKit\Health\Checks\Caddy;
use PaulBonnette\ServerKit\Health\Checks\Services;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class ProvisionTest extends TestCase
{
    private function policy(array $rules, array $sources = []): FirewallPolicy
    {
        return FirewallPolicy::fromConfig(['sources' => $sources + ['any' => ['0.0.0.0/0', '::/0']], 'rules' => $rules]);
    }

    public function test_ip_ranges(): void
    {
        $this->assertTrue(FirewallPolicy::inRange('192.168.1.77', '192.168.1.0/24'));
        $this->assertFalse(FirewallPolicy::inRange('192.168.2.77', '192.168.1.0/24'));
        $this->assertTrue(FirewallPolicy::inRange('10.20.30.40', '10.0.0.0/8'));
        $this->assertTrue(FirewallPolicy::inRange('172.16.5.4', '172.16.0.0/12'));
        $this->assertFalse(FirewallPolicy::inRange('172.32.5.4', '172.16.0.0/12'));
        $this->assertTrue(FirewallPolicy::inRange('203.0.113.9', '203.0.113.9'));
        $this->assertTrue(FirewallPolicy::inRange('2001:db8::1', '2001:db8::/32'));
        $this->assertFalse(FirewallPolicy::inRange('2001:db9::1', '2001:db8::/32'));
        $this->assertFalse(FirewallPolicy::inRange('192.168.1.1', '2001:db8::/32'));
    }

    public function test_allows_checks_port_protocol_and_source(): void
    {
        $policy = $this->policy([
            ['port' => 22, 'proto' => 'tcp', 'from' => ['office']],
            ['port' => '6000:6010', 'proto' => 'tcp', 'from' => ['any']],
        ], ['office' => ['198.51.100.0/24']]);

        $this->assertTrue($policy->allows('198.51.100.7', 22));
        $this->assertFalse($policy->allows('203.0.113.9', 22), 'not the office');
        $this->assertFalse($policy->allows('198.51.100.7', 22, 'udp'));
        $this->assertTrue($policy->allows('203.0.113.9', 6005));
        $this->assertFalse($policy->allows('203.0.113.9', 80));
    }

    public function test_additions_only_add_missing_rules_and_switch_on_last(): void
    {
        $policy = $this->policy([
            ['port' => 22, 'proto' => 'tcp', 'from' => ['198.51.100.10'], 'comment' => "SSH: office's"],
            ['port' => 443, 'proto' => 'tcp', 'from' => ['any']],
        ]);
        $numbered = "Status: active\n\n     To                         Action      From\n     --                         ------      ----\n[ 1] 443/tcp                    ALLOW IN    Anywhere\n";

        $plan = FirewallPlan::additions($policy, $numbered);

        $this->assertSame(['allow 22/tcp from 198.51.100.10'], $plan->summary);
        $this->assertSame('asroot ufw --force enable >/dev/null', $plan->commands[array_key_last($plan->commands)]);
        $this->assertStringContainsString("ufw allow proto tcp from '198.51.100.10' to any port '22' comment 'SSH: office'\\''s'", implode("\n", $plan->commands));
        $this->assertStringContainsString("ufw default 'deny' incoming", $plan->commands[0]);
    }

    public function test_overview_lists_every_rule_and_marks_this_connection(): void
    {
        $policy = $this->policy([
            ['port' => 22, 'proto' => 'tcp', 'from' => ['198.51.100.10', '203.0.113.5', '10.0.0.0/8']],
            ['port' => 443, 'proto' => 'tcp', 'from' => ['any']],
        ]);
        $numbered = "Status: active\n\n     To                         Action      From\n     --                         ------      ----\n[ 1] 22/tcp                     ALLOW IN    198.51.100.10\n";

        $this->assertSame([
            '✓ allow 22/tcp from 198.51.100.10 (your connection)',
            '+ allow 22/tcp from 203.0.113.5',
            '+ allow 22/tcp from 10.0.0.0/8',
            '+ allow 443/tcp from anywhere',
        ], FirewallPlan::overview($policy, $numbered, '198.51.100.10', 22), 'your own address is listed, not only what gets added');
        $this->assertSame('+ allow 22/tcp from 10.0.0.0/8 (includes your connection, 10.1.2.3)', FirewallPlan::overview($policy, '', '10.1.2.3', 22)[2]);
        $this->assertSame('+ allow 443/tcp from anywhere', FirewallPlan::overview($policy, '', '10.1.2.3', 22)[3], 'only SSH rules say it');
    }

    public function test_removals_delete_unexpected_lines_highest_number_first(): void
    {
        $policy = $this->policy([['port' => 22, 'proto' => 'tcp', 'from' => ['any']]]);
        $numbered = <<<'TXT'
        Status: active

             To                         Action      From
             --                         ------      ----
        [ 1] 22/tcp                     ALLOW IN    Anywhere
        [ 2] 8080/tcp                   ALLOW IN    Anywhere
        [ 3] 3306/tcp                   ALLOW IN    10.0.0.0/8
        [ 4] 22/tcp (v6)                ALLOW IN    Anywhere (v6)
        [ 5] 8080/tcp (v6)              ALLOW IN    Anywhere (v6)
        TXT;

        $plan = FirewallPlan::removals($policy, $numbered);

        $this->assertSame([
            'asroot ufw --force delete 5 >/dev/null',
            'asroot ufw --force delete 3 >/dev/null',
            'asroot ufw --force delete 2 >/dev/null',
        ], $plan->commands);
        // For people: top to bottom, IPv4 and IPv6 copies told apart, no repeated "remove".
        $this->assertSame([
            '8080/tcp from anywhere (IPv4)',
            '3306/tcp from 10.0.0.0/8 (IPv4)',
            '8080/tcp from anywhere (IPv6)',
        ], $plan->summary);

        $loose = FirewallPolicy::fromConfig(['rules' => [['port' => 22, 'from' => ['any']]], 'strict' => false]);
        $this->assertSame([], FirewallPlan::removals($loose, $numbered)->commands, 'not strict: keep extra rules');
    }

    public function test_php_packages_from_extensions(): void
    {
        $server = $this->server(config: [
            'standards.php.extensions' => ['bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'intl', 'mbstring', 'openssl', 'pdo', 'pdo_mysql', 'tokenizer', 'xml', 'zip'],
            'standards.php_packages' => ['php-sqlite3', 'php-redis'],
        ]);

        $this->assertSame(
            ['php-bcmath', 'php-curl', 'php-xml', 'php-intl', 'php-mbstring', 'php-mysql', 'php-zip', 'php-sqlite3', 'php-redis'],
            Provision::phpPackages($server),
        );
    }

    public function test_a_raspberry_pi_gets_capped_logs_zram_and_its_hardware(): void
    {
        $pi = $this->server(['type' => 'pi-python'], ['pi.interfaces' => ['i2c', '1wire'], 'pi.packages' => ['python3-smbus', 'python3-rpi.gpio'], 'pi.journal_max' => '50m']);
        $script = Provision::pi($pi);

        $this->assertStringContainsString("grep -qs 'Raspberry Pi' /proc/device-tree/model", $script, 'it looks at the machine, so it does nothing anywhere else');
        $this->assertStringContainsString('Storage=persistent', $script, 'logs stay on the SD card: a crash leaves them to read');
        $this->assertStringContainsString('SystemMaxUse=50M', $script);
        $this->assertStringContainsString('systemd-zram-generator', $script);
        $this->assertStringContainsString('nonint do_i2c 0', $script);
        $this->assertStringContainsString('nonint do_onewire 0', $script);
        $this->assertStringNotContainsString('do_spi', $script);
        $this->assertStringContainsString('python3-smbus python3-rpi.gpio i2c-tools', $script, 'i2c brings its tools');
        $this->assertStringContainsString('Origins-Pattern::', $script, "Raspberry Pi's own packages update too");
        $this->assertStringContainsString('/var/run/reboot-required', $script, 'a new interface needs a reboot');
        $this->assertStringNotContainsString('--no-install-recommends  ', $script);

        $plain = Provision::pi($this->server(['type' => 'pi-python']));
        $this->assertStringContainsString('SystemMaxUse=100M', $plain);
        $this->assertStringNotContainsString('raspi-config', $plain, 'no interfaces unless asked');
        $this->assertStringNotContainsString('i2c-tools', $plain);

        $off = Provision::pi($this->server(['type' => 'pi-python'], ['pi.pi_updates' => false]));
        $this->assertStringNotContainsString('Origins-Pattern', $off);

        // apt picks the build: nothing names an architecture
        $this->assertStringNotContainsString('armhf', str_replace('dpkg --print-architecture', '', $script));
        $this->assertStringNotContainsString('arm64', $script);

        $this->assertStringContainsString('logs kept on the SD card', implode("\n", Provision::summary($pi)));
    }

    public function test_pi_settings_are_checked(): void
    {
        foreach ([['pi.interfaces' => ['uart']], ['pi.packages' => ['python3; reboot']]] as $config) {
            try {
                Provision::pi($this->server(['type' => 'pi-python'], $config));
                $this->fail('a bad pi setting should be refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('100M', Provision::piJournalMax($this->server(['type' => 'pi-python'], ['pi.journal_max' => 'lots'])));
    }

    public function test_service_patterns(): void
    {
        $check = new Services;
        $server = $this->server(config: ['standards.services' => ['nginx', 'php*-fpm']]);

        $this->assertStringContainsString("'php*-fpm'", $check->command($server));
        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("nginx=active\nphp*-fpm=active"))->status);
        $this->assertSame('php*-fpm is not found', $check->evaluate($server, new Output("nginx=active\nphp*-fpm="))->message);
    }

    public function test_scripts_are_valid_bash(): void
    {
        $laravel = $this->server(['path' => '/var/www/app'], ['standards.node' => '22']);
        $python = $this->server(['type' => 'pi-python', 'path' => '/home/pi/app']);

        foreach ([
            Provision::inspect(), Provision::base(), Provision::base(false), Provision::laravel($laravel), Provision::hostname($laravel),
            Provision::laravel($this->server()), Provision::python($python), Provision::python($this->server(['type' => 'pi-python'])),
            Provision::pi($this->server(['type' => 'pi-python'], ['pi.interfaces' => ['i2c', 'spi'], 'pi.packages' => ['python3-smbus', 'python3-rpi.gpio'], 'pi.pi_updates' => false])), Provision::pi($this->server(['type' => 'pi-python'])),
            Provision::firewallStatus(), Provision::firewallOff(), Provision::ufw(), Provision::storagePermissions($this->server(['path' => '/var/www/app'])), Provision::commands(['asroot true'], 'done'),
            (new Services)->command($laravel),
            $this->caddy($this->server(['path' => '/var/www/app', 'url' => 'https://example.com']), fn () => ['203.0.113.9']), Provision::caddy($laravel),
            Provision::nginx($this->server(['type' => 'laravel-nginx', 'path' => '/var/www/app', 'url' => 'example.com', 'dns' => 'cloudflare', 'dns_token' => str_repeat('a', 40)])), Provision::laravel($this->server(['path' => '/var/www/app'], ['standards.services' => ['cron']])),
            (new Caddy)->command($this->server(['url' => 'https://example.com'])), (new Caddy)->command($laravel),
        ] as $script) {
            $file = tempnam(sys_get_temp_dir(), 'sk');
            file_put_contents($file, $script);
            exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
            unlink($file);
            $this->assertSame(0, $code, implode("\n", $out)."\n".$script);
        }
    }

    public function test_storage_is_writable_by_the_app_user_and_php(): void
    {
        $server = $this->server(['path' => '/var/www/app']);
        $fix = Provision::storagePermissions($server);
        $this->assertStringContainsString('find storage \\( ! -user www-data -o ! -group www-data \\) -print -exec chown -h www-data:www-data', $fix, 'Blade touch()es compiled views: only the owner may');
        $this->assertStringContainsString('-exec chown -h "$a":www-data', $fix, 'bootstrap/cache is the app user\'s');
        $this->assertStringContainsString("a='deploy'", $fix);
        $this->assertStringContainsString('-type d ! -perm 2770 -print -exec chmod 2770', $fix);
        $this->assertStringContainsString('-type f ! -perm 0660 -print -exec chmod 0660', $fix);
        $this->assertStringNotContainsString('+t', $fix, 'no sticky bit: each side deletes the other\'s files');

        $setup = Provision::laravel($server);
        $this->assertStringContainsString('UMask=0007', $setup, 'files PHP-FPM creates are group-writable');
        $this->assertStringContainsString('* * * * * umask 007; cd', $setup, 'and so are the scheduler\'s');
        $this->assertStringContainsString('storage permissions:', $setup, 'setup puts an existing app right');
        $this->assertLessThan(strpos($setup, 'storage permissions:'), strpos($setup, 'app folder $app'));
    }

    public function test_setup_sets_php_upload_limits_once(): void
    {
        $script = Provision::laravel($this->server([], ['standards.php.upload_max_filesize' => '100m', 'standards.php.post_max_size' => '1; rm -rf /']));
        $start = strpos($script, '# Upload limits');
        $block = substr($script, $start, strpos($script, 'if command -v composer') - $start);
        $this->assertStringContainsString("'100M'", $block, 'sizes are upper-cased');
        $this->assertStringContainsString("'80M'", $block, 'anything but a size falls back to the standard');
        $this->assertStringNotContainsString('rm -rf', $block);

        // Run it, with /etc/php in a folder of its own and systemctl written down instead of run.
        $root = sys_get_temp_dir().'/sk-php-'.getmypid();
        mkdir("{$root}/etc/php/8.5/fpm/conf.d", 0777, true);
        mkdir("{$root}/etc/php/8.5/cli/conf.d", 0777, true);
        $run = "asroot() { \"\$@\"; }\nsystemctl() { echo \"systemctl \$*\" >> {$root}/calls; }\n".str_replace('/etc/php/', "{$root}/etc/php/", $block);
        $twice = fn () => [shell_exec('bash -c '.escapeshellarg($run).' 2>&1'), shell_exec('bash -c '.escapeshellarg($run).' 2>&1')];
        [$first, $second] = $twice();

        $this->assertSame("upload_max_filesize = 100M\npost_max_size = 80M\n", file_get_contents("{$root}/etc/php/8.5/fpm/conf.d/99-server-kit.ini"));
        $this->assertFileDoesNotExist("{$root}/etc/php/8.5/cli/conf.d/99-server-kit.ini", 'only PHP-FPM serves uploads');
        $this->assertStringContainsString('step=PHP 8.5 accepts uploads up to 100M a file, 80M a request', $first);
        $this->assertSame("systemctl restart php8.5-fpm\n", file_get_contents("{$root}/calls"), 'restarted once, the first time');
        $this->assertSame('', trim((string) $second), 'nothing to change the second time');
        exec('rm -rf '.escapeshellarg($root));
    }

    public function test_setup_runs_queue_workers_as_the_app_user(): void
    {
        $server = $this->server(['path' => '/var/www/app'], ['app.queue_workers' => 2]);
        $setup = Provision::laravel($server);

        $this->assertStringContainsString('User=deploy', $setup);
        $this->assertStringContainsString('Group=www-data', $setup);
        $this->assertStringContainsString('UMask=0007', substr($setup, strpos($setup, 'server-kit-queue@')), 'logs and caches it writes stay writable for PHP-FPM');
        $this->assertStringContainsString('Restart=always', $setup, 'queue:restart at a deploy stops them: they come back with the new code');
        $this->assertStringContainsString('exec php artisan queue:work --sleep=3 --tries=3 --max-time=3600', $setup);
        $this->assertStringContainsString('cd /var/www/app/current 2>/dev/null || cd /var/www/app;', $setup);
        $this->assertStringContainsString('n=2', $setup);
        $this->assertContains('2 queue workers as deploy: php artisan queue:work --sleep=3 --tries=3 --max-time=3600 (systemd server-kit-queue-web@N, restarted at each deploy)', Provision::summary($server));

        $file = tempnam(sys_get_temp_dir(), 'sk');
        file_put_contents($file, $setup);
        exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
        unlink($file);
        $this->assertSame(0, $code, implode("\n", $out));

        $none = Provision::laravel($this->server(['path' => '/var/www/app']));
        $this->assertStringContainsString('n=0', $none, 'none: any setup started are stopped');
        $this->assertStringNotContainsString('queue worker', implode("\n", Provision::summary($this->server(['path' => '/var/www/app']))));

        $this->assertStringContainsString('exec php artisan queue:work --queue=high,default,emails --sleep=3', Provision::laravel($this->server(['path' => '/var/www/app'], ['app.queue_workers' => 2, 'app.queues' => 'high,default,emails'])), 'every worker serves all the queues, first one first');
        $this->assertSame('queue:work --queue=high,default --sleep=3 --tries=3 --max-time=3600', Provision::queueCommand($this->server(config: ['app.queues' => ['high', 'default']])));
        $this->assertSame('queue:work --queue=emails', Provision::queueCommand($this->server(config: ['app.queue_command' => 'queue:work --queue=emails', 'app.queues' => 'high'])), 'the command names its own');
        $this->assertSame('horizon', Provision::queueCommand($this->server(config: ['app.queue_command' => 'horizon', 'app.queues' => 'high'])), 'Horizon has its own queue config');
        $this->assertStringContainsString('exec php artisan horizon"', Provision::laravel($this->server(['path' => '/var/www/app'], ['app.queue_workers' => 1, 'app.queue_command' => 'horizon'])));
        $this->assertStringContainsString('error=queue workers need', Provision::laravel($this->server(['path' => '/var/www/my app'], ['app.queue_workers' => 1])));
        $this->expectException(\InvalidArgumentException::class);
        Provision::queueCommand($this->server(config: ['app.queue_command' => 'queue:work; rm -rf /']));
    }

    public function test_caddy_keeps_an_access_log_for_two_weeks(): void
    {
        $here = fn () => ['203.0.113.9'];
        $script = Provision::caddy($this->server(['path' => '/var/www/app', 'url' => 'https://example.com']));

        $this->assertStringContainsString("output file /var/log/caddy/access.log {\nroll_disabled", str_replace("\t", '', $script));
        $this->assertStringContainsString('format json', $script);
        $this->assertStringContainsString('install -d -o caddy -g caddy -m 750 /var/log/caddy', $script, 'only Caddy and root read it');
        $this->assertStringContainsString("rotate 14\n", str_replace("\t", '', $script));
        $this->assertStringContainsString("maxage 14\n", str_replace("\t", '', $script));
        $this->assertStringContainsString('/etc/logrotate.d/server-kit-caddy', $script);

        $week = Provision::caddy($this->server(['path' => '/var/www/app', 'url' => 'https://example.com'], ['app.access_log' => ['keep_days' => 7]]));
        $this->assertStringContainsString("rotate 7\n", str_replace("\t", '', $week));

        $off = Provision::caddy($this->server(['path' => '/var/www/app', 'url' => 'https://example.com'], ['app.access_log' => null]));
        $this->assertStringNotContainsString('access.log', $off);
        $this->assertNull(Provision::accessLogDays($this->server(config: ['app.access_log' => null])));
    }

    public function test_setup_installs_goaccess_where_caddy_keeps_an_access_log(): void
    {
        $this->assertTrue(Provision::hasStats($this->server(['path' => '/var/www/app'])));
        $this->assertFalse(Provision::hasStats($this->server(['path' => '/var/www/app'], ['app.access_log' => null])));
        $this->assertFalse(Provision::hasStats($this->server(['type' => 'pi-python'])));
        $this->assertFalse(Provision::hasStats($this->server(config: ['standards.services' => ['nginx']])));

        $script = Provision::goaccess();
        $this->assertStringContainsString('command -v goaccess', $script, 'safe to run again');
        $this->assertStringContainsString('apt_get install --no-install-recommends goaccess', $script);
    }

    public function test_caddy_serves_the_domain_over_443_and_port_80_only_redirects(): void
    {
        $here = fn () => ['203.0.113.9'];
        $script = Provision::caddy($this->server(['path' => '/var/www/app', 'url' => 'https://example.com:80,443']));

        $this->assertStringContainsString("\nexample.com {", $script);
        $this->assertStringContainsString('disable_http_challenge', $script);
        $this->assertStringContainsString('auto_https disable_redirects', $script);
        $this->assertStringContainsString('Restart=on-failure', $script);
        $this->assertStringContainsString("http://example.com {\n\tredir https://example.com{uri} permanent\n}", $script);
        $this->assertStringContainsString('header ?Strict-Transport-Security "max-age=31536000"', $script);
        $this->assertStringContainsString('header ?Referrer-Policy "strict-origin-when-cross-origin"', $script);
        $this->assertStringContainsString('header ?X-Content-Type-Options "nosniff"', $script);
        $this->assertStringContainsString('header ?X-Frame-Options "SAMEORIGIN"', $script);
        // The site file is one quoted shell word, so its own quotes are escaped in the script.
        $this->assertStringContainsString(substr(escapeshellarg('header ?Content-Security-Policy "frame-ancestors \'self\'; base-uri \'self\'; object-src \'none\'"'), 1, -1), $script);
        $off = Provision::caddy($this->server(['path' => '/var/www/app', 'url' => 'https://example.com']));   // no :80,443: port 80 stays closed
        $this->assertStringNotContainsString('http://example.com', $off);
        $this->assertStringNotContainsString('Strict-Transport-Security', $off);
        $this->assertStringContainsString('caddy validate', $script, 'a broken Caddyfile is never installed');
        $this->assertStringContainsString("@otherPhp {\n\t\tpath *.php\n\t\tnot path /index.php\n\t}\n\trespond @otherPhp 404\n\tphp_fastcgi", $script, 'an uploaded .php never runs: only index.php');

        $none = Provision::caddy($this->server(['path' => '/var/www/app']));
        $this->assertStringNotContainsString('php_fastcgi', $none, 'no domain: no site');

        $bad = Provision::caddy($this->server(['path' => "/var/www/a'pp", 'url' => 'https://example.com']));
        $this->assertStringContainsString('error=', $bad);
    }

    public function test_www_is_added_only_when_its_dns_points_here(): void
    {
        $server = $this->server(['path' => '/var/www/app', 'url' => 'https://example.com']);

        $same = $this->caddy($server, fn () => ['203.0.113.9']);
        $this->assertStringContainsString("www.example.com {\n\tredir https://example.com{uri} permanent", $same);
        $this->assertStringContainsString('www.example.com redirects to example.com', $same);

        $elsewhere = $this->caddy($server, fn (string $name) => $name === 'example.com' ? ['203.0.113.9'] : ['198.51.100.1']);
        $this->assertStringNotContainsString('www.example.com {', $elsewhere);
        $this->assertStringContainsString('Add a CNAME www.example.com → example.com', $elsewhere);

        $missing = $this->caddy($server, fn (string $name) => $name === 'example.com' ? ['203.0.113.9'] : []);
        $this->assertStringNotContainsString('www.example.com {', $missing);

        $www = $this->caddy($this->server(['path' => '/var/www/app', 'url' => 'https://www.example.com']), fn () => ['203.0.113.9']);
        $this->assertStringContainsString("example.com {\n\tredir https://www.example.com{uri} permanent", $www, 'a www. domain gets the bare one');

        $sub = $this->caddy($this->server(['path' => '/var/www/app', 'url' => 'https://app.example.com']), fn () => ['203.0.113.9']);
        $this->assertStringNotContainsString('www.app.example.com', $sub, 'subdomains get no www.');

        $this->assertSame('www.example.com', Provision::alias('example.com'));
        $this->assertSame('example.com', Provision::alias('www.example.com'));
        $this->assertNull(Provision::alias('app.example.com'));
        $this->assertNull(Provision::alias('www.app.example.com'));
    }

    public function test_web_server_follows_standards_services(): void
    {
        $caddy = $this->server(['path' => '/var/www/app']);
        $nginx = $this->server(['path' => '/var/www/app'], ['standards.services' => ['nginx', 'php*-fpm', 'cron']]);
        $none = $this->server(['path' => '/var/www/app'], ['standards.services' => ['php*-fpm', 'cron']]);

        $this->assertSame('caddy', Provision::webServer($caddy), 'the default');
        $this->assertSame('nginx', Provision::webServer($nginx));
        $this->assertNull(Provision::webServer($none));

        $this->assertStringContainsString('install --no-install-recommends caddy', Provision::laravel($caddy));
        $this->assertStringNotContainsString('install --no-install-recommends nginx', Provision::laravel($caddy));

        $this->assertStringContainsString('install --no-install-recommends nginx', Provision::laravel($nginx));
        $this->assertStringNotContainsString('install --no-install-recommends caddy', Provision::laravel($nginx), 'no Caddy');
        $this->assertStringNotContainsString('disable --now nginx', Provision::laravel($nginx), 'nginx is left running');

        $this->assertStringContainsString('no web server', Provision::laravel($none));
    }

    public function test_the_app_user_runs_the_app_without_sudo(): void
    {
        $script = Provision::laravel($this->server(['path' => '/var/www/app']));

        $this->assertStringContainsString("a='deploy'", $script);
        $this->assertStringContainsString('error=logged in as $a, the app user', $script, 'never set up while logged in as the app user');
        $this->assertStringContainsString('rm -f "/etc/sudoers.d/90-server-kit-$a"', $script);
        $this->assertStringContainsString('gpasswd -d "$a"', $script);
        $this->assertStringContainsString('install -d -m 2775 -o "$a" -g www-data', $script);
        $this->assertStringContainsString('asroot crontab -u "$a" -', $script, 'the scheduler runs as the app user');

        $this->expectException(\InvalidArgumentException::class);
        Provision::appUser($this->server(config: ['app.user' => 'root']));
    }

    public function test_setup_summary_says_what_will_be_installed(): void
    {
        $site = $this->server(['path' => '/var/www/app', 'url' => 'https://example.com'], ['standards.php.extensions' => ['curl', 'intl', 'ctype']]);
        $this->assertSame([
            'Caddy serving https://example.com once its DNS points here (and www.example.com too, if it does): certificate over port 443, renews itself',
            'PHP-FPM with curl, intl, sqlite3, its workers sized from the server\'s RAM',
            'Composer',
            'app user deploy: runs the app, no sudo (taken away if it has any)',
            'app folder /var/www/app, owned by deploy, with the Laravel scheduler in its crontab',
            'access log for composer server stats (GoAccess), kept 14 days, and daily visitor numbers kept for trends (no addresses)',
        ], Provision::summary($site));
        $this->assertNotContains('access log for composer server stats (GoAccess), kept 14 days, and daily visitor numbers kept for trends (no addresses)',
            Provision::summary($this->server(['path' => '/var/www/app'], ['app.access_log' => null])), 'no log: no GoAccess');

        $nginx = Provision::summary($this->server(config: ['standards.services' => ['nginx'], 'standards.node' => '24', 'selftest' => true]));
        $this->assertStringStartsWith('nginx, serving nothing until', $nginx[0]);
        $this->assertSame('Composer, Node and npm', $nginx[2]);
        $this->assertStringStartsWith('app folder /var/www/', $nginx[4]);

        $this->assertStringStartsWith('no web server', Provision::summary($this->server(config: ['standards.services' => ['cron']]))[0]);
        $this->assertStringStartsWith("Caddy, serving nothing until there's a domain", Provision::summary($this->server())[0]);
        $this->assertSame(
            ['python3 with venv and pip, git',
                'app folder /home/pi/app, owned by the user web (runs the project: no password, no sudo)', ...Provision::piSummary($this->server(['type' => 'pi-python']))],
            Provision::summary($this->server(['type' => 'pi-python', 'path' => '/home/pi/app'])),
        );

        $own = Provision::summary($this->server(config: ['standards.services' => ['caddy', 'php*-fpm', 'cron', 'redis-server']]));
        $this->assertSame('not installed by setup, only checked by health: redis-server', end($own));
    }

    public function test_the_domain_is_left_out_until_it_points_here(): void
    {
        $server = $this->server(['path' => '/var/www/app', 'url' => 'https://example.com']);

        $here = $this->caddy($server, fn () => ['203.0.113.9']);
        $this->assertStringContainsString("\nexample.com {", $here);
        $this->assertStringContainsString('example.com → 203.0.113.9', $here);

        foreach ([
            'elsewhere' => [fn () => ['198.51.100.4'], 'example.com points to 198.51.100.4, not web (203.0.113.9): update its A record'],
            'no record' => [fn () => [], 'example.com has no DNS record yet: add an A record pointing to 203.0.113.9'],
            'cloudflare' => [fn () => ['104.21.3.4'], 'proxy (104.21.3.4): set its record to DNS only'],
        ] as $case => [$resolve, $says]) {
            $script = $this->caddy($server, $resolve);
            $this->assertStringNotContainsString("\nexample.com {", $script, "{$case}: no site, so no certificate attempts fail");
            $this->assertStringContainsString($says, $script, $case);
            $this->assertStringContainsString('left out of Caddy until it points here', $script, $case);
        }

        // Can't tell (lookup failed, or the server is reached over the LAN or a VPN): serve it anyway.
        $this->assertStringContainsString("\nexample.com {", $this->caddy($server, fn () => null));
        $lan = $this->server(['host' => '192.168.1.40', 'user' => 'deploy', 'path' => '/var/www/app', 'url' => 'https://example.com']);
        $this->assertStringContainsString("\nexample.com {", $this->caddy($lan, fn () => ['198.51.100.4']));

        // A Reserved IP or load balancer in front: the check can be switched off.
        $front = $this->server(['path' => '/var/www/app', 'url' => 'https://example.com'], ['app.dns_check' => false]);
        $this->assertStringContainsString("\nexample.com {", $this->caddy($front, fn () => ['198.51.100.4']));

        // Right IPv4, plus an IPv6 address that may be an old server's.
        $this->assertStringContainsString('(also 2001:db8::9: if that isn', $this->caddy($server, fn () => ['203.0.113.9', '2001:db8::9']));
    }

    public function test_hostname_is_the_server_name_and_survives_reboots(): void
    {
        $this->assertSame('web', Provision::hostnameFor($this->server()), 'its name in server-kit');
        $this->assertSame('box-1', Provision::hostnameFor($this->server(config: ['hostname' => 'Box-1'])));
        $this->assertNull(Provision::hostnameFor($this->server(config: ['hostname' => false])));
        $this->assertNull(Provision::hostnameFor($this->server(config: ['hostname' => 'not_valid'])));
        $this->assertNull(Provision::hostnameFor($this->server(['host' => 'garden-pi.local', 'user' => 'deploy'])), '.local names come from the hostname');

        $script = Provision::hostname($this->server());
        $this->assertStringContainsString("want='web'", $script);
        $this->assertStringContainsString('hostnamectl set-hostname', $script);
        $this->assertStringContainsString('127.0.1.1 $want', $script, 'sudo can resolve it');
        $this->assertStringContainsString("preserve_hostname: true\nmanage_etc_hosts: false", $script, "cloud-init won't put the droplet name back");
        $this->assertSame('', Provision::hostname($this->server(config: ['hostname' => false])));

        // The /etc/hosts edit, run on a copy: the provider's name is replaced, other lines stay.
        $dir = sys_get_temp_dir().'/sk-hosts-'.getmypid();
        @mkdir($dir);
        file_put_contents("{$dir}/hosts", "127.0.0.1 localhost\n127.0.1.1 ubuntu-s-1vcpu-512mb-10gb-nyc1 ubuntu-s-1vcpu-512mb-10gb-nyc1\n::1 ip6-localhost\n");
        $edit = preg_replace('/^if \[ "\$old".*/ms', '', substr($script, strpos($script, "want='web'")));
        $p = new Process(['bash', '-c', 'asroot() { "$@"; }; '.str_replace('/etc/hosts', "{$dir}/hosts", $edit)]);
        $p->run();
        $this->assertSame("127.0.0.1 localhost\n127.0.1.1 web\n::1 ip6-localhost\n", file_get_contents("{$dir}/hosts"), $p->getErrorOutput());
        (new Process(['rm', '-rf', $dir]))->run();
    }

    public function test_port_80_is_closed_unless_the_url_says_it_forwards(): void
    {
        $default = FirewallPolicy::fromConfig((array) $this->server(['path' => '/var/www/app', 'url' => 'example.com'])->setting('firewall'));
        $this->assertFalse($default->allows('203.0.113.50', 80));
        $this->assertTrue($default->allows('203.0.113.50', 443));

        $forwarding = FirewallPolicy::fromConfig((array) $this->server(['path' => '/var/www/app', 'url' => 'example.com:80,443'])->setting('firewall'));
        $this->assertTrue($forwarding->allows('203.0.113.50', 80));
        $this->assertTrue($forwarding->allows('203.0.113.50', 443));
    }

    public function test_a_domain_that_serves_plain_http_elsewhere_gets_no_redirect(): void
    {
        $config = require __DIR__.'/../../config/server-kit.php';
        $config['servers'] = [
            'shop' => ['host' => '203.0.113.9', 'user' => 'deploy', 'url' => 'example.com:80,443', 'source' => '~/shop'],
            'old' => ['host' => '203.0.113.9', 'user' => 'deploy', 'url' => 'http://example.com:80', 'source' => '~/old'],
        ];
        $all = (new ServerRepository($config))->all();

        $this->assertFalse($all['shop']->setting('app.http_redirect'));
    }

    /** Provision::caddy() with DNS answering from $resolve. */
    private function caddy(Server $server, callable $resolve): string
    {
        Dns::$resolver = $resolve;

        return Provision::caddy($server);
    }

    public function test_gd_is_a_standard_php_extension(): void
    {
        $server = $this->server();
        $this->assertContains('gd', (array) $server->setting('standards.php.extensions'));
        $this->assertContains('php-gd', Provision::phpPackages($server));
        $this->assertStringContainsString("'php-gd'", Provision::laravel($server));
    }
}
