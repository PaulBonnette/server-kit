<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\ContactTest;
use PaulBonnette\ServerKit\Health\Checks\SecurityTxtFile;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\SecurityTxt;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Throwable;

/**
 * Give a site a security.txt: where people can report a security problem. The contact is kept in .env
 * (SERVER_KIT_n_SECURITY_CONTACT), and must be a page that works before anything is changed.
 */
class SecurityTxtCommand extends Command
{
    use FirstServer;
    use PicksFromLists;
    use RemoteSteps;
    use Targets;

    /** After the line break: a note under the question. */
    public const QUESTION = "security-txt needs to know where visitors can report a security issue\n(your answer goes on the live server right away)";

    public const ARRIVED = 'Did it arrive? (y/n, Enter: not yet)';

    protected $signature = 'server:security-txt
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--contact= : Where people report a security problem: a page of the site (/contact), a full address, or an email address}
        {--test : Test the contact: send it a message yourself, and say whether it arrived}
        {--yes : Don\'t ask: use the contact in .env}';

    protected $description = 'Make the site\'s security.txt: where people can report a security problem';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null || $this->unsupported($server, 'security-txt')) {
            return self::FAILURE;
        }
        if (! SecurityTxt::appliesTo($server)) {
            $this->components->error(match (true) {
                $server->app !== 'laravel' => "{$server->name} is a {$server->type} server: a security.txt is for a Laravel site.",
                $server->url === null => "{$server->name} has no domain, so there is no site to put it on. Give it one: composer server edit {$server->name} --url=example.com",
                (string) $server->setting('app.basic_auth', '') !== '' => "{$server->name} is behind a password (SERVER_KIT_n_BASIC_AUTH), so nobody outside could read it.",
                default => "{$server->name} is served without https, and a security.txt must be read over https.",
            });

            return self::FAILURE;
        }
        if ($this->option('test')) {
            return $this->test($server, $ssh);
        }
        if ($this->hasItsOwn($server)) {
            return $this->ownFile($server);
        }

        $env = trim((string) $server->setting('security_contact', ''));
        $value = trim((string) ($this->option('contact') ?? $env));
        if ($this->option('contact') === null && $this->asks()) {   // also when there is one: it may have to change
            [$value, $problem] = $this->askContact($server, $env);
        } elseif ($value === '') {
            $this->components->error("Nothing was made: it needs to say where people can report a problem. Name your contact form: composer server security-txt --server={$server->name} --contact=/contact");

            return self::FAILURE;
        } else {
            $problem = self::contactProblem($value, $server);
        }
        if ($problem !== null) {
            $this->components->error("Nothing was changed: {$problem}. Name a page that works: composer server security-txt --server={$server->name} --contact=/PAGE");

            return self::FAILURE;
        }
        $contact = SecurityTxt::full($value, $server);
        if (SecurityTxt::isEmail($contact) && $value !== $env && $this->asks()
            && ! $this->yesNo('Everyone can read this address there, also who sends spam. Use it?', false)) {
            $this->line('  Nothing was changed.');

            return self::FAILURE;
        }

        if ($value === $env) {
            $this->changed('This computer', 'nothing to change in .env');
        } elseif (! $this->save($server, $value, $env === '' ? 'added to' : 'changed in')) {
            return self::FAILURE;
        }
        $server = $server->withConfig(['security_contact' => $value] + $server->config);
        $out = $this->remote($ssh, $server, SecurityTxt::script($server, SecurityTxt::text($server, $contact, time())));
        if ($out === null) {
            return self::FAILURE;
        }
        $said = self::pairs($out);
        if (($said['made'] ?? '') === 'own') {
            return $this->ownFile($server);
        }

        // As people outside see it.
        $result = (new SecurityTxtFile)->evaluate($server, null);
        if ($result->status !== Status::Ok) {
            $this->components->error('It is on the server, but '.SecurityTxt::url($server)." isn't right yet: {$result->message}. Look again: composer server health --server={$server->name} --check=security-txt");

            return self::FAILURE;
        }
        $this->changed('Live server', 'security.txt '.match ($said['was'] ?? null) {
            null => 'added',
            $contact => 'renewed',
            default => 'changed',
        }.': '.SecurityTxt::url($server));
        $this->line(str_repeat(' ', 20)."{$result->message}  <fg=gray>(every deploy renews it)</>");

        return self::SUCCESS;
    }

    /** Only a person can send the message (a form may ask for proof of that) and see it arrive. */
    private function test(Server $server, Ssh $ssh): int
    {
        $command = "composer server security-txt --server={$server->name}";
        if ($this->option('contact') !== null) {
            $this->components->error("Nothing was done: --contact changes the contact and --test tests the one there is. First: {$command} --contact=".$this->option('contact')."  Then: {$command} --test");

            return self::FAILURE;
        }
        if (! $this->asks()) {
            $this->components->error("Nothing was saved: only you can see whether the message arrived, so this has to ask. Run it yourself: {$command} --test");

            return self::FAILURE;
        }
        $out = $this->remote($ssh, $server, ContactTest::PRELUDE.ContactTest::read($server));
        if ($out === null) {
            return self::FAILURE;
        }
        $contact = (string) (self::pairs($out)['contact'] ?? '');
        if ($contact === '' || SecurityTxt::problem($contact) !== null) {
            $this->components->error($contact === '' ? "There is no contact to test yet: the site has no security.txt. Make it: {$command}"
                : "The contact in security.txt can't be tested: ".SecurityTxt::problem($contact).". Change it: {$command}");

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('  Send a test message: '.SecurityTxt::shown($contact));
        $arrived = null;
        for ($try = 0; $try < 3 && $arrived === null; $try++) {
            $answer = strtolower(trim((string) $this->ask(self::ARRIVED)));
            if ($answer === '') {
                $this->line("  Nothing was saved. When it has arrived: {$command} --test");

                return self::SUCCESS;
            }
            $arrived = ['y' => true, 'yes' => true, 'n' => false, 'no' => false][$answer] ?? null;
            if ($arrived === null) {
                $this->line('  <fg=red>✗</> Type y or n, or press Enter to answer later.');
            }
        }
        if ($arrived === null) {
            $this->line("  Nothing was saved. Try again: {$command} --test");

            return self::FAILURE;
        }
        if ($this->remote($ssh, $server, ContactTest::save($server, $contact, $arrived)) === null) {
            return self::FAILURE;
        }
        if (! $arrived) {
            $this->line('  <fg=red>✗</> Saved: it did not arrive. Look in your spam folder, then at the mail settings (MAIL_) in the .env on the server.');
            $this->line("  Test it again: {$command} --test");

            return self::FAILURE;
        }
        $days = ContactTest::days($server);
        $this->line('  <fg=green>✓</> Saved: it arrived. health asks for the next test '.($days === 1 ? 'after a day.' : "after {$days} days."));

        return self::SUCCESS;
    }

    /** What was changed where: the file is on the live server at once, without a deploy. */
    private function changed(string $where, string $what): void
    {
        $this->line('  <fg=green>✓</> '.str_pad($where, 16).$what);
    }

    private function asks(): bool
    {
        return ! $this->option('yes') && $this->input->isInteractive();
    }

    private static function contactProblem(string $value, Server $server): ?string
    {
        $contact = SecurityTxt::full($value, $server);

        return SecurityTxt::problem($contact) ?? (SecurityTxt::isEmail($contact) ? null : SecurityTxt::pageProblem($contact, $server));
    }

    /** @return array{0: string, 1: ?string} the answer, and what is wrong with it after three tries */
    private function askContact(Server $server, string $current): array
    {
        // Enter takes the one in .env, else the usual address when that is there. Not when it asks again: what Enter would do isn't on screen then.
        $default = match (true) {
            $current !== '' => $current,
            self::contactProblem('/contact', $server) === null => '/contact',
            default => null,
        };
        $problem = null;
        if ($this->output instanceof MarkedOutputStyle) {
            $this->output->tight = true;   // the question, the answer and what is wrong with it, right under each other
        }
        for ($try = 0; $try < 3; $try++) {
            $value = trim((string) $this->ask($try === 0 ? self::QUESTION : '', $try === 0 ? $default : null));
            $problem = $value === '' ? 'it needs a contact: a page of the site (/contact), a full address (https://…) or an email address' : self::contactProblem($value, $server);
            if ($problem === null) {
                return [$value, null];
            }
            $this->line("  <fg=red>✗</> {$problem}");
        }

        return ['', $problem];
    }

    private function hasItsOwn(Server $server): bool
    {
        try {
            $file = Http::timeout(8)->get(SecurityTxt::url($server));
        } catch (Throwable) {
            return false;   // the server says it too, before anything is written
        }

        return $file->successful() && (SecurityTxt::parse($file->body())['own'] ?? false);
    }

    private function ownFile(Server $server): int
    {
        $this->line('  <fg=green>✓</> The project has a security.txt of its own: it was left as it is.');
        $this->line("  Check it: composer server health --server={$server->name} --check=security-txt");

        return self::SUCCESS;
    }

    private function save(Server $server, string $value, string $how): bool
    {
        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? EnvFile::setServerValue((string) file_get_contents($env), $server->name, 'SECURITY_CONTACT', $value) : null;
        if ($content === null || @file_put_contents($env, $content) === false) {
            $this->components->error("Couldn't write .env, so nothing was made. Check that {$server->name} is in it and that you may write it: ls -l {$env}");

            return false;
        }
        $n = EnvFile::serverIndex($content, $server->name);
        $this->changed('This computer', "SERVER_KIT_{$n}_SECURITY_CONTACT={$value} {$how} .env");

        return true;
    }
}
