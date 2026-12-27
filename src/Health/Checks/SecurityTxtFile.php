<?php

namespace PaulBonnette\ServerKit\Health\Checks;

use Illuminate\Support\Facades\Http;
use PaulBonnette\ServerKit\Health\Check;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\SecurityTxt;
use PaulBonnette\ServerKit\Servers\Server;
use Throwable;

/**
 * Someone who finds a security problem can see how to report it: the site has a /.well-known/security.txt that hasn't
 * ended, and the page it names is there. Asked from outside, as they would. A missing one is only a warning (good
 * practice, not a hole); one that sends people to a page that doesn't work is a failure, because reports get lost.
 */
class SecurityTxtFile extends Check
{
    public function name(): string
    {
        return 'security-txt';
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
        return "Run: composer server security-txt --server={$server->name}  (makes it again)";
    }

    public function command(Server $server): ?string
    {
        return null;
    }

    public function evaluate(Server $server, ?Output $output): Result
    {
        if ($server->url === null) {
            return Result::skip('no domain set');
        }
        $command = "composer server security-txt --server={$server->name}";
        $wanted = SecurityTxt::contact($server);
        try {
            $file = Http::timeout(8)->get(SecurityTxt::url($server));
        } catch (Throwable $e) {
            return Result::warn(SecurityTxt::url($server).' did not answer: '.strtok($e->getMessage(), "\n"))
                ->withHint("Run: composer server health --server={$server->name} --check=http  (does the site itself answer?)");
        }
        $says = $file->successful() ? SecurityTxt::parse($file->body()) : null;
        if ($says === null) {
            return Result::warn($file->successful() || $file->status() === 404
                ? 'missing: nobody can see how to report a security problem'.($wanted === null ? '' : ' (.env says '.SecurityTxt::shown($wanted).')')
                : SecurityTxt::url($server).' answers '.$file->status())
                ->withHint("Run: {$command}  (".($wanted === null ? 'asks where your contact form is, then makes it' : 'makes it').')');
        }

        $file = 'public'.SecurityTxt::PATH;
        $fix = fn (string $what) => $says['own'] ? "Change {$file} in the project ({$what}), then: composer server deploy {$server->name}" : "Run: {$command}  (makes it again)";
        $results = [];
        if ($says['contacts'] === []) {
            $results[] = Result::fail('it has no Contact line, so nobody can see how to report a problem')->withHint($fix('Contact: https://…'));
        }
        foreach (array_slice(array_unique($says['contacts']), 0, 5) as $contact) {
            $problem = SecurityTxt::problem($contact) ?? (SecurityTxt::isEmail($contact) ? null : SecurityTxt::pageProblem($contact, $server));
            if ($problem !== null) {
                $results[] = Result::fail($problem)
                    ->withHint($says['own'] ? $fix('name a page that works') : "Run: {$command} --contact=/PAGE  (names the right page)");
            }
        }
        if (! $says['own'] && $wanted !== null && $says['contacts'] !== [] && ! in_array($wanted, $says['contacts'], true)) {
            $results[] = Result::warn('reports go to '.SecurityTxt::shown($says['contacts'][0]).', and .env says '.SecurityTxt::shown($wanted))->withHint("Run: {$command}  (puts what .env says in it)");
        }
        $until = $says['expires'];
        $days = $until === null ? null : (int) floor(($until - time()) / 86400);
        if ($until === null) {
            $results[] = Result::fail('it has no Expires line with a date, which the standard asks for')->withHint($fix('Expires: a date less than a year away'));
        } elseif ($until <= time()) {
            $results[] = Result::fail('it ended on '.LocalTime::date('M j, Y', $until).': who reads it may not trust it any more')->withHint($fix('a new Expires date'));
        } elseif ($days < SecurityTxt::WARN_DAYS) {
            $results[] = Result::warn("it ends in {$days} ".($days === 1 ? 'day' : 'days').', on '.LocalTime::date('M j, Y', $until))->withHint($fix('a new Expires date'));
        }
        // Where reports go is on the line every time, also when something is wrong with the file.
        $contact = $says['contacts'][0] ?? '';
        $goes = 'reports go to '.SecurityTxt::shown($contact);
        $result = Result::worst($results, $goes.(SecurityTxt::isEmail($contact) ? ' (not tested)' : '').', valid until '.LocalTime::date('M j, Y', (int) $until));

        return $result->status === Status::Ok || $contact === '' || str_contains($result->message, SecurityTxt::shown($contact))
            ? $result : new Result($result->status, "{$goes}; {$result->message}", $result->details, $result->hint);
    }
}
