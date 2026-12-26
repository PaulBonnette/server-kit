<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Setup\Rename;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** server:rename: the script run for real against a pretend /etc, and the command around it. */
class RenameTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-rename-'.bin2hex(random_bytes(4));
        foreach (['bin', 'etc/caddy/sites', 'etc/nginx/conf.d', 'etc/systemd/system/multi-user.target.wants', 'etc/server-kit', 'app'] as $folder) {
            mkdir("{$this->dir}/{$folder}", 0755, true);
        }
        $stub = function (string $name, string $body): void {
            file_put_contents("{$this->dir}/bin/{$name}", "#!/bin/sh\n{$body}\n");
            chmod("{$this->dir}/bin/{$name}", 0755);
        };
        $stub('systemctl', "echo \"\$*\" >> {$this->dir}/log");
        $stub('nginx', "[ ! -f {$this->dir}/refuse ] || { echo 'nginx: [emerg] bad thing' >&2; exit 1; }");
        $stub('runuser', "[ ! -f {$this->dir}/refuse ] || { echo 'bad thing' >&2; exit 1; }");
        $stub('hostname', "cat {$this->dir}/hostname");
        $stub('hostnamectl', "echo \"\$2\" > {$this->dir}/hostname");
        file_put_contents("{$this->dir}/hostname", "website\n");
        file_put_contents("{$this->dir}/etc/hosts", "127.0.0.1 localhost\n127.0.1.1 website\n");
        file_put_contents("{$this->dir}/etc/caddy/sites/website.caddy", "# Written by server-kit for website (setup and deploy)\nwebsite.example.com {\n\troot * /var/www/website/public\n}\n");
        file_put_contents("{$this->dir}/etc/server-kit/login-alert.conf", "NAME='website'\nNTFY_TOPIC='x'\n");
        file_put_contents("{$this->dir}/etc/systemd/system/server-kit-queue-website@.service", "Description=Laravel queue worker %i of website (server-kit)\nExecStart=cd /var/www/website\n");
        foreach ([1, 2] as $i) {
            touch("{$this->dir}/etc/systemd/system/multi-user.target.wants/server-kit-queue-website@{$i}.service");
        }
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    /** @return array{0: int, 1: string} */
    private function run_(string $old = 'website', string $new = 'portfolio'): array
    {
        $script = str_replace(['/etc/', 'sudo -n "$@"'], ["{$this->dir}/etc/", '"$@"'], Rename::script($this->server(), $old, $new));
        $process = new Process(['bash', '-c', $script], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
        $process->run();

        return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
    }

    /** Every file under the pretend /etc, with its text. */
    private function files(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$this->dir}/etc", \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[substr($file->getPathname(), strlen($this->dir))] = file_get_contents($file->getPathname());
        }
        ksort($files);

        return $files;
    }

    public function test_everything_with_the_name_is_renamed_and_the_domain_and_folders_are_not(): void
    {
        [$code, $out] = $this->run_();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('renamed=yes', $out);

        $files = $this->files();
        $this->assertArrayNotHasKey('/etc/caddy/sites/website.caddy', $files);
        $this->assertSame("# Written by server-kit for portfolio (setup and deploy)\nwebsite.example.com {\n\troot * /var/www/website/public\n}\n", $files['/etc/caddy/sites/portfolio.caddy']);
        $this->assertSame("Description=Laravel queue worker %i of portfolio (server-kit)\nExecStart=cd /var/www/website\n", $files['/etc/systemd/system/server-kit-queue-portfolio@.service']);
        $this->assertStringContainsString("NAME='portfolio'", $files['/etc/server-kit/login-alert.conf']);
        $this->assertStringContainsString('127.0.1.1 portfolio', $files['/etc/hosts']);
        $this->assertSame("portfolio\n", file_get_contents("{$this->dir}/hostname"));
        $log = (string) file_get_contents("{$this->dir}/log");

        // Again, as after a connection that broke at the end: it is done already, and nothing changes.
        file_put_contents("{$this->dir}/etc/caddy/sites/portfolio.caddy", "x.example.com {\n\troot * {$this->server()->path}/public\n}\n");
        $before = $this->files();
        [$code, $again] = $this->run_();
        $this->assertSame(0, $code, $again);
        $this->assertStringContainsString('has the name portfolio already', $again);
        $this->assertSame($before, $this->files());
        $this->assertStringContainsString('enable -q --now server-kit-queue-portfolio@2.service', $log);
        $this->assertStringContainsString('reload caddy', $log);
    }

    public function test_a_step_that_fails_puts_everything_back(): void
    {
        touch("{$this->dir}/refuse");
        $before = $this->files();
        [$code, $out] = $this->run_();

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString("error=Caddy doesn't accept its settings: bad thing. The name website was put back on the server", $out);
        $this->assertSame($before, $this->files());

        // Late: the hostname, after everything else was renamed.
        unlink("{$this->dir}/refuse");
        file_put_contents("{$this->dir}/bin/hostnamectl", "#!/bin/sh\n[ \"\$2\" = website ]\n");
        [$code, $out] = $this->run_();
        $this->assertNotSame(0, $code);
        $this->assertStringNotContainsString('renamed=yes', $out);
        $this->assertSame($before, $this->files());
        $this->assertStringContainsString('enable -q --now server-kit-queue-website@2.service', (string) file_get_contents("{$this->dir}/log"));
    }

    public function test_nginx_with_a_password_and_a_name_that_is_used(): void
    {
        unlink("{$this->dir}/etc/caddy/sites/website.caddy");
        file_put_contents("{$this->dir}/etc/nginx/server-kit-website.htpasswd", 'me:hash');
        chmod("{$this->dir}/etc/nginx/server-kit-website.htpasswd", 0640);
        file_put_contents("{$this->dir}/etc/nginx/conf.d/server-kit-website.conf", "auth_basic \$sk_auth_website;\nauth_basic_user_file /etc/nginx/server-kit-website.htpasswd;\n");
        [$code, $out] = $this->run_();
        $this->assertSame(0, $code, $out);
        $this->assertSame("auth_basic \$sk_auth_portfolio;\nauth_basic_user_file /etc/nginx/server-kit-portfolio.htpasswd;\n", $this->files()['/etc/nginx/conf.d/server-kit-portfolio.conf']);
        $this->assertSame('0640', substr(sprintf('%o', fileperms("{$this->dir}/etc/nginx/server-kit-portfolio.htpasswd")), -4));

        touch("{$this->dir}/etc/caddy/sites/shop.caddy");
        $before = $this->files();
        [$code, $out] = $this->run_('portfolio', 'shop');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('the name shop is already used on this server', $out);
        $this->assertSame($before, $this->files());
    }

    private function env(string $alias = 'website', bool $works = true): void
    {
        file_put_contents("{$this->dir}/app/.env", "SERVER_KIT_1_ALIAS={$alias}\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=admin\nSERVER_KIT_1_SOURCE=git@github.com:you/shop.git\n");
        $this->app->useEnvironmentPath("{$this->dir}/app");
        config(['server-kit.servers' => \PaulBonnette\ServerKit\Servers\ServerList::fromEnv(\Dotenv\Dotenv::parse((string) file_get_contents("{$this->dir}/app/.env")))]);
        file_put_contents("{$this->dir}/ssh", "#!/bin/sh\ncat >/dev/null\n".($works ? 'echo database=shopdb; echo renamed=yes' : 'echo "error=no. The name was put back"; exit 1')."\n");
        chmod("{$this->dir}/ssh", 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh([], "{$this->dir}/ssh"));
    }

    private function alias(): string
    {
        preg_match('/^SERVER_KIT_1_ALIAS=(.*)$/m', (string) file_get_contents("{$this->dir}/app/.env"), $m);

        return $m[1];
    }

    public function test_the_command_says_what_stays_and_changes_env_last(): void
    {
        $this->env();
        $this->artisan('server:rename', ['old-name' => 'website', 'new-name' => 'portfolio'])
            ->expectsOutputToContain('app folder  /var/www/shop')
            ->expectsOutputToContain('database    shopdb')
            ->expectsOutputToContain('your own scripts that say "website"')
            ->expectsConfirmation('Rename it now?', 'no')->assertFailed();
        $this->artisan('server:rename', ['--old' => 'website', '--new' => 'portfolio', '--no-interaction' => true])
            ->expectsOutputToContain('no terminal to ask in')->assertFailed();
        $this->assertSame('website', $this->alias());

        $this->artisan('server:rename', ['old-name' => 'website', 'new-name' => 'portfolio', '--yes' => true])->assertSuccessful();
        $this->assertSame('portfolio', $this->alias());

        // By hand in .env: the same command finishes it on the server.
        $this->artisan('server:rename', ['old-name' => 'website', 'new-name' => 'portfolio', '--yes' => true])
            ->expectsOutputToContain('only the server is left')->assertSuccessful();
    }

    public function test_env_stays_as_it_is_when_the_server_refuses_and_bad_names_are_refused(): void
    {
        $this->env(works: false);
        $this->artisan('server:rename', ['old-name' => 'website', 'new-name' => 'portfolio', '--yes' => true])
            ->expectsOutputToContain('still called website')->assertFailed();
        $this->artisan('server:edit', ['--server' => 'website', '--alias' => 'portfolio', '--no-interaction' => true])->assertFailed();
        $this->assertSame('website', $this->alias());

        foreach ([['website', 'my-site'], ['website', 'website'], ['nobody', 'portfolio']] as [$old, $new]) {
            $this->artisan('server:rename', ['old-name' => $old, 'new-name' => $new, '--yes' => true])->assertFailed();
        }
        $this->artisan('server:rename', ['old-name' => 'website', 'new-name' => 'portfolio', '--env-only' => true, '--yes' => true])->assertSuccessful();
        $this->assertSame('portfolio', $this->alias());
    }

    public function test_the_database_shown_is_the_one_in_the_apps_env_and_never_a_password(): void
    {
        $server = $this->server();
        $app = "{$this->dir}/www";
        mkdir($app);
        $look = function (?string $env) use ($server, $app): string {
            $env === null ? @unlink("{$app}/.env") : file_put_contents("{$app}/.env", $env);
            $p = new Process(['bash', '-c', str_replace([(string) $server->path, 'sudo -n "$@"'], [$app, '"$@"'], Rename::database($server))]);
            $p->mustRun();

            return $p->getOutput();
        };
        $this->assertSame('', $look(null));
        $this->assertSame("database=website\n", $look("DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=\"website\"\nDB_PASSWORD=secret\n"));
        $this->assertSame("database=website on db.example.com\n", $look("DB_CONNECTION=mysql\nDB_HOST=db.example.com\nDB_DATABASE=website\n"));
        $this->assertSame("database={$app}/database/database.sqlite\n", $look("DB_CONNECTION=sqlite\n"));
    }

    public function test_the_names_can_be_options_or_mixed_or_asked(): void
    {
        foreach ([
            ['--old' => 'website', '--new' => 'portfolio'],
            ['old-name' => 'website', '--new' => 'portfolio'],
            ['--old' => 'website', 'old-name' => 'portfolio'],
        ] as $names) {
            $this->env();
            $this->artisan('server:rename', [...$names, '--yes' => true])->assertSuccessful();
            $this->assertSame('portfolio', $this->alias());
        }

        $this->env();
        $this->artisan('server:rename', ['--yes' => true])
            ->expectsQuestion('Which server? Its name now (website)', 'website')
            ->expectsQuestion('New name for website (lowercase letters and digits)', 'portfolio')
            ->assertSuccessful();
        $this->assertSame('portfolio', $this->alias());

        $this->env();
        $this->artisan('server:rename', ['old-name' => 'website', '--no-interaction' => true])
            ->expectsOutputToContain('--old=NAME --new=NAME')->assertFailed();
        $this->artisan('server:rename', ['old-name' => 'website', 'new-name' => 'shop', '--new' => 'portfolio', '--yes' => true])->assertFailed();
        $this->assertSame('website', $this->alias());
    }

    public function test_python_servers_and_those_that_send_backups_to_a_vault_are_refused(): void
    {
        $this->assertStringContainsString("can't rename it yet", (string) Rename::problem($this->server(['type' => 'pi-python', 'source' => '~/x'])));
        $this->assertNull(Rename::problem($this->server()));

        $this->env();
        $servers = (array) config('server-kit.servers');
        config(['server-kit.servers' => ['website' => ['type' => 'pi-python', 'source' => '~/x'] + $servers['website']]]);
        $this->artisan('server:edit', ['--server' => 'website', '--alias' => 'portfolio', '--no-interaction' => true])
            ->expectsOutputToContain('--env-only')->assertFailed();
        $this->assertSame('website', $this->alias());
    }
}
