<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use Illuminate\Console\OutputStyle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Console\DeployCommand;
use PaulBonnette\ServerKit\Console\SecurityTxtCommand;
use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PaulBonnette\ServerKit\Health\Checks\SecurityTxtFile;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\SecurityTxt;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

/** security.txt: the health check, the command that makes it, and the deploy that renews it. */
class SecurityTxtTest extends TestCase
{
    private string $dir;

    /** @var array<string, mixed> address => what the pretended site answers; anything else is a 404 */
    private array $web = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-security-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->app->useEnvironmentPath($this->dir);
        file_put_contents("{$this->dir}/.env", "APP_NAME=x\nSERVER_KIT_1_ALIAS=web\nSERVER_KIT_1_TYPE=laravel-caddy\nSERVER_KIT_1_HOST=203.0.113.9\nSERVER_KIT_1_USER=admin\n");
        Http::fake(function ($request) {
            $answer = $this->web[$request->url()] ?? Http::response('not found', 404);

            return $answer instanceof \Closure ? $answer() : $answer;
        });
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $entry */
    private function web(array $entry = []): Server
    {
        config(['server-kit.servers' => ['web' => $entry + ['host' => '203.0.113.9', 'user' => 'admin', 'url' => 'https://example.com', 'source' => 'git@github.com:you/shop.git']]]);

        return $this->app->make(ServerRepository::class)->all()['web'];
    }

    private function file(string $text): void
    {
        $this->web['https://example.com/.well-known/security.txt'] = Http::response($text);
    }

    private function check(?Server $server = null): Result
    {
        return (new SecurityTxtFile)->evaluate($server ?? $this->web(), null);
    }

    /** A pretended ssh that runs nothing: it keeps what it was sent, and answers. */
    private function ssh(string $body): void
    {
        file_put_contents("{$this->dir}/ssh", "#!/bin/sh\ncat > {$this->dir}/sent\n{$body}\n");
        chmod("{$this->dir}/ssh", 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh([], "{$this->dir}/ssh"));
    }

    private function sent(): string
    {
        preg_match("/printf %s '([^']+)' \\| base64 -d/", (string) @file_get_contents("{$this->dir}/sent"), $m);

        return (string) base64_decode($m[1] ?? '');
    }

    public function test_a_missing_file_is_a_warning_with_the_command_that_makes_it(): void
    {
        $result = $this->check();
        $this->assertSame(Status::Warn, $result->status);
        $this->assertSame('missing: nobody can see how to report a security problem', $result->message);
        $this->assertSame('Run: composer server security-txt --server=web', $result->hint);

        // An app that answers every address with its own page.
        $this->file('<!DOCTYPE html><title>Shop</title> Contact: us');
        $this->assertStringStartsWith('missing', $this->check()->message);
    }

    public function test_a_right_file_passes_and_says_the_contact_and_the_date(): void
    {
        $server = $this->web(['security_contact' => '/contact']);
        $this->web['https://example.com/contact'] = Http::response('<form>');
        $this->file(SecurityTxt::text($server, 'https://example.com/contact', time()));

        $result = $this->check($server);
        $this->assertSame(Status::Ok, $result->status, $result->message);
        $this->assertMatchesRegularExpression('~^reports go to https://example.com/contact, valid until [A-Z][a-z]{2} \d+, \d{4}$~', $result->message);

        $this->file(SecurityTxt::text($server, 'mailto:you@example.com', time()));
        $this->assertStringContainsString('reports go to you@example.com (not tested)', $this->check($this->web())->message);
    }

    public function test_the_contact_page_must_be_there(): void
    {
        $this->file("Contact: https://example.com/contact\nExpires: ".gmdate('c', time() + 86400 * 90)."\n");
        $page = 'https://example.com/contact';
        $to = fn (string $where) => Http::response('', 302, ['Location' => $where]);
        foreach ([
            "its contact page answers 404: {$page}" => Http::response('', 404),
            "its contact page answers 410: {$page}" => Http::response('', 410),
            "its contact page answers 500: {$page}" => Http::response('', 500),
            "its contact page answers 403: {$page}" => Http::response('', 403),
            "its contact page needs a login: {$page}" => $to('/login'),
            "its contact page only redirects: {$page}" => $to('/contact'),
            "its contact page doesn't answer: {$page}" => fn () => throw new ConnectionException('cURL error 28'),
        ] as $message => $answer) {
            $this->web[$page] = $answer;
            $result = $this->check();
            $this->assertSame(Status::Fail, $result->status, $message);
            $this->assertSame($message, $result->message);
        }
        // A normal redirect is followed to the page itself.
        $this->web[$page] = $to('https://www.example.com/contact/');
        $this->assertSame("its contact page answers 404: {$page}", $this->check()->message);
        $this->web['https://www.example.com/contact/'] = Http::response('<form>');
        $this->assertSame(Status::Ok, $this->check()->status);
    }

    public function test_a_page_on_another_site_may_turn_programs_away(): void
    {
        $server = $this->web();
        $this->web['https://report.example.org/you'] = Http::response('', 403);
        $this->assertNull(SecurityTxt::pageProblem('https://report.example.org/you', $server));
        $this->web['https://report.example.org/you'] = Http::response('', 404);
        $this->assertNotNull(SecurityTxt::pageProblem('https://report.example.org/you', $server));
    }

    public function test_dates_and_contacts_that_are_wrong(): void
    {
        $this->web['https://example.com/contact'] = Http::response('<form>');
        $in = fn (int $days) => "Contact: https://example.com/contact\nExpires: ".gmdate('Y-m-d\TH:i:s\Z', time() + $days * 86400 + 60)."\n";
        foreach ([
            [$in(-5), Status::Fail, 'it ended on '],
            [$in(12), Status::Warn, 'it ends in 12 days, on '],
            [$in(1), Status::Warn, 'it ends in 1 day, on '],
            ["Contact: https://example.com/contact\n", Status::Fail, 'it has no Expires line'],
            ["Contact: https://example.com/contact\nExpires: soon\n", Status::Fail, 'it has no Expires line'],
            ['Expires: '.gmdate('c', time() + 86400 * 90)."\n", Status::Fail, 'it has no Contact line'],
            ["Contact: http://example.com/contact\nExpires: ".gmdate('c', time() + 86400 * 90)."\n", Status::Fail, 'is not a page of the site'],
        ] as [$text, $status, $message]) {
            $this->file($text);
            $result = $this->check();
            $this->assertSame($status, $result->status, $message);
            $this->assertStringContainsString($message, $result->message);
            str_starts_with($text, 'Contact') && $this->assertStringContainsString('://example.com/contact', $result->message, 'where reports go is always there');
            $this->assertStringContainsString('Change public/.well-known/security.txt in the project', (string) $result->hint, 'it is their own file');
        }
        $this->file($in(31));
        $this->assertSame(Status::Ok, $this->check()->status);

        // Ours, and .env was changed since.
        $this->file('# '.SecurityTxt::MARK."\n".$in(90));
        $result = $this->check($this->web(['security_contact' => '/report']));
        $this->assertSame(Status::Warn, $result->status);
        $this->assertSame('reports go to https://example.com/contact, and .env says https://example.com/report', $result->message);
    }

    public function test_where_it_applies(): void
    {
        $check = new SecurityTxtFile;
        $this->assertTrue($check->applies($this->web()));
        $this->assertFalse($check->applies($this->web(['basic_auth' => 'user:longpassword'])), 'nobody outside can read it');
        $this->assertFalse($check->applies($this->web(['url' => 'http://example.com:8080'])), 'it must be read over https');
        $this->assertFalse($check->applies($this->web(['url' => null])));
        $this->assertSame('website', $check->group());
    }

    public function test_contacts_as_people_write_them(): void
    {
        $server = $this->web();
        foreach (['/contact' => 'https://example.com/contact', 'you@example.com' => 'mailto:you@example.com', 'https://report.example.org/x?y=1' => 'https://report.example.org/x?y=1'] as $value => $full) {
            $this->assertSame($full, SecurityTxt::full($value, $server));
            $this->assertNull(SecurityTxt::problem($full), $value);
        }
        foreach (['contact', 'http://example.com/contact', '/con tact', "/contact\nExpires: x", '/contact#form', '/a"b', "/a'b", '/$(id)', 'mailto:nobody', 'https://'] as $bad) {
            $this->assertNotNull(SecurityTxt::problem(SecurityTxt::full($bad, $server)), $bad);
        }
    }

    public function test_the_command_checks_the_page_saves_the_contact_and_makes_the_file(): void
    {
        $this->web();
        $this->ssh('echo made=yes');
        $this->web['https://example.com/contact'] = Http::response('<form>');
        $asked = 0;
        $this->web['https://example.com/.well-known/security.txt'] = function () use (&$asked) {   // there once the server has it
            $asked++;

            return $this->sent() === '' ? Http::response('', 404) : Http::response($this->sent());
        };

        $this->artisan('server:security-txt', ['--server' => 'web', '--contact' => '/contact'])
            ->expectsOutputToContain('✓ This computer   SERVER_KIT_1_SECURITY_CONTACT=/contact added to .env')
            ->expectsOutputToContain('✓ Live server     security.txt added: https://example.com/.well-known/security.txt')
            ->assertSuccessful();

        $this->assertStringContainsString("\nSERVER_KIT_1_SECURITY_CONTACT=/contact\n", file_get_contents("{$this->dir}/.env")."\n");
        $this->assertStringContainsString("Contact: https://example.com/contact\n", $this->sent());
        $this->assertStringContainsString("Canonical: https://example.com/.well-known/security.txt\n", $this->sent());
        $until = SecurityTxt::parse($this->sent())['expires'] ?? 0;
        $this->assertLessThan(time() + 365 * 86400, $until, 'less than a year');
        $this->assertGreaterThan(time() + 350 * 86400, $until);
        $this->assertSame(2, $asked, 'looked before, and after');
    }

    public function test_a_second_time_it_says_what_really_changed(): void
    {
        $this->web['https://example.com/.well-known/security.txt'] = fn () => Http::response($this->sent() ?: '', $this->sent() === '' ? 404 : 200);
        $this->web['https://example.com/contact'] = $this->web['https://example.com/report'] = Http::response('<form>');
        $this->web(['security_contact' => '/contact']);
        $this->ssh('echo was=https://example.com/contact; echo made=yes');
        $this->artisan('server:security-txt', ['--server' => 'web', '--yes' => true])
            ->expectsOutputToContain('✓ This computer   nothing to change in .env')
            ->expectsOutputToContain('✓ Live server     security.txt renewed: ')->assertSuccessful();

        $this->artisan('server:security-txt', ['--server' => 'web', '--contact' => '/report'])
            ->expectsOutputToContain('✓ This computer   SERVER_KIT_1_SECURITY_CONTACT=/report changed in .env')
            ->expectsOutputToContain('✓ Live server     security.txt changed: ')->assertSuccessful();
    }

    /** One in .env doesn't mean it is still the right one. */
    public function test_it_asks_every_time_and_enter_keeps_the_contact(): void
    {
        $this->web['https://example.com/.well-known/security.txt'] = fn () => Http::response($this->sent() ?: '', $this->sent() === '' ? 404 : 200);
        $this->web['https://example.com/report'] = $this->web['https://example.com/new'] = Http::response('<form>');
        $this->web(['security_contact' => '/report']);
        $this->ssh('echo was=https://example.com/report; echo made=yes');
        $ask = function (string $answers): string {
            $command = $this->app->make(SecurityTxtCommand::class);
            $command->setLaravel($this->app);
            $input = new ArrayInput(['--server' => 'web']);
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, $answers);
            rewind($stream);
            $input->setStream($stream);
            $command->run($input, $out = new BufferedOutput);

            return $out->fetch();
        };
        $said = $ask("\n");
        $this->assertStringContainsString('/report', explode('This computer', $said)[0], 'the current one is shown');
        $this->assertStringContainsString('nothing to change in .env', $said);
        $this->assertStringContainsString('security.txt renewed', $said);

        $said = $ask("/new\n");
        $this->assertStringContainsString('SERVER_KIT_1_SECURITY_CONTACT=/new changed in .env', $said);
        $this->assertStringContainsString('security.txt changed', $said);

        // The page is gone: Enter doesn't take it, and Enter once more takes nothing else either.
        unset($this->web['https://example.com/report']);
        $this->web['https://example.com/contact'] = Http::response('<form>');
        $this->web(['security_contact' => '/report']);
        unlink("{$this->dir}/sent");
        $said = $ask("\n\n\n");
        $this->assertStringContainsString('its contact page answers 404: https://example.com/report', $said);
        $this->assertStringContainsString('it needs a contact', $said);
        $this->assertFileDoesNotExist("{$this->dir}/sent");
    }

    public function test_no_contact_no_file_and_a_page_that_is_gone_changes_nothing(): void
    {
        $this->web();
        $this->ssh('echo made=yes');
        $env = file_get_contents("{$this->dir}/.env");

        $this->artisan('server:security-txt', ['--server' => 'web', '--no-interaction' => true])
            ->expectsOutputToContain('composer server security-txt --server=web --contact=/contact')->assertFailed();
        $this->artisan('server:security-txt', ['--server' => 'web', '--contact' => '/gone'])
            ->expectsOutputToContain('its contact page answers 404: https://example.com/gone')->assertFailed();

        $this->assertSame($env, file_get_contents("{$this->dir}/.env"));
        $this->assertFileDoesNotExist("{$this->dir}/sent");
    }

    public function test_it_asks_and_offers_contact_when_that_page_is_there(): void
    {
        $this->web();
        $this->ssh('echo made=yes');
        $this->web['https://example.com/contact'] = Http::response('<form>');
        $this->artisan('server:security-txt', ['--server' => 'web'])
            ->expectsQuestion(SecurityTxtCommand::QUESTION, '/nothere')
            ->expectsOutputToContain('its contact page answers 404: https://example.com/nothere')
            ->expectsQuestion('', '/contact')
            ->expectsOutputToContain('SERVER_KIT_1_SECURITY_CONTACT=/contact')
            ->run();
        $this->assertStringContainsString('Contact: https://example.com/contact', $this->sent());
    }

    public function test_the_projects_own_file_is_left_alone(): void
    {
        $this->web();
        $this->ssh('echo made=yes');
        $this->file("Contact: mailto:you@example.com\nExpires: 2099-01-01T00:00:00Z\n");
        $this->artisan('server:security-txt', ['--server' => 'web', '--contact' => '/contact'])
            ->expectsOutputToContain('security.txt of its own')->assertSuccessful();
        $this->assertFileDoesNotExist("{$this->dir}/sent");
    }

    /** With real git: the file is no change to the code, and a deploy that brings the project's own gets through. */
    public function test_the_script_on_a_real_clone(): void
    {
        $sh = function (string $script): string {
            $p = new Process(['bash', '-c', $script], $this->dir, ['GIT_AUTHOR_NAME' => 'x', 'GIT_AUTHOR_EMAIL' => 'x@example.com', 'GIT_COMMITTER_NAME' => 'x', 'GIT_COMMITTER_EMAIL' => 'x@example.com']);
            $p->mustRun();

            return $p->getOutput();
        };
        $sh('git init -q -b main origin && cd origin && mkdir public && touch artisan public/index.php && git add . && git commit -qm one && cd .. && git clone -q origin app');
        $app = "{$this->dir}/app";
        $server = new Server('web', '203.0.113.9', 'admin', path: $app, url: 'https://example.com', config: ['app' => ['user' => trim($sh('id -un'))]]);
        $file = "{$app}/public/.well-known/security.txt";

        foreach ([1000000000, 1100000000] as $now) {
            $said = $sh(SecurityTxt::script($server, SecurityTxt::text($server, 'mailto:you@example.com', $now)));
            $this->assertSame($now === 1000000000 ? "made=yes\n" : "was=mailto:you@example.com\nmade=yes\n", $said);
            $this->assertSame(SecurityTxt::text($server, 'mailto:you@example.com', $now), file_get_contents($file));
        }
        $this->assertSame('0644', substr(sprintf('%o', fileperms($file)), -4), 'the web server can read it');
        $this->assertSame('', $sh('cd app && git status --porcelain'));
        $this->assertSame(1, substr_count((string) file_get_contents("{$app}/.git/info/exclude"), 'security.txt'), 'said once');

        // The project adds its own: the next deploy puts that in its place, and it stays.
        $commit = trim($sh('cd origin && mkdir public/.well-known && echo "Contact: https://example.org" > public/.well-known/security.txt && git add . && git commit -qm two && git rev-parse HEAD'));
        $sh(DeployScripts::update($app, 'main', $commit));
        $this->assertStringContainsString('made=own', $sh(SecurityTxt::script($server, SecurityTxt::text($server, 'mailto:you@example.com', 1))));
        $this->assertSame("Contact: https://example.org\n", file_get_contents($file));
    }

    public function test_a_deploy_renews_it_or_says_why_not(): void
    {
        $this->ssh('echo made=yes');
        $deploy = function (Server $server): string {
            $command = $this->app->make(DeployCommand::class);
            $command->setLaravel($this->app);
            $out = new BufferedOutput;
            $command->setOutput(new OutputStyle(new ArrayInput([]), $out));
            (new \ReflectionMethod($command, 'renewSecurityTxt'))->invoke($command, $this->app->make(Ssh::class), $server);

            return $out->fetch();
        };
        $this->assertSame('', $deploy($this->web()), 'no contact, not a word: health says it');

        $server = $this->web(['security_contact' => '/contact']);
        $out = $deploy($server);
        $this->assertStringContainsString('! security.txt was not renewed: its contact page answers 404: https://example.com/contact', $out);
        $this->assertStringContainsString('composer server security-txt --server=web --contact=/PAGE', $out);
        $this->assertFileDoesNotExist("{$this->dir}/sent");

        $this->web['https://example.com/contact'] = Http::response('<form>');
        $this->assertStringContainsString('✓ security.txt renewed, contact: https://example.com/contact', $deploy($server));
        $this->assertStringContainsString('Contact: https://example.com/contact', $this->sent());
    }
}
