<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use PaulBonnette\ServerKit\ContactTest;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\SecurityTxt;
use PaulBonnette\ServerKit\Servers\Server;

/**
 * Someone sent a test message to the contact in security.txt within the last 30 days (SERVER_KIT_CONTACT_TEST_DAYS in
 * .env), and it arrived. A page that opens doesn't prove that: the mail behind it can be broken.
 */
class ContactTested extends Check
{
    public function name(): string
    {
        return 'contact-test';
    }

    public function category(): string
    {
        return 'security';
    }

    public function group(): string
    {
        return 'website';
    }

    public function applies(Server $server): bool
    {
        return SecurityTxt::appliesTo($server);
    }

    public function advice(Server $server): ?string
    {
        return "Run: composer server security-txt --server={$server->name} --test";
    }

    public function command(Server $server): ?string
    {
        return ContactTest::read($server);
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($output->needsSudo()) {
            return Result::skip('no admin login yet');
        }
        $p = $output->pairs();
        $contact = (string) ($p['contact'] ?? '');
        if ($contact === '') {
            return Result::skip('no security.txt with a contact yet');   // the check security-txt says what to do
        }
        if (! isset($p['ts'])) {
            return Result::warn('never tested: does a message arrive?');
        }
        if (($p['tested'] ?? '') !== $contact) {
            return Result::warn('not tested since the contact changed to '.SecurityTxt::shown($contact));
        }
        if (($p['result'] ?? '') !== 'ok') {
            return Result::fail('the last test message did not arrive ('.LocalTime::date('M j, Y', (int) $p['ts']).')')
                ->withHint($this->advice($server).'  (once the mail works again)');
        }
        $days = max(0, intdiv((int) ($p['now'] ?? time()) - (int) $p['ts'], 86400));
        $ago = match ($days) {
            0 => 'today',
            1 => '1 day ago',
            default => "{$days} days ago",
        };

        return $days > ContactTest::days($server)
            ? Result::warn("last tested {$ago}")
            : Result::ok('a message arrived '.($days === 0 ? 'less than a day ago' : $ago));
    }
}
