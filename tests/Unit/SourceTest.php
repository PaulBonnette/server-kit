<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Deploy\Source;
use PaulBonnette\ServerKit\Deploy\Upload;
use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;

class SourceTest extends TestCase
{
    public function test_a_source_is_a_git_address_or_a_folder(): void
    {
        $git = Source::parse('git@github.com:you/pi-sensor.git');
        $this->assertTrue($git->isGit());
        $this->assertSame('pi-sensor', $git->project());

        foreach (['~/pi-sensor', '/home/you/pi-sensor', './pi-sensor', '../pi-sensor'] as $value) {
            $this->assertTrue(Source::parse($value)->isFolder(), $value);
        }
        $this->assertSame('pi-sensor', Source::parse('/home/you/pi-sensor')->project());
        $this->assertSame('/home/you/pi-sensor', Source::parse('/home/you/pi-sensor/')->folder() === '/home/you/pi-sensor' ? '/home/you/pi-sensor' : 'wrong');

        $this->expectException(InvalidArgumentException::class);
        Source::parse('pi-sensor');
    }

    public function test_a_relative_folder_is_relative_to_the_project_and_home_is_expanded(): void
    {
        $this->assertSame('/work/ops/../pi-sensor', Source::parse('../pi-sensor')->folder('/work/ops'));
        $_SERVER['HOME'] = '/home/you';
        putenv('HOME=/home/you');
        $this->assertSame('/home/you/pi-sensor', Source::parse('~/pi-sensor')->folder());
    }

    public function test_the_server_reads_source_and_the_old_repo_name(): void
    {
        $new = $this->server(['type' => 'pi-python', 'source' => '~/pi-sensor']);
        $old = $this->server(['type' => 'pi-python', 'repo' => 'git@github.com:you/pi-sensor.git']);

        $this->assertTrue(Source::of($new)->isFolder());
        $this->assertTrue(Source::of($old)->isGit());
        $this->assertTrue(Source::of($this->server(['type' => 'pi-python']))->isOrigin());
        $this->assertSame('/srv/apps/pi-sensor', PythonDeploy::path($new));
        $this->assertSame('/srv/apps/pi-sensor', PythonDeploy::path($old));
    }

    public function test_a_source_that_is_neither_is_refused_with_its_setting_name(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SERVER_KIT_n_SOURCE');
        $this->server(['type' => 'pi-python', 'source' => 'nonsense']);
    }

    public function test_the_upload_runs_rsync_as_the_app_user_and_leaves_the_servers_own_files(): void
    {
        $server = $this->server(['type' => 'pi-python', 'source' => '~/pi-sensor', 'user' => 'admin', 'host' => '192.168.1.136']);
        $command = Upload::command(new Ssh(['BatchMode' => 'yes']), $server, '/home/you/pi-sensor', '/srv/apps/pi-sensor', 'pi');

        $this->assertSame('rsync', $command[0]);
        $this->assertContains('--delete', $command);
        $this->assertContains('--rsync-path=sudo -n -u \'pi\' -H rsync', $command);
        $this->assertContains('--filter=:- .gitignore', $command);
        $this->assertContains('--exclude=/.env', $command);
        $this->assertContains('--exclude=/.venv/', $command);
        $this->assertContains('--exclude=.git/', $command);
        $this->assertSame('/home/you/pi-sensor/', $command[count($command) - 2]);
        $this->assertSame('admin@192.168.1.136:/srv/apps/pi-sensor/', $command[count($command) - 1]);
        $e = $command[array_search('-e', $command, true) + 1];
        $this->assertStringContainsString('BatchMode=yes', $e);
        $this->assertStringNotContainsString('admin@', $e, 'the destination is left to rsync');
    }

    public function test_a_laravel_upload_keeps_what_the_server_and_composer_make(): void
    {
        $excludes = Upload::excludes($this->server());

        foreach (['/vendor/', '/storage/', '/.env', '/bootstrap/cache/', '/public/build/'] as $pattern) {
            $this->assertContains($pattern, $excludes);
        }
    }

    public function test_rsync_statistics_are_read(): void
    {
        $this->assertSame(12, Upload::transferred("Number of files: 40\nNumber of regular files transferred: 12\n"));
        $this->assertSame(1234, Upload::transferred('Number of files transferred: 1,234'));
        $this->assertSame(0, Upload::transferred('nothing'));
    }

    public function test_the_app_folder_follows_the_source(): void
    {
        $this->assertSame('/srv/apps/pi-sensor', $this->folder(['type' => 'pi-python', 'source' => 'git@github.com:you/pi-sensor.git']));
        $this->assertSame('/srv/apps/pi-sensor', $this->folder(['type' => 'pi-python', 'source' => '~/pi-sensor']));
        $this->assertSame('/srv/apps/sensors', $this->folder(['type' => 'pi-python'], 'sensors'));
        $this->assertSame('/var/www/my-site', $this->folder(['type' => 'laravel-caddy', 'source' => 'git@github.com:you/My_Site.git']));
        $this->assertSame('/var/www/'.basename(\PaulBonnette\ServerKit\Project::path()), $this->folder(['type' => 'laravel-caddy']) ?? '', 'no source: this project');
    }

    public function test_server_kit_n_path_in_env_is_refused_and_says_what_to_do(): void
    {
        $servers = \PaulBonnette\ServerKit\Servers\ServerList::fromEnv([
            'SERVER_KIT_1_ALIAS' => 'pi', 'SERVER_KIT_1_HOST' => '192.0.2.1', 'SERVER_KIT_1_USER' => 'deploy', 'SERVER_KIT_1_TYPE' => 'pi-python', 'SERVER_KIT_1_PATH' => '/home/x/app',
        ]);
        $this->assertSame('/home/x/app', $servers['pi']['env_path']);

        config(['server-kit.servers' => $servers]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Remove the SERVER_KIT_n_PATH line');
        (new ServerRepository((array) config('server-kit')))->find('pi');
    }

    /** @param  array<string, mixed>  $entry */
    private function folder(array $entry, string $name = 'x'): ?string
    {
        config(['server-kit.servers' => [$name => ['host' => '192.0.2.1', 'user' => 'deploy',] + $entry]]);

        return (new ServerRepository((array) config('server-kit')))->find($name)->path;
    }

    public function test_the_source_has_no_port(): void
    {
        $this->assertSame('shop', Source::parse('git@github.com:you/shop.git')->project());
        $this->assertSame('docs', Source::parse('~/docs')->project());
        $this->assertFalse(method_exists(Source::class, 'port'), 'where the site answers is the URL, not the source');
    }

    public function test_a_port_at_the_end_of_a_source_is_an_error_that_says_what_to_edit(): void
    {
        foreach (['git@github.com:you/shop.git:80', 'git@github.com:you/shop.git:4430', '~/shop:80', 'https://github.com/you/shop.git:8443'] as $value) {
            try {
                Source::parse($value);
                $this->fail("{$value} was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('remove :', $e->getMessage());
                $this->assertStringContainsString('SERVER_KIT_n_URL', $e->getMessage());
            }
        }
        $this->assertSame('shop', Source::parse('ssh://git@github.com:2222/you/shop.git')->project(), 'a port inside an address is fine');

        // and a server entry with one stops everything that reads servers, naming the server
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Server 'x'");
        config(['server-kit.servers' => ['x' => ['host' => '192.0.2.1', 'user' => 'deploy', 'url' => 'example.com:80', 'source' => 'git@github.com:you/shop.git:80']]]);
        (new ServerRepository((array) config('server-kit')))->find('x');
    }

    public function test_the_port_is_read_from_the_end_of_the_url(): void
    {
        $port = [\PaulBonnette\ServerKit\Setup\Provision::class, 'urlPort'];
        $this->assertSame(4430, $port('shop.example.com:4430'));
        $this->assertSame(4430, $port('https://shop.example.com:4430/'));
        $this->assertSame(80, $port('http://shop.example.com:80'));
        $this->assertNull($port('shop.example.com'));
        $this->assertNull($port('https://shop.example.com/a:4430'), 'only after the host');
        $this->assertNull($port(null));

        $site = fn (string $url) => \PaulBonnette\ServerKit\Setup\Provision::sitePort($this->server(['url' => $url, 'source' => 'git@github.com:you/shop.git']));
        $this->assertSame(443, $site('shop.example.com'));
        $this->assertSame(4430, $site('shop.example.com:4430'));
        $this->assertSame(80, $site('http://shop.example.com:80'));
        $this->assertSame(80, $site('shop.example.com:80'));
    }

    public function test_port_80_is_plain_http_whatever_scheme_was_typed_and_waits_for_no_certificate(): void
    {
        $url = fn (string $value) => $this->server(['url' => $value, 'source' => 'git@github.com:you/shop.git'])->url;
        $this->assertSame('http://example.com:80', $url('http://example.com:80'));
        $this->assertSame('http://example.com:80', $url('example.com:80'));
        $this->assertSame('https://example.com', $url('https://example.com'));

        $script = fn (string $value) => \PaulBonnette\ServerKit\Setup\Provision::caddy($this->server(['url' => $value, 'source' => 'git@github.com:you/shop.git']));
        // the certificate wait is guarded by the domain: empty for a plain site, so it never runs
        $this->assertStringContainsString("if [ -n '' ] && systemctl is-active -q caddy", $script('example.com:80'));
        $this->assertStringContainsString("if [ -n 'example.com' ] && systemctl is-active -q caddy", $script('example.com'));
        $this->assertStringNotContainsString('redir https', $script('example.com:80'), 'port 80 forwards nowhere');
    }

    public function test_https_with_port_80_and_http_without_it_are_errors_at_once(): void
    {
        foreach ([
            ['https://example.com:80', 'port 80 is plain http', 'http://example.com:80'],
            ['https://example.com:80/', 'port 80 is plain http', 'https://example.com for a site with a certificate'],
            ['http://example.com', 'has no port', 'http://example.com:80'],
            ['http://example.com/', 'has no port', 'https://example.com for a site with a certificate'],
        ] as [$url, $says, $fix]) {
            config(['server-kit.servers' => ['x' => ['host' => '192.0.2.1', 'user' => 'deploy', 'url' => $url, 'source' => 'git@github.com:you/shop.git']]]);
            try {
                (new ServerRepository((array) config('server-kit')))->find('x');
                $this->fail("{$url} was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString("Server 'x'", $e->getMessage());
                $this->assertStringContainsString($says, $e->getMessage());
                $this->assertStringContainsString($fix, $e->getMessage());
            }
        }
        // the right spellings
        foreach (['example.com', 'https://example.com', 'https://example.com:4430', 'example.com:80', 'http://example.com:80'] as $ok) {
            $this->assertNotNull($this->server(['url' => $ok, 'source' => 'git@github.com:you/shop.git'])->url, $ok);
        }
    }

    public function test_ports_are_for_web_apps_and_must_make_sense(): void
    {
        foreach ([
            [['type' => 'pi-python', 'url' => 'pi.local:8080'], 'opens no port but SSH'],
            [['url' => 'example.com:70000'], 'a port is 1 to 65535'],
            [['url' => 'http://example.com:8080'], 'http:// only works on port 80'],
        ] as [$entry, $message]) {
            config(['server-kit.servers' => ['x' => ['host' => '192.0.2.1', 'user' => 'deploy',] + $entry]]);
            try {
                (new ServerRepository((array) config('server-kit')))->find('x');
                $this->fail('refused');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function test_apps_on_one_host_each_get_a_site_file_and_the_firewall_opens_every_port(): void
    {
        config(['server-kit.servers' => [
            'shop' => ['host' => '192.0.2.1', 'user' => 'deploy', 'url' => 'example.com', 'source' => 'git@github.com:you/shop.git'],
            'blog' => ['host' => '192.0.2.1', 'user' => 'deploy', 'url' => 'example.com:4430', 'source' => 'git@github.com:you/blog.git'],
            'docs' => ['host' => '192.0.2.1', 'user' => 'deploy', 'url' => 'example.com:80', 'source' => '~/docs'],
        ]]);
        $all = (new ServerRepository((array) config('server-kit')))->all();

        foreach ($all as $server) {
            $ports = array_map(fn ($r) => (string) $r['port'], $server->setting('firewall.rules'));
            sort($ports);
            $this->assertSame(['22', '80', '443', '4430'], $ports, $server->name);
            $this->assertNull(\PaulBonnette\ServerKit\Setup\Provision::hostProblem($server, $all));
        }
        $this->assertSame('https://example.com', \PaulBonnette\ServerKit\Setup\Provision::siteUrl($all['shop']));
        $this->assertSame('https://example.com:4430', \PaulBonnette\ServerKit\Setup\Provision::siteUrl($all['blog']));
        $this->assertSame('http://example.com', \PaulBonnette\ServerKit\Setup\Provision::siteUrl($all['docs']));

        \PaulBonnette\ServerKit\Servers\Dns::$resolver = fn () => ['192.0.2.1'];   // the domain points here
        $shop = \PaulBonnette\ServerKit\Setup\Provision::caddy($all['shop']);
        $this->assertStringContainsString('/etc/caddy/sites/shop.caddy', $shop);
        $this->assertStringContainsString("example.com {\n\troot", $shop);
        $this->assertStringContainsString("example.com:4430 {\n\troot", \PaulBonnette\ServerKit\Setup\Provision::caddy($all['blog']));
        $docs = \PaulBonnette\ServerKit\Setup\Provision::caddy($all['docs']);
        $this->assertStringContainsString("http://example.com {\n\troot", $docs);
        $this->assertStringNotContainsString('import tls-443'."\n}", $docs);
        $this->assertStringContainsString('import /etc/caddy/sites/*.caddy', $shop);
        $this->assertStringContainsString('server-kit-queue-shop@', \PaulBonnette\ServerKit\Setup\Provision::laravel($all['shop']));
    }

    public function test_apps_on_one_host_that_would_clash_are_refused_with_what_to_change(): void
    {
        $problem = function (array $servers, string $name): ?string {
            config(['server-kit.servers' => array_map(fn ($e) => $e + ['host' => '192.0.2.1', 'user' => 'deploy'], $servers)]);
            $all = (new ServerRepository((array) config('server-kit')))->all();

            return \PaulBonnette\ServerKit\Setup\Provision::hostProblem($all[$name], $all);
        };

        $this->assertStringContainsString('both example.com on port 443', (string) $problem([
            'a' => ['url' => 'example.com', 'source' => 'git@github.com:you/a.git'],
            'b' => ['url' => 'example.com', 'source' => 'git@github.com:you/b.git'],
        ], 'a'));
        $this->assertStringContainsString('would both put their app in /var/www/shop', (string) $problem([
            'a' => ['url' => 'a.example.com', 'source' => 'git@github.com:you/shop.git'],
            'b' => ['url' => 'b.example.com', 'source' => '~/shop'],
        ], 'a'));
        $this->assertStringContainsString("No app on 192.0.2.1 uses port 443", (string) $problem([
            'a' => ['url' => 'example.com:4430', 'source' => 'git@github.com:you/a.git'],
        ], 'a'));
    }

    public function test_one_repository_twice_for_two_branches_each_with_its_own_port_and_folder(): void
    {
        $entries = [
            'shop' => ['url' => 'example.com', 'source' => 'git@github.com:you/shop.git', 'branch' => 'main'],
            'feature' => ['url' => 'example.com:4431', 'source' => 'git@github.com:you/shop.git', 'branch' => 'invoice-pdf'],
        ];
        $load = function (array $entries) {
            config(['server-kit.servers' => array_map(fn ($e) => $e + ['host' => '192.0.2.1', 'user' => 'deploy'], $entries)]);

            return (new ServerRepository((array) config('server-kit')))->all();
        };

        // Without a folder of its own the second copy would land in the first one's.
        $all = $load($entries);
        $this->assertStringContainsString('SERVER_KIT_n_PATH=/var/www/NAME', (string) \PaulBonnette\ServerKit\Setup\Provision::hostProblem($all['feature'], $all));

        $all = $load(['feature' => $entries['feature'] + ['path' => '/var/www/shop-feature']] + $entries);
        foreach ($all as $server) {
            $this->assertNull(\PaulBonnette\ServerKit\Setup\Provision::hostProblem($server, $all), $server->name);
        }
        $this->assertSame('invoice-pdf', $all['feature']->branch);
        $this->assertSame('main', $all['shop']->branch);
        $this->assertSame('/var/www/shop-feature', $all['feature']->path);
        $this->assertSame('https://example.com:4431', \PaulBonnette\ServerKit\Setup\Provision::siteUrl($all['feature']));
        $this->assertSame(['22', '80', '443', '4431'], collect($all['shop']->setting('firewall.rules'))->pluck('port')->map(fn ($p) => (string) $p)->unique()->sort()->values()->all(), 'the firewall opens both ports');
    }

    public function test_a_pi_runs_one_python_app(): void
    {
        config(['server-kit.servers' => [
            'a' => ['host' => '192.0.2.5', 'user' => 'deploy', 'type' => 'pi-python', 'source' => '~/a'],
            'b' => ['host' => '192.0.2.5', 'user' => 'deploy', 'type' => 'pi-python', 'source' => '~/b'],
            'c' => ['host' => '192.0.2.6', 'user' => 'deploy', 'type' => 'pi-python', 'source' => '~/c'],
        ]]);
        $all = (new ServerRepository((array) config('server-kit')))->all();

        $this->assertStringContainsString('a Pi runs one Python project', (string) \PaulBonnette\ServerKit\Setup\Provision::hostProblem($all['a'], $all));
        $this->assertNull(\PaulBonnette\ServerKit\Setup\Provision::hostProblem($all['c'], $all));
    }

    /** The script that reads the server's Caddy and nginx files, run for real against a pretend /etc. */
    public function test_another_site_on_the_same_domain_and_port_stops_deploy(): void
    {
        config(['server-kit.servers' => ['blog' => ['host' => '192.0.2.1', 'user' => 'deploy', 'url' => 'https://example.com:4430', 'source' => 'git@github.com:you/blog.git']]]);
        $server = (new ServerRepository((array) config('server-kit')))->find('blog');
        $script = \PaulBonnette\ServerKit\Setup\Provision::siteCheck($server);

        $etc = sys_get_temp_dir().'/server-kit-etc-'.getmypid();
        @mkdir("{$etc}/caddy/sites", 0777, true);
        @mkdir("{$etc}/nginx/sites-enabled", 0777, true);
        // The script only looks at a web server that is installed: pretend both are.
        @mkdir("{$etc}/bin", 0777, true);
        foreach (['caddy', 'nginx'] as $web) {
            file_put_contents("{$etc}/bin/{$web}", "#!/bin/sh\n");
            chmod("{$etc}/bin/{$web}", 0755);
        }
        $run = function () use ($script, $etc): array {
            $p = new \Symfony\Component\Process\Process(['bash', '-c', str_replace(['/etc/', 'sudo -n '], ["{$etc}/", ''], $script)], null, ['PATH' => "{$etc}/bin:".getenv('PATH')]);
            $p->run();

            return [$p->getExitCode(), $p->getOutput()];
        };
        try {
            $this->assertSame(0, $run()[0], 'nothing else there');

            file_put_contents("{$etc}/caddy/sites/blog.caddy", "example.com:4430 {\n}\n");
            $this->assertSame(0, $run()[0], "its own file doesn't count");

            file_put_contents("{$etc}/caddy/sites/shop.caddy", "example.com:4431 {\n}\n");
            $this->assertSame(0, $run()[0], 'another port');

            file_put_contents("{$etc}/caddy/sites/old.caddy", "# server-kit\nexample.com:4430 {\n}\n");
            [$code, $out] = $run();
            $this->assertSame(1, $code);
            $this->assertStringContainsString("error=example.com:4430 is already served by 'old'", $out);
            $this->assertStringContainsString('change it back to old', $out);
            $this->assertStringContainsString('composer server run --server=blog -- sudo rm', $out);
            unlink("{$etc}/caddy/sites/old.caddy");

            file_put_contents("{$etc}/nginx/sites-enabled/legacy", "server {\n  listen 4430 ssl;\n  server_name example.com;\n}\n");
            [$code, $out] = $run();
            $this->assertSame(1, $code);
            $this->assertStringContainsString("legacy, which server-kit didn't write", $out);
        } finally {
            (new \Symfony\Component\Process\Process(['rm', '-rf', $etc]))->run();
        }
    }

    public function test_a_port_on_a_pis_url_is_the_projects_port(): void
    {
        config(['server-kit.servers' => ['pi' => ['host' => '192.0.2.5', 'user' => 'deploy', 'type' => 'pi-python-http', 'url' => 'pi.local:80', 'source' => 'git@github.com:you/pi-sensor.git']]]);
        $pi = (new ServerRepository((array) config('server-kit')))->find('pi');

        $this->assertSame(80, $pi->setting('python.port'));
        $this->assertSame('pi-sensor', Source::of($pi)->project());
        $units = PythonDeploy::units($pi);
        $this->assertStringContainsString('EnvironmentFile=/etc/server-kit/ports/pi.env', $units, 'after the project\'s own .env, so PORT here wins');
        $this->assertStringContainsString('PORT=%s', $units);
        $this->assertStringContainsString('AmbientCapabilities=CAP_NET_BIND_SERVICE', $units, 'a plain user may listen below 1024');

        config(['server-kit.servers' => ['pi' => ['host' => '192.0.2.5', 'user' => 'deploy', 'type' => 'pi-python-http', 'url' => 'pi.local:8080', 'source' => '~/pi-sensor']]]);
        $high = (new ServerRepository((array) config('server-kit')))->find('pi');
        $ports = array_map(fn ($r) => $r['port'].'/'.implode(',', $r['from']), $high->setting('firewall.rules'));
        $this->assertContains('8080/admin', $ports, 'the type\'s port 80 becomes this port, for the SSH_FROM addresses');
        $this->assertNotContains('80/admin', $ports);
    }

    public function test_entries_for_one_machine_must_agree_about_it(): void
    {
        $load = function (array $servers): void {
            config(['server-kit.servers' => array_map(fn ($e) => $e + ['host' => '192.0.2.1', 'user' => 'deploy'], $servers)]);
            (new ServerRepository((array) config('server-kit')))->all();
        };

        $load(['a' => ['user' => 'admin', 'source' => '~/a'], 'b' => ['user' => 'admin', 'source' => '~/b', 'url' => 'https://b.example.com:4430']]);

        foreach ([
            [['user' => 'admin'], ['user' => 'root'], 'disagree about its USER (a say admin; b say root)'],
            [['type' => 'laravel-caddy'], ['type' => 'laravel-nginx'], 'its TYPE'],
        ] as [$one, $two, $message]) {
            try {
                $load(['a' => $one + ['source' => '~/a'], 'b' => $two + ['source' => '~/b', 'url' => 'b.example.com:4430']]);
                $this->fail('refused');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertStringContainsString('Make SERVER_KIT_n_', $e->getMessage());
            }
        }

        $load(['a' => ['user' => 'admin', 'source' => '~/a'], 'b' => ['user' => 'root', 'source' => '~/b', 'port' => 2222]]);   // another SSH port: another machine
    }

    public function test_apt_install_lists_the_projects_packages_and_lets_it_use_them(): void
    {
        config(['server-kit.servers' => ['pi' => ['host' => '192.0.2.5', 'user' => 'deploy', 'type' => 'pi-python', 'apt_install' => 'python3-smbus, python3-rpi.gpio i2c-tools']]]);
        $pi = (new ServerRepository((array) config('server-kit')))->find('pi');

        $this->assertSame(['python3-smbus', 'python3-rpi.gpio', 'i2c-tools'], $pi->setting('python.apt_install'));
        $this->assertTrue($pi->setting('python.system_site_packages'));
        $this->assertSame(['python3-smbus', 'python3-rpi.gpio', 'i2c-tools'], \PaulBonnette\ServerKit\Setup\Provision::piPackages($pi));
        $this->assertStringContainsString('--system-site-packages', PythonDeploy::install($pi));

        config(['server-kit.servers' => ['pi' => ['host' => '192.0.2.5', 'user' => 'deploy', 'type' => 'pi-python', 'apt_install' => 'python3-smbus; rm -rf /']]]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("isn't an apt package name");
        (new ServerRepository((array) config('server-kit')))->find('pi');
    }

    public function test_gpio_stands_for_the_usual_hardware_packages(): void
    {
        config(['server-kit.servers' => ['pi' => ['host' => '192.0.2.5', 'user' => 'deploy', 'type' => 'pi-python', 'apt_install' => 'GPIO, python3-picamera2']]]);
        $pi = (new ServerRepository((array) config('server-kit')))->find('pi');

        $this->assertSame(['python3-smbus', 'python3-serial', 'python3-rpi.gpio', 'python3-spidev', 'python3-picamera2'], $pi->setting('python.apt_install'));
        $this->assertTrue($pi->setting('python.system_site_packages'));
        $this->assertSame(['i2c', 'spi'], \PaulBonnette\ServerKit\Setup\Provision::piInterfaces($pi), 'GPIO switches its buses on');
    }

    public function test_interfaces_in_env_switch_the_buses_on(): void
    {
        config(['server-kit.servers' => ['pi' => ['host' => '192.0.2.5', 'user' => 'deploy', 'type' => 'pi-python', 'interfaces' => 'i2c, SPI']]]);
        $pi = (new ServerRepository((array) config('server-kit')))->find('pi');

        $this->assertSame(['i2c', 'spi'], \PaulBonnette\ServerKit\Setup\Provision::piInterfaces($pi));
    }

    public function test_a_bare_domain_in_url_is_a_whole_address(): void
    {
        $url = fn (string $value, string $type = 'laravel-caddy') => $this->server(['url' => $value, 'source' => 'git@github.com:you/shop.git', 'type' => $type])->url;

        $this->assertSame('https://example.com', $url('example.com'));
        $this->assertSame('https://example.com', $url('https://example.com/'));
        $this->assertSame('http://example.com:80', $url('example.com:80'), 'port 80 is plain http');
        $this->assertSame('https://example.com:4430', $url('example.com:4430'));
        $this->assertSame('http://pi.local:8080', $url('pi.local:8080', 'pi-python-http'), 'a Pi page is plain http');
    }

    public function test_a_pis_web_page_is_open_to_exactly_its_ssh_from_addresses(): void
    {
        $pi = $this->server(['type' => 'pi-python-http', 'ssh_from' => 'lan=192.168.1.0/24']);
        $rules = array_map(fn ($r) => $r->port.' '.$r->source, \PaulBonnette\ServerKit\Firewall\FirewallPolicy::fromConfig($pi->setting('firewall'))->rules);

        $this->assertSame(['22 192.168.1.0/24', '80 192.168.1.0/24'], $rules);
    }

    public function test_listed_folders_env_files_count_as_this_one(): void
    {
        $root = sys_get_temp_dir().'/sk-merge-'.getmypid();
        @mkdir("{$root}/ops", 0777, true);
        @mkdir("{$root}/shop", 0777, true);
        @mkdir("{$root}/sensor", 0777, true);
        touch("{$root}/shop/artisan");
        file_put_contents("{$root}/ops/.env", "SERVER_KIT_PROJECTS=shop, sensor   # beside this one\n");
        file_put_contents("{$root}/shop/.env", "SERVER_KIT_SSH_FROM=office=198.51.100.9\nSERVER_KIT_1_ALIAS=website\nSERVER_KIT_1_HOST=203.0.113.7\nSERVER_KIT_1_USER=deploy\n");
        file_put_contents("{$root}/sensor/.env", "SERVER_KIT_1_ALIAS=pi\nSERVER_KIT_1_TYPE=pi-python\nSERVER_KIT_1_HOST=192.168.1.20   # at home\nSERVER_KIT_1_USER=deploy\n");

        config(['server-kit.servers' => \PaulBonnette\ServerKit\Console\MergeProjects::into([], "{$root}/ops")]);
        $all = (new ServerRepository((array) config('server-kit')))->all();

        $this->assertSame(['website', 'pi'], array_keys($all));
        $this->assertSame(['198.51.100.9'], $all['website']->setting('firewall.sources.admin'), 'its own file\'s list');
        $this->assertSame('192.168.1.20', $all['pi']->host);
        $this->assertSame("{$root}/shop/.env", \PaulBonnette\ServerKit\Console\EnvFile::pathFor($this->app, $all['website']), 'changes are written there');
        \PaulBonnette\ServerKit\Project::use($all['website']);
        $this->assertSame("{$root}/shop", \PaulBonnette\ServerKit\Project::path(), 'its code is there');
        \PaulBonnette\ServerKit\Project::use($all['pi']);
        $this->assertNotSame("{$root}/sensor", \PaulBonnette\ServerKit\Project::path(), 'not a Laravel project');

        file_put_contents("{$root}/sensor/.env", "SERVER_KIT_1_ALIAS=website\nSERVER_KIT_1_HOST=192.0.2.9\nSERVER_KIT_1_USER=deploy\n");
        try {
            \PaulBonnette\ServerKit\Console\MergeProjects::into([], "{$root}/ops");
            $this->fail('two files with one alias');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('both have a server called website', $e->getMessage());
        }
        file_put_contents("{$root}/ops/.env", "SERVER_KIT_PROJECTS=shoop\n");
        $this->expectExceptionMessage('lists shoop, and there is no such folder');
        try {
            \PaulBonnette\ServerKit\Console\MergeProjects::into([], "{$root}/ops");
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }
}
