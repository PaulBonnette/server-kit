<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Console\EnvFile;
use PaulBonnette\ServerKit\Deploy\AssetBuild;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Deploy\GitRemote;
use PaulBonnette\ServerKit\Deploy\SiteCheck;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class DeployTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/server-kit-test-'.getmypid().'-'.random_int(0, 99999);
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    public function test_git_remotes(): void
    {
        foreach ([
            'git@github.com:Owner/my-app.git',
            'git@github.com:Owner/my-app',
            'ssh://git@github.com/Owner/my-app.git',
            'https://github.com/Owner/my-app.git',
            'https://user@github.com/Owner/my-app',
        ] as $url) {
            $repo = GitRemote::parse($url);
            $this->assertNotNull($repo, $url);
            $this->assertSame('github.com', $repo->host, $url);
            $this->assertSame('Owner/my-app', $repo->path, $url);
        }

        $repo = GitRemote::parse('git@github.com:Owner/my-app.git');
        $this->assertSame('https://github.com/Owner/my-app.git', $repo->httpsUrl());
        $this->assertSame('git@repo-github-com-owner-my-app:Owner/my-app.git', $repo->sshUrl());
        $this->assertSame('deploy_github-com-owner-my-app', $repo->keyFile());
        $this->assertSame('https://github.com/Owner/my-app/settings/keys/new', $repo->keysPage());
        $this->assertTrue($repo->isGitHub());

        $this->assertSame('group/sub/app', GitRemote::parse('git@gitlab.com:group/sub/app.git')->path);
        $this->assertNull(GitRemote::parse('/home/me/repos/app'));
        $this->assertNull(GitRemote::parse(''));
    }

    public function test_scripts_are_valid_bash(): void
    {
        $repo = GitRemote::parse('git@github.com:Owner/my-app.git');
        foreach ([
            DeployScripts::probe('/var/www/my app'),
            DeployScripts::canRead($repo->sshUrl()),
            DeployScripts::deployKey($repo, "server-kit it's"),
            DeployScripts::deployKey(GitRemote::parse('git@gitlab.com:g/app.git'), 'server-kit x'),
            DeployScripts::folder('/var/www/app'), DeployScripts::folder('/var/www/app', 'deploy'),
            DeployScripts::probe('/var/www/app', 'deploy'),
            DeployScripts::asUser('deploy', DeployScripts::canRead($repo->sshUrl())),
            DeployScripts::cloneInto($repo->sshUrl(), "/var/www/app", "feature/x"),
        ] as $script) {
            $bash = new Process(['bash', '-n']);
            $bash->setInput($script);
            $bash->run();
            $this->assertTrue($bash->isSuccessful(), $bash->getErrorOutput()."\n".$script);
        }
    }

    public function test_deploy_key_script_makes_one_key_alias_and_pins_github(): void
    {
        $repo = GitRemote::parse('git@github.com:Owner/my-app.git');
        $run = function () use ($repo) {
            $p = new Process(['bash', '-s'], null, ['HOME' => $this->dir]);
            $p->setInput(DeployScripts::deployKey($repo, 'server-kit test'));
            $p->run();
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

            return $p->getOutput();
        };

        $first = $run();
        $this->assertStringContainsString('step=key made', $first);
        $this->assertMatchesRegularExpression('/^pubkey=ssh-ed25519 \S+ server-kit test$/m', $first);

        $again = $run();   // safe to run again: same key, no second alias or host line
        $this->assertStringNotContainsString('step=key made', $again);
        $this->assertSame(substr($first, strpos($first, 'pubkey=')), substr($again, strpos($again, 'pubkey=')));

        $config = file_get_contents("{$this->dir}/.ssh/config");
        $this->assertSame(1, substr_count($config, 'Host repo-github-com-owner-my-app'));
        $this->assertStringContainsString("IdentityFile {$this->dir}/.ssh/deploy_github-com-owner-my-app", $config);
        $this->assertSame(GitRemote::GITHUB_HOST_KEY."\n", file_get_contents("{$this->dir}/.ssh/known_hosts"));
    }

    public function test_scripts_run_as_the_app_user(): void
    {
        $me = trim((string) shell_exec('id -un'));
        // Another user: sudo gets the plain name (a stand-in sudo prints what it was given).
        mkdir("{$this->dir}/bin");
        file_put_contents("{$this->dir}/bin/sudo", "#!/bin/sh\nprintf 'arg=%s\\n' \"\$@\"\nexec cat\n");
        chmod("{$this->dir}/bin/sudo", 0755);
        $p = new Process(['bash', '-s'], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
        $p->setInput(DeployScripts::asUser('deploy', 'echo "the script"'));
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringContainsString("arg=-n\narg=-u\narg=deploy\narg=-H\narg=bash\n", $p->getOutput(), 'the name, without quotes');
        $this->assertStringContainsString('echo "the script"', $p->getOutput(), 'and the script on its stdin');

        // Already that user: runs as is, from its home folder, with stdin to itself.
        $p = new Process(['bash', '-s']);
        $p->setInput(DeployScripts::asUser($me, "echo \"who=\$(id -un)\"\necho \"dir=\$(pwd)\"\nread -r x || echo stdin=empty"));
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $this->assertStringContainsString("who={$me}", $p->getOutput());
        $this->assertStringContainsString('dir='.getenv('HOME'), $p->getOutput());
        $this->assertStringContainsString('stdin=empty', $p->getOutput());

        $this->assertSame('echo hi', DeployScripts::asUser(null, 'echo hi'));
    }

    public function test_probe_reports_the_app_folder(): void
    {
        $probe = function (string $path) {
            $p = new Process(['bash', '-s']);
            $p->setInput(DeployScripts::probe($path));
            $p->run();

            return $p->getOutput();
        };

        $this->assertStringContainsString('folder=missing', $probe("{$this->dir}/nope"));
        $this->assertStringContainsString('folder=empty', $probe($this->dir));
        touch("{$this->dir}/file");
        $this->assertStringContainsString('folder=other', $probe($this->dir));
        mkdir("{$this->dir}/.git");
        $this->assertStringContainsString('folder=clone', $probe($this->dir));
        $this->assertMatchesRegularExpression('/^has_git=(yes|no)$/m', $probe($this->dir));
    }

    public function test_any_command_asks_for_the_first_server_and_carries_on_with_it(): void
    {
        $this->app->setBasePath($this->dir);
        file_put_contents("{$this->dir}/.env", "APP_NAME=x\n");
        config(['server-kit.servers' => []]);

        $this->artisan('server:list')
            ->expectsOutputToContain('No servers yet')
            ->expectsQuestion("Server's IP address or domain", 'not a host!')
            ->expectsQuestion("Server's IP address or domain", '203.0.113.9')
            ->expectsQuestion('Alias for it, like website or staging (lowercase letters and digits; also its database name)', 'test')
            ->expectsChoice('What kind of server is it?', 'laravel-caddy', ['A backup vault: other servers push backups to it over SFTP; it keeps them and rotates them, and nothing can delete them from outside', 'Laravel behind Caddy over HTTPS: medium to heavy load websites', 'Laravel behind nginx over HTTPS (port 443 only, certificates through DNS): high-volume websites', 'Python on a Raspberry Pi: sensors that push data out, no port open but SSH', 'Python on a Raspberry Pi with a browser page on port 80 (for your SSH_FROM addresses)', 'laravel-caddy', 'laravel-nginx', 'pi-python', 'pi-python-http', 'sftp-backup'])
            ->expectsQuestion('Log in as (a new cloud server: root)', 'root')
            ->expectsOutputToContain('root@203.0.113.9')
            ->assertSuccessful();

        $this->assertSame(
            "APP_NAME=x\n\n# server-kit is a work in progress: not recommended for servers you care about yet.\n".\PaulBonnette\ServerKit\Console\EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=\n\n# Servers for `composer server ...` (server-kit)\n".\PaulBonnette\ServerKit\Console\EnvFile::SOURCE_COMMENT."\nSERVER_KIT_1_ALIAS=test\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=root\n",
            file_get_contents("{$this->dir}/.env"),
        );
    }

    public function test_no_questions_when_not_interactive(): void
    {
        config(['server-kit.servers' => []]);

        $this->artisan('server:list', ['--no-interaction' => true])
            ->doesntExpectOutputToContain('No servers yet')
            ->assertFailed();
    }

    /** A project in $this->dir whose origin "github.com/Owner/app" is a local bare repo, and a server 'test' for it. */
    private function project(string $branch = ''): void
    {
        $git = function (string ...$args) {
            $p = new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.com', '-c', 'init.defaultBranch=main', ...$args], $this->dir);
            $p->mustRun();
        };
        mkdir("{$this->dir}/origin.git");
        $git('init', '-q', '--bare', "{$this->dir}/origin.git");
        $git('init', '-q');
        $git('config', "url.{$this->dir}/origin.git.insteadOf", 'https://github.com/Owner/app.git');
        $git('remote', 'add', 'origin', 'https://github.com/Owner/app.git');
        file_put_contents("{$this->dir}/.gitignore", "origin.git/\n.env\n");
        (new \PaulBonnette\ServerKit\Deploy\GitIgnore($this->dir))->add();   // deploy would, and that is a change of its own
        $git('add', '.gitignore');
        $git('commit', '-q', '-m', 'one');
        $git('push', '-q', 'origin', 'main');
        $this->gitIn = $git;

        $this->app->setBasePath($this->dir);
        file_put_contents("{$this->dir}/.env", "SERVER_KIT_3_ALIAS=test\nSERVER_KIT_3_HOST=203.0.113.9\nSERVER_KIT_3_USER=deploy\nSERVER_KIT_3_URL=\nSERVER_KIT_3_SOURCE=https://github.com/Owner/app.git\n".($branch !== '' ? "SERVER_KIT_3_BRANCH={$branch}\n" : ''));
        config(['server-kit.servers' => ['test' => ['host' => '203.0.113.9', 'user' => 'deploy', 'path' => '/var/www/app', 'url' => '', 'branch' => $branch, 'source' => 'https://github.com/Owner/app.git']]]);
    }

    private ?\Closure $gitIn = null;

    public function test_deploy_completes_gitignore_and_offers_to_commit_it(): void
    {
        $this->project();
        file_put_contents("{$this->dir}/.gitignore", "origin.git/\n.env\n");
        ($this->gitIn)('commit', '-qam', 'fewer');
        ($this->gitIn)('push', '-q', 'origin', 'main');

        $this->artisan('server:deploy', ['server-name' => 'test', '--commit-and-push' => true])
            ->expectsQuestion('Choose', '2')   // Testing
            ->expectsOutputToContain('.gitignore let copies of .env, with its secrets, into git: added')
            ->expectsConfirmation('See the changes line by line?', 'no')
            ->expectsConfirmation('Commit all of it and push to origin/main?', 'no')
            ->assertFailed();
        $this->assertStringContainsString('.env.save', (string) file_get_contents("{$this->dir}/.gitignore"));
    }

    public function test_a_server_without_a_source_is_asked_and_it_is_written_down(): void
    {
        $this->project();
        file_put_contents("{$this->dir}/.env", str_replace("SERVER_KIT_3_SOURCE=https://github.com/Owner/app.git\n", '', file_get_contents("{$this->dir}/.env")));
        config(['server-kit.servers' => ['test' => ['host' => '203.0.113.9', 'user' => 'deploy', 'url' => '']]]);

        // Without a terminal nothing is assumed, not even this project's origin.
        $this->artisan('server:deploy', ['server-name' => 'test', '--yes' => true])
            ->expectsOutputToContain('test has no source')
            ->expectsOutputToContain('git@github.com:you/test.git')
            ->assertFailed();
        $this->assertStringNotContainsString('SOURCE', file_get_contents("{$this->dir}/.env"));

        // With one: both formats shown, a wrong answer asked again, the right one saved.
        $this->artisan('server:deploy', ['server-name' => 'test'])
            ->expectsOutputToContain('a folder here:  ~/test')
            ->expectsQuestion('Source', 'not a source')
            ->expectsOutputToContain('is neither a git address')
            ->expectsQuestion('Source', 'git@github.com:you/test.git')
            ->expectsQuestion('Choose', '2');   // Testing
        $this->assertStringContainsString("SERVER_KIT_3_SOURCE=git@github.com:you/test.git\n", file_get_contents("{$this->dir}/.env"));
    }

    public function test_without_a_terminal_deploy_refuses_another_branch_and_says_how_to_fix_it(): void
    {
        $this->project();
        ($this->gitIn)('switch', '-q', '-c', 'feature');

        $this->artisan('server:deploy', ['server-name' => 'test', '--yes' => true])
            ->expectsOutputToContain("You're on feature, but test deploys main.")
            ->expectsOutputToContain('composer server branch feature --server=test')
            ->assertFailed();
    }

    private function stopAfterTheMenus(): void
    {
        file_put_contents("{$this->dir}/.git/info/exclude", "config/\n");
        mkdir("{$this->dir}/config");
        file_put_contents("{$this->dir}/config/server-kit.php", "<?php return ['servers' => ServerList::fromEnv()];\n");
        $this->app->useConfigPath("{$this->dir}/config");
    }

    private function currentBranch(): string
    {
        return trim((string) shell_exec('git -C '.escapeshellarg($this->dir).' branch --show-current'));
    }

    public function test_on_another_branch_a_menu_offers_stop_switch_or_make_it_the_servers(): void
    {
        $this->project();
        ($this->gitIn)('switch', '-q', '-c', 'feature');

        // 0 (the default) changes nothing
        $this->artisan('server:deploy', ['server-name' => 'test'])
            ->expectsOutputToContain("You're on feature, but test deploys main:")
            ->expectsOutputToContain('[0] Stop: change nothing (default)')
            ->expectsOutputToContain('[1] Switch to main, then continue')
            ->expectsOutputToContain('[2] Deploy feature to test from now on')
            ->expectsQuestion('Choose', '0')
            ->expectsOutputToContain('Nothing was changed.')
            ->assertFailed();
        $this->assertSame('feature', $this->currentBranch());
        $this->assertStringNotContainsString('BRANCH', (string) file_get_contents("{$this->dir}/.env"));
    }

    public function test_menu_option_1_switches_to_the_servers_branch_and_goes_on(): void
    {
        $this->project();
        ($this->gitIn)('switch', '-q', '-c', 'feature');
        $this->stopAfterTheMenus();

        $this->artisan('server:deploy', ['server-name' => 'test'])
            ->expectsQuestion('Choose', '1')
            ->expectsOutputToContain('switched to main')
            ->expectsQuestion('Choose', '2')   // Testing
            ->assertFailed();   // it goes on, and stops where the test stops it
        $this->assertSame('main', $this->currentBranch());
    }

    public function test_menu_option_1_says_what_to_do_when_git_will_not_switch(): void
    {
        $this->project();
        file_put_contents("{$this->dir}/a.txt", "one\n");
        ($this->gitIn)('add', 'a.txt');
        ($this->gitIn)('commit', '-q', '-m', 'a');
        ($this->gitIn)('push', '-q', 'origin', 'main');
        ($this->gitIn)('switch', '-q', '-c', 'feature');
        file_put_contents("{$this->dir}/a.txt", "feature version\n");
        ($this->gitIn)('commit', '-q', '-am', 'feature');
        ($this->gitIn)('switch', '-q', 'main');
        file_put_contents("{$this->dir}/a.txt", "main version\n");
        ($this->gitIn)('commit', '-q', '-am', 'main');
        ($this->gitIn)('switch', '-q', 'feature');
        file_put_contents("{$this->dir}/a.txt", "an unsaved edit\n");   // the switch would overwrite it

        $this->artisan('server:deploy', ['server-name' => 'test'])
            ->expectsQuestion('Choose', '1')
            ->expectsOutputToContain("Couldn't switch to main")
            ->expectsOutputToContain('git stash')
            ->assertFailed();
        $this->assertSame('feature', $this->currentBranch());
    }

    public function test_menu_option_2_makes_this_branch_the_servers_and_goes_on(): void
    {
        $this->project();
        ($this->gitIn)('switch', '-q', '-c', 'feature');
        ($this->gitIn)('push', '-q', 'origin', 'feature');
        $this->stopAfterTheMenus();

        $this->artisan('server:deploy', ['server-name' => 'test'])
            ->expectsQuestion('Choose', '2')
            ->expectsQuestion('Choose', '2')   // Testing
            ->assertFailed();   // it goes on, and stops where the test stops it
        $this->assertStringContainsString("SERVER_KIT_3_BRANCH=feature\n", (string) file_get_contents("{$this->dir}/.env"));
        $this->assertSame('feature', $this->currentBranch());
    }

    public function test_deploy_needs_the_branch_on_origin(): void
    {
        $this->project('feature');
        ($this->gitIn)('switch', '-q', '-c', 'feature');

        $this->artisan('server:deploy', ['server-name' => 'test'])
            ->expectsQuestion('Choose', '2')   // Testing
            ->expectsOutputToContain("feature isn't on origin yet")
            ->assertFailed();
    }

    public function test_deploy_offers_what_the_server_will_not_get_as_a_menu(): void
    {
        $this->project();
        ($this->gitIn)('commit', '-q', '--allow-empty', '-m', 'two');
        file_put_contents("{$this->dir}/new.txt", 'x');

        // 2 = deploy without them: the default. Here it goes on to fail later (no server to reach), so only the menu is checked.
        $this->artisan('server:deploy', ['server-name' => 'test'])
            ->expectsOutputToContain('[0] Skip')
            ->expectsOutputToContain('[1] PHPStan and Pint only')
            ->expectsOutputToContain('[2] PHPStan, Pint and Laravel Tests (default)')
            ->expectsQuestion('Choose', '2')   // Testing
            ->expectsOutputToContain('Your changes')
            ->expectsOutputToContain('[0] Show me the 1 unpushed commit and 1 uncommitted change')
            ->expectsOutputToContain('[1] Commit and push all of it (default)')
            ->expectsOutputToContain('[2] Deploy without them')
            ->doesntExpectOutputToContain('Deploy without the tests')
            ->expectsQuestion('Choose', '0')
            ->expectsOutputToContain('Committed, not pushed yet')
            ->expectsOutputToContain('Not committed yet')
            ->expectsOutputToContain('new.txt')
            ->expectsQuestion('Choose', '2')
            ->run();
    }

    public function test_the_menu_for_one_unpushed_commit_says_so(): void
    {
        $this->project();
        ($this->gitIn)('commit', '-q', '--allow-empty', '-m', 'two');

        $this->artisan('server:deploy', ['server-name' => 'test'])
            ->expectsQuestion('Choose', '2')   // Testing
            ->expectsOutputToContain('[0] Show me the 1 unpushed commit')
            ->expectsOutputToContain('[1] Push 1 unpushed commit (default)')
            ->expectsOutputToContain('[2] Deploy without it')
            ->expectsQuestion('Choose', '2')
            ->run();
    }

    public function test_with_yes_the_extras_are_left_out_and_it_says_how_to_include_them(): void
    {
        $this->project();
        ($this->gitIn)('commit', '-q', '--allow-empty', '-m', 'two');

        $this->artisan('server:deploy', ['server-name' => 'test', '--yes' => true])
            ->expectsOutputToContain('1 unpushed commit will not be included. To include it: composer server deploy test --commit-and-push')
            ->run();
    }

    public function test_deploy_commit_changes_nothing_until_agreed(): void
    {
        $this->project();
        file_put_contents("{$this->dir}/new.txt", "a line to read\n");

        $this->artisan('server:deploy', ['server-name' => 'test', '--commit-and-push' => true])
            ->expectsQuestion('Choose', '2')   // Testing
            ->expectsOutputToContain('Not committed yet')
            ->expectsOutputToContain('new.txt')
            ->expectsConfirmation('See the changes line by line?', 'yes')
            ->expectsOutputToContain('+a line to read')
            ->expectsConfirmation('Commit all of it and push to origin/main?', 'no')
            ->expectsOutputToContain('Nothing was committed, pushed or deployed.')
            ->assertFailed();

        $this->assertSame("?? new.txt\n", (string) shell_exec('git -C '.escapeshellarg($this->dir).' status --porcelain -- new.txt'));
    }

    public function test_deploy_commit_stops_before_committing_a_copy_of_env(): void
    {
        $this->project();
        file_put_contents("{$this->dir}/.env.swp", 'x');
        ($this->gitIn)('add', '-f', '.env.swp');

        $this->artisan('server:deploy', ['server-name' => 'test', '--commit-and-push' => true])
            ->expectsQuestion('Choose', '2')   // Testing
            ->expectsOutputToContain('Nothing was committed or pushed: a copy of .env')
            ->expectsOutputToContain("git rm --cached '.env.swp'")
            ->assertFailed();
    }

    public function test_deploy_commit_commits_and_pushes_what_was_agreed_to(): void
    {
        $this->project();
        ($this->gitIn)('config', 'user.name', 't');
        ($this->gitIn)('config', 'user.email', 't@example.com');
        file_put_contents("{$this->dir}/new.txt", 'x');
        // Stops the deploy right after the push, before any server is touched.
        mkdir("{$this->dir}/config");
        file_put_contents("{$this->dir}/config/server-kit.php", "<?php return ['servers' => ServerList::fromEnv()];\n");
        $this->app->useConfigPath("{$this->dir}/config");

        // the short form, --commit, still works
        $this->artisan('server:deploy', ['server-name' => 'test', '--commit' => true])
            ->expectsQuestion('Choose', '2')   // Testing
            ->expectsConfirmation('See the changes line by line?', 'no')
            ->expectsConfirmation('Commit all of it and push to origin/main?', 'yes')
            ->expectsQuestion('Commit message', 'the new file')
            ->expectsOutputToContain('to origin/main')
            ->doesntExpectOutputToContain('will not be included')
            ->assertFailed();

        $pushed = (string) shell_exec('git -C '.escapeshellarg("{$this->dir}/origin.git").' log -1 --format=%s --name-only main');
        $this->assertStringStartsWith("the new file\n", $pushed);
        $this->assertStringContainsString('new.txt', $pushed);
    }

    public function test_menu_option_1_commits_and_pushes_then_the_menu_comes_back_to_pick_how_to_deploy(): void
    {
        $this->project();
        ($this->gitIn)('config', 'user.name', 't');
        ($this->gitIn)('config', 'user.email', 't@example.com');
        file_put_contents("{$this->dir}/new.txt", 'x');
        file_put_contents("{$this->dir}/.git/info/exclude", "config/\n");   // the config below is not one of the changes
        // Stops the deploy right after the menu, before any server is touched.
        mkdir("{$this->dir}/config");
        file_put_contents("{$this->dir}/config/server-kit.php", "<?php return ['servers' => ServerList::fromEnv()];\n");
        $this->app->useConfigPath("{$this->dir}/config");

        $this->artisan('server:deploy', ['server-name' => 'test'])
            ->expectsQuestion('Choose', '2')   // Testing
            ->expectsOutputToContain('[1] Commit and push 1 uncommitted change')
            ->expectsQuestion('Choose', '1')
            ->expectsQuestion('Commit message', 'the new file')
            ->expectsOutputToContain('to origin/main')
            // nothing is left: no show or push, the numbers of the others stay put
            ->assertFailed();

        $this->assertStringStartsWith("the new file\n", (string) shell_exec('git -C '.escapeshellarg("{$this->dir}/origin.git").' log -1 --format=%s --name-only main'));
    }

    public function test_no_menu_when_everything_is_on_origin(): void
    {
        $this->project();
        file_put_contents("{$this->dir}/.git/info/exclude", "config/\n");
        mkdir("{$this->dir}/config");
        file_put_contents("{$this->dir}/config/server-kit.php", "<?php return ['servers' => ServerList::fromEnv()];\n");
        $this->app->useConfigPath("{$this->dir}/config");

        $this->artisan('server:deploy', ['server-name' => 'test'])
            ->expectsQuestion('Choose', '2')   // Testing
            ->doesntExpectOutputToContain('Your changes')
            ->assertFailed();
    }

    public function test_branch_shows_and_sets_the_branch(): void
    {
        $this->project();

        $this->artisan('server:branch', ['--server' => 'test'])
            ->expectsOutputToContain('test deploys main.')
            ->assertSuccessful();

        $this->artisan('server:branch', ['branch' => 'bad..name', '--server' => 'test'])
            ->expectsOutputToContain("isn't a valid branch name")
            ->assertFailed();

        $this->artisan('server:branch', ['branch' => 'feature', '--server' => 'test'])
            ->expectsOutputToContain('test deploys feature (SERVER_KIT_3_BRANCH)')
            ->expectsOutputToContain("feature isn't on origin yet")
            ->assertSuccessful();
        $this->assertStringContainsString("SERVER_KIT_3_BRANCH=feature\n", file_get_contents("{$this->dir}/.env"));

        $this->artisan('server:branch', ['branch' => 'main', '--server' => 'test'])
            ->doesntExpectOutputToContain("isn't on origin")
            ->assertSuccessful();
        $this->assertStringContainsString("SERVER_KIT_3_BRANCH=main\n", file_get_contents("{$this->dir}/.env"));
        $this->assertStringNotContainsString('feature', file_get_contents("{$this->dir}/.env"));
    }

    public function test_edit_changes_a_server_in_env(): void
    {
        $this->project();
        $home = getenv('HOME');
        putenv("HOME={$this->dir}");   // never touch the real known_hosts
        try {
            mkdir("{$this->dir}/.ssh");
            (new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-f', "{$this->dir}/k"]))->mustRun();
            file_put_contents("{$this->dir}/.ssh/known_hosts", '203.0.113.9 '.implode(' ', array_slice(explode(' ', trim(file_get_contents("{$this->dir}/k.pub"))), 0, 2))."\n");

            $this->artisan('server:edit', ['--server' => 'test', '--host' => '203.0.113.20', '--user' => 'root', '--url' => 'https://Example.com/'])
                ->expectsOutputToContain('host 203.0.113.9 → 203.0.113.20')
                ->expectsOutputToContain('old host key for 203.0.113.9 removed')
                ->assertSuccessful();

            $env = file_get_contents("{$this->dir}/.env");
            $this->assertStringContainsString("SERVER_KIT_3_HOST=203.0.113.20\n", $env);
            $this->assertStringContainsString("SERVER_KIT_3_USER=root\n", $env);
            $this->assertStringContainsString("SERVER_KIT_3_URL=https://example.com\n", $env, 'saved the way deploy saves it');
            $this->assertStringNotContainsString('203.0.113.9 ', file_get_contents("{$this->dir}/.ssh/known_hosts"));

            // Rebuilt at the same address: only the host key goes.
            $this->artisan('server:edit', ['--server' => 'test', '--forget-key' => true])->assertSuccessful();

            // Logged in as the admin user, which a rebuilt cloud server doesn't have: root is offered.
            $this->artisan('server:edit', ['--server' => 'test', '--user' => 'admin'])->assertSuccessful();
            $this->artisan('server:edit', ['--server' => 'test', '--forget-key' => true])
                ->expectsConfirmation('A rebuilt cloud server usually has only root. Log in as root instead of admin? (setup makes admin again)', 'yes')
                ->assertSuccessful();
            $this->assertStringContainsString("SERVER_KIT_3_USER=root\n", file_get_contents("{$this->dir}/.env"));

            foreach ([['--port' => '0'], ['--type' => 'php'], ['--host' => 'not a host'], ['--user' => 'Bad User'], ['--alias' => 'all'], ['--alias' => 'web-2'], ['--alias' => '2web']] as $bad) {
                $this->artisan('server:edit', ['--server' => 'test', ...$bad])->assertFailed();
            }
            $this->artisan('server:edit', ['--server' => 'test', '--url' => '-', '--tags' => 'web, Prod'])->assertSuccessful();
            $env = file_get_contents("{$this->dir}/.env");
            $this->assertStringContainsString("SERVER_KIT_3_URL=\n", $env);
            $this->assertStringContainsString("SERVER_KIT_3_TAGS=web,prod\n", $env);

            file_put_contents("{$this->dir}/rename-ssh", "#!/bin/sh\ncat >/dev/null\necho renamed=yes\n");
            chmod("{$this->dir}/rename-ssh", 0755);
            $this->app->bind(\PaulBonnette\ServerKit\Ssh\Ssh::class, fn () => new \PaulBonnette\ServerKit\Ssh\Ssh([], "{$this->dir}/rename-ssh"));
            $this->artisan('server:edit', ['--server' => 'test', '--alias' => 'staging'])
                ->expectsConfirmation('Rename it now?', 'yes')
                ->expectsOutputToContain('test is now called staging')
                ->assertSuccessful();
            $env = file_get_contents("{$this->dir}/.env");
            $this->assertStringContainsString("SERVER_KIT_3_ALIAS=staging\n", $env);

            $this->artisan('server:edit', ['--server' => 'staging', '--no-interaction' => true])->assertFailed();   // no terminal, nothing to change
        } finally {
            putenv("HOME={$home}");
        }
    }

    public function test_edit_asks_for_each_setting_in_a_terminal(): void
    {
        $this->project();
        $home = getenv('HOME');
        putenv("HOME={$this->dir}");
        try {
            // A rebuilt server: same address, log in as root again, forget the old host key.
            $this->artisan('server:edit', ['--server' => 'test'])
                ->expectsQuestion('IP address or domain', '203.0.113.9')
                ->expectsQuestion('Log in as (a rebuilt cloud server: root)', 'root')
                ->expectsQuestion('SSH port', '22')
                ->expectsQuestion('Site\'s domain ("-" for none)', '')
                ->expectsOutputToContain('Database password will be initialized on the server with a random string.')
                ->expectsQuestion('Type (laravel-caddy, laravel-nginx, pi-python, pi-python-http, sftp-backup)', 'laravel-caddy')
                ->expectsQuestion('Tags, comma separated ("-" for none)', '')
                ->expectsQuestion('Branch deploy puts on it', 'main')
                ->expectsConfirmation('Was test rebuilt (a fresh install at the same address)? Then forget its old SSH host key', 'yes')
                ->expectsOutputToContain('user deploy → root')
                ->assertSuccessful();

            $env = file_get_contents("{$this->dir}/.env");
            $this->assertStringContainsString("SERVER_KIT_3_USER=root\n", $env);
            $this->assertStringNotContainsString('DB_PASSWORD', $env, 'none set: deploy makes a random one');

            // Set with the option: saved, never shown; then asked without echo, Enter keeps it.
            $this->artisan('server:edit', ['--server' => 'test', '--db-password' => 'correct-horse-battery'])
                ->expectsOutputToContain('db-password changed')
                ->doesntExpectOutputToContain('correct-horse-battery')
                ->assertSuccessful();
            $this->assertStringContainsString("SERVER_KIT_3_DB_PASSWORD=correct-horse-battery\n", file_get_contents("{$this->dir}/.env"));
        } finally {
            putenv("HOME={$home}");
        }
    }

    public function test_env_is_made_once_with_a_key_and_database(): void
    {
        // A stand-in sudo: runs the command as this user, with this user's group for www-data.
        mkdir("{$this->dir}/bin");
        file_put_contents("{$this->dir}/bin/sudo", "#!/bin/bash\nshift\nargs=()\nfor a in \"\$@\"; do [ \"\$a\" = www-data ] && a=\$(id -gn); args+=(\"\$a\"); done\nexec \"\${args[@]}\"\n");
        chmod("{$this->dir}/bin/sudo", 0755);
        $me = trim((string) shell_exec('id -un'));
        $run = function (string $app, string $script) {
            $p = new Process(['bash', '-s'], null, ['PATH' => "{$this->dir}/bin:".getenv('PATH')]);
            $p->setInput($script);
            $p->run();
            $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput().$p->getOutput());

            return $p->getOutput();
        };

        // SQLite (Laravel's default): the database file, no password.
        $app = "{$this->dir}/app";
        mkdir($app);
        file_put_contents("{$app}/.env.example", "APP_NAME=Laravel\nAPP_ENV=local\nAPP_KEY=\nAPP_DEBUG=true\nAPP_URL=http://localhost\nDB_CONNECTION=sqlite\n# DB_DATABASE=laravel\nMAIL_MAILER=log\n");
        $out = $run($app, DeployScripts::env($app, $me, ['APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => 'https://example.com'], database: 'example_com'));

        $env = file_get_contents("{$app}/.env");
        $this->assertMatchesRegularExpression('/^APP_KEY=base64:[A-Za-z0-9+\/]{43}=$/m', $env, 'a new key');
        $this->assertStringContainsString("APP_ENV=production\nAPP_KEY=", $env, 'set where the line was');
        $this->assertStringContainsString("APP_DEBUG=false\nAPP_URL=https://example.com\n", $env);
        $this->assertStringContainsString("DB_DATABASE={$app}/database/database.sqlite\n", $env, 'the commented-out line, filled in');
        $this->assertStringContainsString("MAIL_MAILER=log\n", $env, 'the rest as in .env.example');
        $this->assertFileExists("{$app}/database/database.sqlite");
        $this->assertSame('640', substr(sprintf('%o', fileperms("{$app}/.env")), -3), 'readable by www-data only');
        $this->assertStringNotContainsString('base64:', $out, 'the key is never printed');
        $this->assertStringContainsString('SQLite database', $out);
        $this->assertStringContainsString("env=made\n", $out, 'deploy tells you it made .env');
        $this->assertMatchesRegularExpression('/^env_set=new APP_KEY; SQLite database /m', $out);

        // Only when there's no .env: an existing one is never touched.
        file_put_contents("{$app}/.env", "MINE=1\n");
        $kept = $run($app, DeployScripts::env($app, $me, ['APP_ENV' => 'production']));
        $this->assertStringContainsString('.env already there: left as it is', $kept);
        $this->assertStringContainsString("env=kept\n", $kept);
        $this->assertSame("MINE=1\n", file_get_contents("{$app}/.env"));

        // MySQL with no MySQL on the server: name, user and a random password, and what to do.
        unlink("{$app}/.env");
        file_put_contents("{$app}/.env.example", "DB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_DATABASE=laravel\nDB_USERNAME=root\nDB_PASSWORD=\n");
        $out = $run($app, str_replace('command -v mysql', 'false', DeployScripts::env($app, $me, [], database: 'example_com')));
        $env = file_get_contents("{$app}/.env");
        $this->assertStringContainsString("DB_DATABASE=example_com\nDB_USERNAME=example_com\n", $env);
        $this->assertMatchesRegularExpression('/^DB_PASSWORD=[0-9a-f]{48}$/m', $env);
        $this->assertStringContainsString('no mysql server runs here: create database example_com and user example_com', $out);

        // The server's own user and password: used as given, the password never printed.
        unlink("{$app}/.env");
        $out = $run($app, str_replace('command -v mysql', 'false', DeployScripts::env($app, $me, [], database: 'example_com', username: 'site', password: 'correct-horse-battery')));
        $env = file_get_contents("{$app}/.env");
        $this->assertStringContainsString("DB_DATABASE=example_com\nDB_USERNAME=site\nDB_PASSWORD=correct-horse-battery\n", $env);
        $this->assertStringContainsString('DB_USERNAME site and its password', $out);
        $this->assertStringNotContainsString('correct-horse-battery', $out);
    }

    public function test_add_asks_for_the_next_server(): void
    {
        $this->app->setBasePath($this->dir);
        $env = "SERVER_KIT_1_ALIAS=production\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=deploy\n";
        file_put_contents("{$this->dir}/.env", $env);
        mkdir("{$this->dir}/config");
        config(['server-kit.servers' => ['production' => ['host' => '203.0.113.9', 'user' => 'deploy']]]);

        $this->artisan('server:add')
            ->doesntExpectOutputToContain('No servers yet')
            ->expectsQuestion("Server's IP address or domain", '198.51.100.2')
            ->expectsQuestion('Alias for it, like website or staging (lowercase letters and digits; also its database name)', 'production')
            ->expectsOutputToContain('production is taken')
            ->expectsQuestion('Alias for it, like website or staging (lowercase letters and digits; also its database name)', 'staging')
            ->expectsChoice('What kind of server is it?', 'laravel-caddy', ['A backup vault: other servers push backups to it over SFTP; it keeps them and rotates them, and nothing can delete them from outside', 'Laravel behind Caddy over HTTPS: medium to heavy load websites', 'Laravel behind nginx over HTTPS (port 443 only, certificates through DNS): high-volume websites', 'Python on a Raspberry Pi: sensors that push data out, no port open but SSH', 'Python on a Raspberry Pi with a browser page on port 80 (for your SSH_FROM addresses)', 'laravel-caddy', 'laravel-nginx', 'pi-python', 'pi-python-http', 'sftp-backup'])
            ->expectsQuestion('Log in as (a new cloud server: root)', 'root')
            ->expectsOutputToContain('config/server-kit.php written')
            ->expectsOutputToContain('composer server setup --server=staging')
            ->assertSuccessful();
        $this->assertSame([], require "{$this->dir}/config/server-kit.php", 'the short file changes nothing until you do');

        // The config command: already there, compared, then written again (the old one kept).
        file_put_contents("{$this->dir}/config/server-kit.php", "<?php return ['app' => ['queue_workers' => 2], 'types' => ['mine' => ['like' => 'laravel-caddy']]];");
        $this->artisan('server:config')->expectsOutputToContain('is already there')->assertSuccessful();
        $this->artisan('server:config', ['--compare' => true])
            ->expectsOutputToContain('~ app.queue_workers: 2, the standard 0')
            ->expectsOutputToContain('+ types.mine: {"like":"laravel-caddy"} (yours only)')
            ->assertSuccessful();
        $this->artisan('server:config', ['--force' => true])->expectsOutputToContain('Yours is in config/server-kit.old.php')->assertSuccessful();
        $this->assertStringContainsString('queue_workers', file_get_contents("{$this->dir}/config/server-kit.old.php"));
        $this->artisan('server:config', ['--compare' => true])->expectsOutputToContain('changes nothing')->assertSuccessful();
        $this->artisan('server:config', ['--all' => true])->expectsOutputToContain("'laravel-nginx' => [")->assertSuccessful();

        $this->assertSame(
            "# server-kit is a work in progress: not recommended for servers you care about yet.\n".\PaulBonnette\ServerKit\Console\EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=\n\n".str_replace("production\n", "production\nSERVER_KIT_1_TYPE=laravel-caddy\n", $env)."\nSERVER_KIT_2_ALIAS=staging\nSERVER_KIT_2_TYPE=laravel-caddy\nSERVER_KIT_2_HOST=198.51.100.2\nSERVER_KIT_2_USER=root\n",
            file_get_contents("{$this->dir}/.env"),
        );
        $this->assertArrayHasKey('staging', config('server-kit.servers'));
    }

    public function test_add_warns_about_a_host_already_there(): void
    {
        $this->app->setBasePath($this->dir);
        file_put_contents("{$this->dir}/.env", '');
        config(['server-kit.servers' => ['production' => ['host' => '203.0.113.9', 'user' => 'deploy',]]]);

        $this->artisan('server:add')
            ->expectsQuestion("Server's IP address or domain", '203.0.113.9')
            ->expectsConfirmation('203.0.113.9 is already in .env as production. Add it again under another name?', 'no')
            ->assertFailed();
        $this->assertSame('', file_get_contents("{$this->dir}/.env"));
    }

    public function test_add_without_a_terminal_needs_everything(): void
    {
        $this->app->setBasePath($this->dir);
        file_put_contents("{$this->dir}/.env", '');
        config(['server-kit.servers' => ['production' => ['host' => '203.0.113.9', 'user' => 'deploy',]]]);

        $this->artisan('server:add', ['name' => 'web2', '--no-interaction' => true])->assertFailed();
        $this->artisan('server:add', ['name' => 'web-2', '--host' => '198.51.100.2', '--user' => 'root', '--no-interaction' => true])
            ->expectsOutputToContain('lowercase letters and digits')
            ->assertFailed();
        $this->artisan('server:add', ['name' => 'production', '--host' => '198.51.100.2', '--user' => 'root', '--no-interaction' => true])
            ->expectsOutputToContain('production is taken')
            ->assertFailed();
        $this->artisan('server:add', ['name' => 'web2', '--host' => '198.51.100.2', '--user' => 'root', '--no-interaction' => true])
            ->assertSuccessful();
        $this->assertStringContainsString("SERVER_KIT_1_ALIAS=web2\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=198.51.100.2\nSERVER_KIT_1_USER=root\n", file_get_contents("{$this->dir}/.env"));
    }

    public function test_env_file_starts_with_the_notice_and_ssh_from(): void
    {
        $notice = EnvFile::NOTICE;

        // Nothing yet: at the end. Already there: unchanged.
        $this->assertSame("APP_NAME=x\n\n# server-kit is a work in progress: not recommended for servers you care about yet.\n".\PaulBonnette\ServerKit\Console\EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=\n", EnvFile::withHeader("APP_NAME=x\n"));
        $this->assertSame("APP_NAME=x\n\n# server-kit is a work in progress: not recommended for servers you care about yet.\n".\PaulBonnette\ServerKit\Console\EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=\n", EnvFile::withHeader(EnvFile::withHeader("APP_NAME=x\n")));

        // Servers before it: the block goes above them, with their heading.
        $this->assertSame("A=1\n\n# server-kit is a work in progress: not recommended for servers you care about yet.\n".\PaulBonnette\ServerKit\Console\EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=\n\n# Servers\nSERVER_KIT_1_HOST=a\n", EnvFile::withHeader("A=1\n# Servers\nSERVER_KIT_1_HOST=a\n"));

        // Only SSH_FROM there: the notice goes right above it and its comment.
        $this->assertSame("A=1\n\n# server-kit is a work in progress: not recommended for servers you care about yet.\n".\PaulBonnette\ServerKit\Console\EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=1.2.3.4\n", EnvFile::withHeader("A=1\n\n".EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=1.2.3.4\n"));

        // Only the notice: SSH_FROM goes right below it.
        $this->assertSame("{$notice}\n".EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=\nSERVER_KIT_1_HOST=a\n", EnvFile::withHeader("{$notice}\nSERVER_KIT_1_HOST=a\n"));

        // Every server says its type, right after its alias: none = laravel-caddy.
        $this->assertSame(
            "SERVER_KIT_1_ALIAS=web\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=a\nSERVER_KIT_2_ALIAS=pi\nSERVER_KIT_2_HOST=b\nSERVER_KIT_2_TYPE=pi-python\nSERVER_KIT_3_ALIAS=blank\n",
            EnvFile::withTypes("SERVER_KIT_1_ALIAS=web\nSERVER_KIT_1_HOST=a\nSERVER_KIT_2_ALIAS=pi\nSERVER_KIT_2_HOST=b\nSERVER_KIT_2_TYPE=pi-python\nSERVER_KIT_3_ALIAS=blank\n"),
        );
        $this->assertSame([1 => 'web'], \PaulBonnette\ServerKit\Servers\ServerList::untyped(['SERVER_KIT_1_ALIAS' => 'web', 'SERVER_KIT_1_HOST' => 'a', 'SERVER_KIT_2_ALIAS' => 'pi', 'SERVER_KIT_2_HOST' => 'b', 'SERVER_KIT_2_TYPE' => 'pi-python']));

        // Any change adds it: here, setting a value.
        $this->assertStringStartsWith("A=1\n\n{$notice}", (string) EnvFile::setServerValue("A=1\nSERVER_KIT_1_ALIAS=web\nSERVER_KIT_1_HOST=a\n", 'web', 'URL', 'x.com'));
    }

    public function test_env_file_servers(): void
    {
        // An empty .env: the first server, with a heading.
        [$text, $n] = EnvFile::addServer('', ['ALIAS' => 'test', 'HOST' => '203.0.113.9', 'USER' => 'root']);
        $this->assertSame(1, $n);
        $this->assertSame("# server-kit is a work in progress: not recommended for servers you care about yet.\n".\PaulBonnette\ServerKit\Console\EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=\n\n# Servers for `composer server ...` (server-kit)\n".\PaulBonnette\ServerKit\Console\EnvFile::SOURCE_COMMENT."\nSERVER_KIT_1_ALIAS=test\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=root\n", $text);

        // A block copied from .env.example with no HOST yet is filled in, not duplicated.
        $example = "APP_NAME=x\n\nSERVER_KIT_1_ALIAS=production\nSERVER_KIT_1_HOST=\nSERVER_KIT_1_USER=\nSERVER_KIT_1_PATH=\n\nOTHER=1\n";
        [$text, $n] = EnvFile::addServer($example, ['ALIAS' => 'test', 'HOST' => '203.0.113.9', 'USER' => 'root']);
        $this->assertSame(1, $n);
        $this->assertSame("APP_NAME=x\n\n# server-kit is a work in progress: not recommended for servers you care about yet.\n".\PaulBonnette\ServerKit\Console\EnvFile::SSH_FROM_COMMENT."\nSERVER_KIT_SSH_FROM=\n\nSERVER_KIT_1_ALIAS=test\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=root\nSERVER_KIT_1_PATH=\n\nOTHER=1\n", $text);

        // Servers already there: the next number.
        [$text, $n] = EnvFile::addServer($text, ['ALIAS' => 'web2', 'HOST' => '198.51.100.2']);
        $this->assertSame(2, $n);
        $this->assertStringEndsWith("OTHER=1\n\nSERVER_KIT_2_ALIAS=web2\nSERVER_KIT_2_HOST=198.51.100.2\n", $text);

        // Values asked once: an empty URL line still counts as answered.
        $this->assertFalse(EnvFile::hasServerValue($text, 'test', 'URL'));
        $text = EnvFile::setServerValue($text, 'test', 'URL', '');
        $this->assertTrue(EnvFile::hasServerValue($text, 'test', 'URL'));
        $this->assertStringContainsString("SERVER_KIT_1_PATH=\nSERVER_KIT_1_URL=\n", $text);
        $this->assertStringContainsString("SERVER_KIT_1_PATH=/var/www/a\$b\n", EnvFile::setServerValue($text, 'test', 'PATH', '/var/www/a$b'));
        $this->assertNull(EnvFile::setServerValue($text, 'nope', 'PATH', '/x'));
    }

    public function test_assets_are_built_from_the_commit_not_the_working_copy(): void
    {
        $git = fn (string ...$args) => (new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.com', ...$args], $this->dir))->mustRun()->getOutput();
        $git('init', '-q');
        file_put_contents("{$this->dir}/package.json", '{"scripts":{"build":"vite build"}}');
        file_put_contents("{$this->dir}/app.js", 'committed');
        $git('add', '.');
        $git('commit', '-qm', 'one');
        $commit = trim($git('rev-parse', 'HEAD'));
        file_put_contents("{$this->dir}/app.js", 'not committed');

        $this->assertNull(AssetBuild::nothingToBuild($this->dir));
        $build = new AssetBuild($this->dir, [
            'install' => 'true',
            'build' => 'mkdir -p public/build/assets && cp app.js public/build/assets/app.js && cp .env public/build/assets/env.txt && echo {} > public/build/manifest.json && touch public/build/hot',
        ]);
        $steps = [];
        $result = $build->build($commit, "VITE_APP_NAME=Shop\n", function (string $s) use (&$steps) { $steps[] = $s; });

        $out = "{$this->dir}/out";
        mkdir($out);
        (new Process(['tar', '-xzf', $result['archive'], '-C', $out]))->mustRun();
        unlink($result['archive']);
        $this->assertSame('committed', file_get_contents("{$out}/assets/app.js"));
        $this->assertSame("VITE_APP_NAME=Shop\n", file_get_contents("{$out}/assets/env.txt"));
        $this->assertFileExists("{$out}/manifest.json");
        $this->assertFileDoesNotExist("{$out}/hot");
        $this->assertSame(3, $result['files']);   // not hot
        $this->assertCount(2, $steps);
        $this->assertStringNotContainsString('server-kit-build', $git('worktree', 'list'));

        unlink("{$this->dir}/package.json");
        $this->assertSame('no package.json', AssetBuild::nothingToBuild($this->dir));
    }

    public function test_a_gateway_error_right_after_a_reload_is_asked_again_and_other_answers_are_not(): void
    {
        foreach ([502, 503, 504] as $code) {
            $this->assertTrue(SiteCheck::worthAnotherTry($code), (string) $code);
        }
        foreach ([200, 301, 404, 500] as $code) {
            $this->assertFalse(SiteCheck::worthAnotherTry($code), (string) $code);
        }
    }

    public function test_a_plain_http_site_never_waits_for_a_certificate_and_names_its_own_port(): void
    {
        $tls = 'cURL error 35: alert internal error';
        $this->assertSame([true, 'no HTTPS certificate yet'], SiteCheck::fetchError($tls, 'https://example.com'));
        $this->assertFalse(SiteCheck::fetchError($tls, 'http://example.com:80')[0], 'plain http: no certificate to wait for');
        $this->assertFalse(SiteCheck::fetchError('cURL error 60: x', 'http://example.com')[0]);
        $this->assertStringContainsString('port 80', SiteCheck::fetchError('cURL error 7: refused', 'http://example.com:80')[1]);
        $this->assertStringContainsString('port 4430', SiteCheck::fetchError('cURL error 7: refused', 'https://example.com:4430')[1]);
        $this->assertStringContainsString('port 443', SiteCheck::fetchError('cURL error 7: refused')[1]);
    }

    public function test_a_clean_project_is_built_in_place_with_its_own_vendor_and_a_changed_one_in_a_clean_copy(): void
    {
        $git = fn (string ...$args) => (new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.com', ...$args], $this->dir))->mustRun()->getOutput();
        $git('init', '-q');
        file_put_contents("{$this->dir}/.gitignore", "vendor/\nnode_modules/\npublic/build/\nout/\n.env\n");
        file_put_contents("{$this->dir}/package.json", '{"scripts":{"build":"vite build"}}');
        $git('add', '.');
        $git('commit', '-qm', 'one');
        $commit = trim($git('rev-parse', 'HEAD'));
        // what git ignores: only this folder has it (a build that imports from vendor/ needs it)
        mkdir("{$this->dir}/vendor");
        file_put_contents("{$this->dir}/vendor/flux.css", 'flux');
        mkdir("{$this->dir}/node_modules");
        file_put_contents("{$this->dir}/.env", "APP_NAME=mine\n");

        $build = new AssetBuild($this->dir, [
            'install' => 'touch installed',
            'build' => 'mkdir -p public/build && cp vendor/flux.css public/build/flux.css && echo "$VITE_APP_NAME" > public/build/name.txt && echo {} > public/build/manifest.json',
        ]);
        $this->assertTrue($build->canBuildHere($commit));
        $this->assertTrue($build->canBuildHere(substr($commit, 0, 7)));

        $steps = [];
        $result = $build->buildHere($commit, "VITE_APP_NAME=Shop\nOTHER=1\n", function (string $s) use (&$steps) { $steps[] = $s; });
        $out = "{$this->dir}/out";
        mkdir($out);
        (new Process(['tar', '-xzf', $result['archive'], '-C', $out]))->mustRun();
        unlink($result['archive']);

        $this->assertSame('flux', file_get_contents("{$out}/flux.css"), 'it could read vendor/');
        $this->assertSame("Shop\n", file_get_contents("{$out}/name.txt"), 'the server\'s VITE_ value reached the build');
        $this->assertSame("APP_NAME=mine\n", file_get_contents("{$this->dir}/.env"), 'your .env is left alone');
        $this->assertFileDoesNotExist("{$this->dir}/installed", 'node_modules was there: no install');
        $this->assertCount(1, $steps);
        $this->assertStringContainsString('your project folder', $steps[0]);

        // a change, a new file, or another commit: the clean copy is used
        file_put_contents("{$this->dir}/new.txt", 'x');
        $this->assertFalse($build->canBuildHere($commit));
        unlink("{$this->dir}/new.txt");
        $this->assertTrue($build->canBuildHere($commit));
        $this->assertFalse($build->canBuildHere(str_repeat('a', 40)));
        $this->assertFalse($build->canBuildHere('not a commit'));
    }

    public function test_asset_upload_keeps_this_build_and_purges_only_old_leftovers(): void
    {
        // Run the real script here: sudo and install's -o/-g are stood in for.
        $bin = "{$this->dir}/bin";
        mkdir($bin);
        file_put_contents("{$bin}/sudo", "#!/bin/sh\n[ \"\$1\" = -n ] && shift\nexec \"\$@\"\n");
        file_put_contents("{$bin}/install", <<<'SH'
        #!/bin/sh
        n=$#; i=0; skip=0
        for a in "$@"; do
          i=$((i + 1))
          if [ $skip = 1 ]; then skip=0
          elif [ "$a" = -o ] || [ "$a" = -g ]; then skip=1
          else set -- "$@" "$a"; fi
        done
        shift $n
        exec /usr/bin/install "$@"
        SH);
        chmod("{$bin}/sudo", 0755);
        chmod("{$bin}/install", 0755);

        $app = "{$this->dir}/app";
        mkdir("{$app}/public/build/assets", 0777, true);
        file_put_contents("{$app}/public/hot", 'http://localhost:5173');
        file_put_contents("{$app}/public/build/assets/old.js", 'old');           // an old build's file, 10 days
        file_put_contents("{$app}/public/build/assets/recent.js", 'recent');     // an old build's file, 2 days
        file_put_contents("{$app}/public/build/assets/same.js", 'same');         // in this build too, 10 days
        (new Process(['touch', '-d', '10 days ago', "{$app}/public/build/assets/old.js", "{$app}/public/build/assets/same.js"]))->mustRun();
        (new Process(['touch', '-d', '2 days ago', "{$app}/public/build/assets/recent.js"]))->mustRun();

        $new = "{$this->dir}/new";
        mkdir("{$new}/assets", 0777, true);
        file_put_contents("{$new}/assets/same.js", 'same');
        file_put_contents("{$new}/assets/app-abc.js", 'new');
        file_put_contents("{$new}/manifest.json", '{"new":true}');
        (new Process(['tar', '-C', $new, '-czf', "{$this->dir}/b.tgz", '.']))->mustRun();
        (new Process(['touch', '-d', '10 days ago', "{$new}/assets/same.js"]))->mustRun();

        $script = DeployScripts::assets($app, 'deploy', 'public/build', chunk_split(base64_encode((string) file_get_contents("{$this->dir}/b.tgz")), 76, "\n"), 7);
        $process = new Process(['bash', '-s'], null, ['PATH' => "{$bin}:".getenv('PATH')], $script);
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

        $b = "{$app}/public/build";
        $this->assertSame('{"new":true}', file_get_contents("{$b}/manifest.json"));
        $this->assertFileExists("{$b}/assets/app-abc.js");
        $this->assertFileExists("{$b}/assets/same.js");       // old by date, but this build has it
        $this->assertFileExists("{$b}/assets/recent.js");     // an earlier build's, under a week
        $this->assertFileDoesNotExist("{$b}/assets/old.js");  // an earlier build's, over a week
        $this->assertFileDoesNotExist("{$b}/manifest.json.new");
        $this->assertFileDoesNotExist("{$app}/public/hot");
        $this->assertStringContainsString('purged=1', $process->getOutput());
        $this->assertStringContainsString('uploaded=3', $process->getOutput());

        // The manifest goes last: every other file is in place before it changes.
        $this->assertGreaterThan(strpos($script, 'grep -vxE'), strpos($script, 'mv -f'));
    }

    public function test_deploy_says_which_repository_branch_and_commit_go_up(): void
    {
        $command = $this->app->make(\PaulBonnette\ServerKit\Console\DeployCommand::class);
        $command->setLaravel($this->app);
        $buffer = new \Symfony\Component\Console\Output\BufferedOutput;
        $command->setOutput(new \Illuminate\Console\OutputStyle(new \Symfony\Component\Console\Input\ArrayInput([]), $buffer));
        $say = new \ReflectionMethod($command, 'say');
        $say->invoke($command, GitRemote::parse('git@github.com:Owner/shop.git'),
            new \PaulBonnette\ServerKit\Servers\Server('web', '203.0.113.9', path: '/var/www/shop'), str_repeat('a', 40));

        $out = $buffer->fetch();
        $this->assertStringContainsString('Deploying github.com/Owner/shop to web (/var/www/shop):', $out);
        $this->assertStringContainsString('branch main as it is there: aaaaaaa', $out);
        $this->assertStringContainsString("git remote 'origin'", $out);
    }

    public function test_windows_npm_is_passed_over_for_nvms_node(): void
    {
        foreach (['nvm/versions/node/v20.1.0/bin', 'nvm/versions/node/v26.14.0/bin', 'linux/bin'] as $dir) {
            mkdir("{$this->dir}/{$dir}", 0777, true);
            touch("{$this->dir}/{$dir}/npm");
        }
        // AssetBuild only treats /mnt/... as Windows': stand in with a real /mnt path when there is none.
        $windows = is_dir('/mnt/c/Program Files/nodejs') && is_file('/mnt/c/Program Files/nodejs/npm') ? '/mnt/c/Program Files/nodejs' : null;
        if ($windows === null) {
            $this->markTestSkipped('needs a Windows npm under /mnt');
        }

        $this->assertNull(AssetBuild::nodePath("{$this->dir}/linux/bin:{$windows}", "{$this->dir}/nvm"));
        $this->assertSame("{$this->dir}/nvm/versions/node/v26.14.0/bin:{$windows}:/usr/bin",
            AssetBuild::nodePath("{$windows}:/usr/bin", "{$this->dir}/nvm"));

        $this->expectExceptionMessage("the npm found is Windows'");
        AssetBuild::nodePath("{$windows}:/usr/bin", "{$this->dir}/no-nvm");
    }

    public function test_site_state_is_said_plainly(): void
    {
        $failed = '{"level":"error","ts":1796504167.3,"logger":"tls.obtain","msg":"could not get certificate from issuer","identifier":"example.com","error":"[example.com] solving challenges: 203.0.113.9: Timeout during connect (likely firewall problem)"}';
        [$state, $why] = SiteCheck::certificate($failed);
        $this->assertStringContainsString("Let's Encrypt can't reach port 443", SiteCheck::certificate([
            '{"msg":"challenge failed","identifier":"example.com","error":"203.0.113.9: Timeout during connect (likely firewall problem)"}',
            '{"msg":"could not get certificate from issuer","identifier":"example.com","error":"no solvers available for remaining challenges"}',
        ])[1]);
        $this->assertSame('failed', $state);
        $this->assertStringContainsString("Let's Encrypt can't reach port 443", $why);
        $this->assertStringContainsString('Networking → Firewalls', $why);
        $this->assertStringContainsString('last try', $why);

        $this->assertSame('ok', SiteCheck::certificate('{"msg":"certificate obtained successfully","identifier":"example.com"}')[0]);
        $this->assertSame('trying', SiteCheck::certificate('{"msg":"obtaining certificate","identifier":"example.com"}')[0]);
        $this->assertSame('none', SiteCheck::certificate('')[0]);

        $this->assertSame([true, 'no HTTPS certificate yet'], SiteCheck::fetchError('cURL error 35: TLS connect error: error:0A000438:SSL routines::tlsv1 alert internal error'));
        $this->assertFalse(SiteCheck::fetchError('cURL error 28: Operation timed out')[0]);
        $this->assertStringContainsString('composer install', SiteCheck::status(500));
        $this->assertSame('answers 200', SiteCheck::status(200));
        $this->assertStringContainsString('"identifier":"example.com"', SiteCheck::caddyLog('example.com'));
    }

    public function test_update_brings_the_clone_to_the_branch_and_keeps_server_edits_safe(): void
    {
        $git = fn (string $dir, string ...$args) => trim((new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.com', ...$args], $dir))->mustRun()->getOutput());
        $origin = "{$this->dir}/origin.git";
        $work = "{$this->dir}/work";
        $app = "{$this->dir}/app";
        mkdir($work);
        $git($this->dir, 'init', '-q', '--bare', '-b', 'main', $origin);
        $git($work, 'init', '-q', '-b', 'main');
        file_put_contents("{$work}/a.txt", 'one');
        $git($work, 'add', '.');
        $git($work, 'commit', '-qm', 'one');
        $git($work, 'push', '-q', $origin, 'main');
        $git($this->dir, 'clone', '-q', $origin, $app);
        file_put_contents("{$app}/.env", 'APP_KEY=kept');

        file_put_contents("{$work}/a.txt", 'two');
        $git($work, 'commit', '-qam', 'two');
        $git($work, 'push', '-q', $origin, 'main');
        $tip = $git($work, 'rev-parse', 'HEAD');

        $run = fn () => tap(new Process(['bash', '-s'], null, null, DeployScripts::update($app, 'main', $tip)))->run();
        $p = $run();
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput().$p->getOutput());
        $this->assertSame($tip, $git($app, 'rev-parse', 'HEAD'));
        $this->assertSame('two', file_get_contents("{$app}/a.txt"));
        $this->assertSame('APP_KEY=kept', file_get_contents("{$app}/.env"));
        $this->assertStringContainsString('step=code updated', $p->getOutput());
        $this->assertStringContainsString('step=code already at', $run()->getOutput());

        // An edit made on the server is not thrown away.
        file_put_contents("{$app}/a.txt", 'edited on the server');
        $git($work, 'commit', '-qm', 'three', '--allow-empty');
        $git($work, 'push', '-q', $origin, 'main');
        $p = tap(new Process(['bash', '-s'], null, null, DeployScripts::update($app, 'main', $git($work, 'rev-parse', 'HEAD'))))->run();
        $this->assertStringContainsString('error=files were changed on the server', $p->getOutput());
        $this->assertSame('edited on the server', file_get_contents("{$app}/a.txt"));

        // A file mode change (storage made group-writable) isn't an edit.
        $git($app, 'checkout', '--', '.');
        chmod("{$app}/a.txt", 0775);
        $p = tap(new Process(['bash', '-s'], null, null, DeployScripts::update($app, 'main', $git($work, 'rev-parse', 'HEAD'))))->run();
        $this->assertTrue($p->isSuccessful(), $p->getOutput());
    }

    public function test_every_deploy_deletes_env_swp_even_when_git_tracks_it(): void
    {
        $git = fn (string $dir, string ...$args) => trim((new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.com', ...$args], $dir))->mustRun()->getOutput());
        $sh = fn (string $script) => tap(new Process(['bash', '-s'], null, null, $script))->run();
        [$origin, $work, $app] = ["{$this->dir}/origin.git", "{$this->dir}/work", "{$this->dir}/app"];
        mkdir($work);
        $git($this->dir, 'init', '-q', '--bare', '-b', 'main', $origin);
        $git($work, 'init', '-q', '-b', 'main');
        $push = function (string $name, string $swap) use ($git, $work, $origin) {
            file_put_contents("{$work}/a.txt", $name);
            file_put_contents("{$work}/.env.swp", $swap);
            file_put_contents("{$work}/.env.swo", $swap);
            $git($work, 'add', '-f', '.');
            $git($work, 'commit', '-qm', $name);
            $git($work, 'push', '-q', $origin, 'main');

            return $git($work, 'rev-parse', 'HEAD');
        };
        $one = $push('one', 'SECRET=1');
        $git($this->dir, 'clone', '-q', $origin, $app);
        file_put_contents("{$app}/.env", 'APP_KEY=kept');

        $p = $sh(DeployScripts::removeEditorCopies($app));
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
        $this->assertSame([], glob("{$app}/.env.sw*"));
        $this->assertStringContainsString('step=! .env.swp is in your repository too', $p->getOutput());
        $this->assertStringContainsString('step=! .env.swo is in your repository too', $p->getOutput());
        $this->assertStringNotContainsString('SECRET', $p->getOutput());

        // The next deploys aren't refused because it is missing, whether it changed in the repository or not.
        foreach ([$push('two', 'SECRET=1'), $push('three', 'SECRET=3')] as $commit) {
            $p = $sh(DeployScripts::update($app, 'main', $commit));
            $this->assertTrue($p->isSuccessful(), $p->getOutput().$p->getErrorOutput());
            $this->assertSame($commit, $git($app, 'rev-parse', 'HEAD'));
            $sh(DeployScripts::removeEditorCopies($app));
            $this->assertSame([], glob("{$app}/.env.sw*"));
        }
        $p = $sh(DeployScripts::rollback($app, 'main', $one));
        $this->assertTrue($p->isSuccessful(), $p->getOutput());
        $sh(DeployScripts::removeEditorCopies($app));
        $this->assertSame([], glob("{$app}/.env.sw*"), 'an older commit brought it back');

        // One left by an edit on the server; then none: nothing to say.
        $git($app, 'rm', '-q', '--cached', '.env.swp', '.env.swo');
        file_put_contents("{$app}/.env.swp", 'SECRET=4');
        file_put_contents("{$app}/.env.swn", 'SECRET=5');
        $p = $sh(DeployScripts::removeEditorCopies($app));
        $this->assertStringNotContainsString('repository', $p->getOutput());
        $this->assertSame([], glob("{$app}/.env.sw*"));
        $this->assertSame('', $sh(DeployScripts::removeEditorCopies($app))->getOutput());
        $this->assertSame('APP_KEY=kept', file_get_contents("{$app}/.env"));
    }

    public function test_the_copies_other_editors_make_go_too_and_backups_made_by_hand_stay(): void
    {
        $sh = fn (string $script) => tap(new Process(['bash', '-s'], null, null, $script))->run();
        $git = fn (string ...$args) => (new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.com', ...$args], $this->dir))->mustRun();
        $copies = ['.env.swp', '.env.swn', '..env.un~', '.env.save', '.env.save.1', '.env.save.12', '.env~', '#.env#', '..env.kate-swp'];
        $stay = ['.env', '.env.example', '.env.bak', '.env.old', '.env.backup', '.env.production', 'notes.save', 'file'];
        $git('init', '-q', '-b', 'main');
        foreach ([...$copies, ...$stay] as $file) {
            file_put_contents("{$this->dir}/{$file}", 'SECRET');
        }
        $git('add', '-f', '.');
        $git('commit', '-qm', 'all of them, by mistake');
        $first = trim($git('rev-parse', 'HEAD')->getOutput());
        $git('commit', '-qm', 'next', '--allow-empty');

        $p = $sh(DeployScripts::removeEditorCopies($this->dir));
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
        foreach ($copies as $file) {
            $this->assertFileDoesNotExist("{$this->dir}/{$file}");
            $this->assertStringContainsString("step={$file} deleted", $p->getOutput());
            $this->assertStringContainsString("git rm --cached '{$file}'", $p->getOutput());
        }
        foreach ($stay as $file) {
            $this->assertFileExists("{$this->dir}/{$file}");
        }
        $this->assertTrue($sh(DeployScripts::rollback($this->dir, 'main', $first))->isSuccessful(), 'missing copies are no change made on the server');
        file_put_contents("{$this->dir}/file", 'edited on the server');
        $this->assertStringContainsString('would be lost: file ', $sh(DeployScripts::rollback($this->dir, 'main', $first))->getOutput());
    }

    public function test_install_runs_composer_then_migrations_then_caches(): void
    {
        $script = DeployScripts::install('/var/www/shop');
        $order = array_map(fn ($s) => strpos($script, $s), ['composer install --no-dev', 'umask 007', 'migrate --force', 'artisan optimize', 'queue:restart']);
        $sorted = $order;
        sort($sorted);
        $this->assertNotContains(false, $order);
        $this->assertSame($sorted, $order, 'files the app writes are group-writable (www-data): logs, caches, compiled views');
        $this->assertStringNotContainsString('chmod -R', $script);
    }

    public function test_an_unguarded_config_file_is_caught_before_deploying(): void
    {
        file_put_contents("{$this->dir}/old.php", "<?php\nreturn [\n    'servers' => ServerList::fromEnv(),\n];\n");
        file_put_contents("{$this->dir}/new.php", "<?php\nreturn [\n    'servers' => class_exists(ServerList::class) ? ServerList::fromEnv() : [],\n];\n");

        $this->assertStringContainsString('class_exists', (string) \PaulBonnette\ServerKit\Console\DeployCommand::configProblem("{$this->dir}/old.php"));
        $this->assertNull(\PaulBonnette\ServerKit\Console\DeployCommand::configProblem("{$this->dir}/new.php"));
        $this->assertNull(\PaulBonnette\ServerKit\Console\DeployCommand::configProblem(dirname(__DIR__, 2).'/config/server-kit.php'));
    }
}
