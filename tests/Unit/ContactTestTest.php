<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Console\SecurityTxtCommand;
use PaulBonnette\ServerKit\ContactTest;
use PaulBonnette\ServerKit\Health\Checks\ContactTested;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Does a message to the contact in security.txt arrive: the question, what is saved on the server, and what health says. */
class ContactTestTest extends TestCase
{
    private const FORM = 'https://example.com/contact';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/sk-contact-'.bin2hex(random_bytes(4));
        mkdir("{$this->dir}/app/public/.well-known", 0755, true);
        mkdir("{$this->dir}/state");
        // Runs what it is sent, on this pretended server: /var/lib/server-kit is a folder of the test.
        file_put_contents("{$this->dir}/ssh", "#!/bin/bash\nsed 's#/var/lib/server-kit#{$this->dir}/state#g; s#sudo -n ##g' > {$this->dir}/script\nbash {$this->dir}/script\n");
        chmod("{$this->dir}/ssh", 0755);
        $this->app->bind(Ssh::class, fn () => new Ssh([], "{$this->dir}/ssh"));
        $this->contact(self::FORM);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    private function contact(string $contact): void
    {
        file_put_contents("{$this->dir}/app/public/.well-known/security.txt", "# x\r\nContact: {$contact}\r\nContact: mailto:second@example.com\r\n");
    }

    /** @param  array<string, mixed>  $entry */
    private function web(array $entry = []): Server
    {
        config(['server-kit.servers' => ['web' => $entry + ['host' => '203.0.113.9', 'user' => 'admin', 'url' => 'https://example.com', 'source' => 'git@github.com:you/shop.git', 'path' => "{$this->dir}/app"]]]);

        return $this->app->make(ServerRepository::class)->all()['web'];
    }

    /** What health says after reading the pretended server. */
    private function check(?Server $server = null): Result
    {
        $server ??= $this->web();
        $process = $this->app->make(Ssh::class)->script($server, ContactTest::PRELUDE.(new ContactTested)->command($server), 20);
        $process->mustRun();

        return (new ContactTested)->evaluate($server, new Output($process->getOutput()));
    }

    private function stamp(): string
    {
        return "{$this->dir}/state/contact-test-example.com";
    }

    private function daysAgo(int $days): void
    {
        file_put_contents($this->stamp(), 'ts='.(time() - $days * 86400 - 60)."\nresult=ok\ntested=".self::FORM."\n");
    }

    public function test_the_answer_is_saved_on_the_server_and_health_reads_it(): void
    {
        $this->web();
        $result = $this->check();
        $this->assertSame([Status::Warn, 'never tested: does a message arrive?'], [$result->status, $result->message]);
        $this->assertSame('Run: composer server security-txt --server=web --test', (new ContactTested)->advice($this->web()));

        $this->artisan('server:security-txt', ['--server' => 'web', '--test' => true])
            ->expectsOutputToContain('Send a test message: '.self::FORM)
            ->expectsQuestion(SecurityTxtCommand::ARRIVED, 'what')
            ->expectsOutputToContain('Type y or n')
            ->expectsQuestion(SecurityTxtCommand::ARRIVED, 'Y')
            ->expectsOutputToContain('it arrived. health asks for the next test after 30 days.')
            ->assertSuccessful()->run();
        $result = $this->check();
        $this->assertSame([Status::Ok, 'a message arrived less than a day ago'], [$result->status, $result->message]);

        $this->artisan('server:security-txt', ['--server' => 'web', '--test' => true])
            ->expectsQuestion(SecurityTxtCommand::ARRIVED, 'n')
            ->expectsOutputToContain('it did not arrive')
            ->assertFailed()->run();
        $result = $this->check();
        $this->assertSame(Status::Fail, $result->status);
        $this->assertStringContainsString('the last test message did not arrive (', $result->message);
        $this->assertStringContainsString('--test', (string) $result->hint);
    }

    public function test_nothing_is_saved_without_an_answer(): void
    {
        $this->web();
        $this->artisan('server:security-txt', ['--server' => 'web', '--test' => true])
            ->expectsQuestion(SecurityTxtCommand::ARRIVED, '')
            ->expectsOutputToContain('Nothing was saved')->assertSuccessful()->run();
        foreach (['--yes', '--no-interaction'] as $silent) {
            $this->artisan('server:security-txt', ['--server' => 'web', '--test' => true, $silent => true])
                ->expectsOutputToContain('only you can see whether the message arrived')->assertFailed()->run();
        }
        $this->artisan('server:security-txt', ['--server' => 'web', '--test' => true, '--contact' => '/new'])
            ->expectsOutputToContain('--contact changes the contact')->assertFailed()->run();
        unlink("{$this->dir}/app/public/.well-known/security.txt");
        $this->artisan('server:security-txt', ['--server' => 'web', '--test' => true])
            ->expectsOutputToContain('There is no contact to test yet')->assertFailed()->run();
        $this->assertFileDoesNotExist($this->stamp());
        $this->assertSame(Status::Skip, $this->check()->status, 'security-txt says what to do about that');
    }

    public function test_a_month_and_another_contact(): void
    {
        foreach ([1 => 'a message arrived 1 day ago', 30 => 'a message arrived 30 days ago', 31 => 'last tested 31 days ago'] as $days => $message) {
            $this->daysAgo($days);
            $result = $this->check();
            $this->assertSame([$days > 30 ? Status::Warn : Status::Ok, $message], [$result->status, $result->message]);
        }
        $this->assertSame(Status::Ok, $this->check($this->web()->withConfig(['contact_test_days' => 60] + $this->web()->config))->status);
        $this->assertSame(30, ContactTest::days($this->web()->withConfig(['contact_test_days' => 0] + $this->web()->config)), 'never off');

        $this->daysAgo(2);
        $this->contact('mailto:me@example.com');
        $result = $this->check();
        $this->assertSame([Status::Warn, 'not tested since the contact changed to me@example.com'], [$result->status, $result->message]);
    }

    public function test_deploys_with_releases_have_their_file_in_current(): void
    {
        mkdir("{$this->dir}/app/current/public/.well-known", 0755, true);
        rename("{$this->dir}/app/public/.well-known/security.txt", "{$this->dir}/app/current/public/.well-known/security.txt");
        $this->assertSame('never tested: does a message arrive?', $this->check()->message);
    }
}
