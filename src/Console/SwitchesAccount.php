<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\LocalTime;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\Account;
use PaulBonnette\ServerKit\Setup\UserSetup;
use PaulBonnette\ServerKit\Ssh\Ssh;

/** `user --disable=NAME` and `--enable=NAME`: says what the account is and does, checks your own way in, asks, and then changes it. */
trait SwitchesAccount
{
    /** What is wrong with how --disable or --enable was typed, or null. Without a name it must not go on to set up the admin user. */
    private function wrongSwitch(): ?string
    {
        $used = array_values(array_filter(['disable', 'enable'], fn (string $option) => $this->input->hasParameterOption("--{$option}", true)));
        if ($used === []) {
            return null;
        }
        $others = array_filter(['name', 'key', 'no-lockdown'], fn (string $option) => (bool) $this->option($option));

        return match (true) {
            count($used) === 2 => "--disable and --enable don't go together: one account at a time.",
            (string) $this->option($used[0]) === '' => "--{$used[0]} needs the name of an account: --{$used[0]}=ubuntu. See who can log in: composer server health --check=accounts",
            $others !== [] => "--{$used[0]} doesn't go together with --".reset($others).'.',
            default => null,
        };
    }

    private function switchAccount(Server $server, string $name, bool $disable): int
    {
        $out = $this->remote($this->master, $server, Account::read($name, $server->path));
        if ($out === null) {
            return self::FAILURE;
        }
        $account = self::pairs($out);
        if (($refusal = Account::refusal($server, $name, $account, $disable)) !== null) {
            $this->components->error("{$refusal} Nothing was changed.");

            return self::FAILURE;
        }
        if (($account['off'] === 'yes') === $disable) {
            $this->line("  <fg=green>✓</> {$name} is already ".($disable ? 'off' : 'on').'. Nothing to do.');

            return self::SUCCESS;
        }

        $this->newLine();
        foreach (self::describe($server, $name, $account, $disable) as $line) {
            $this->line($line);
        }
        $this->newLine();

        // Your own way in must work without it: a brand-new login, not the open connection.
        if ($disable && ! $this->wayIn($server)) {
            $this->components->error("A new login as {$server->user} didn't work (or sudo didn't), so {$name} may be your only way in. Nothing was changed.");

            return self::FAILURE;
        }
        $disable && $this->line("  <fg=green>✓</> {$server->user} can log in and become root without it");

        if (! $this->option('yes')) {
            if (! $this->input->isInteractive()) {
                $this->components->error('Nothing was changed: this needs your yes. Run it in a terminal, or add --yes.');

                return self::FAILURE;
            }
            $disable && $this->line("  Nothing is deleted. To undo: composer server user --server={$server->name} --enable={$name}");
            if (! $this->confirm(($disable ? 'Turn off' : 'Turn on')." {$name}?", false)) {
                $this->line('Nothing was changed.');

                return self::FAILURE;
            }
        }

        if ($this->remote($this->master, $server, $disable ? Account::disable($name) : Account::enable($name)) === null) {
            return self::FAILURE;
        }
        if ($disable && ! $this->wayIn($server)) {
            $this->components->error("After the change a new login as {$server->user} failed. Turning {$name} on again.");
            $this->remote($this->master, $server, Account::enable($name));

            return self::FAILURE;
        }
        $disable && $this->line("  <fg=green>✓</> {$server->user} can still log in and become root");

        return self::SUCCESS;
    }

    private function wayIn(Server $server): bool
    {
        $fresh = $this->laravel->make(Ssh::class)->withOptions(['ControlMaster' => 'no', 'ControlPath' => 'none']);

        return (self::pairs((string) $this->remote($fresh, $server, UserSetup::verify(), quiet: true))['sudo'] ?? '') === 'ok';
    }

    /**
     * @param  array<string, string>  $account  what Account::read() says
     * @return list<string>
     */
    private static function describe(Server $server, string $name, array $account, bool $disable): array
    {
        $day = fn (string $key) => (int) ($account[$key] ?? 0) > 0 ? LocalTime::date('M j, Y', (int) $account[$key]) : null;
        $keys = (int) ($account['keys'] ?? 0);
        $with = array_filter([$keys > 0 ? $keys.' SSH key'.($keys === 1 ? '' : 's') : null, ($account['password'] ?? '') === 'yes' ? 'a password' : null]);
        $root = ($account['sudo'] ?? '') === 'yes' ? ' and become root' : '';
        $lines = ["<options=bold>{$name}</> on {$server->name} ".match (true) {
            $with === [] => 'has no SSH key and no password.',
            $disable => 'can log in with '.implode(' and ', $with)."{$root}.",
            default => 'is off. Turned on, it can log in with '.implode(' and ', $with)."{$root}.",
        }];
        $made = $day('made');
        $last = $day('last');
        $since = $day('since');
        $facts = array_filter([
            $made === null ? null : "Made on {$made}.",
            $last !== null ? "Last SSH login: {$last}." : ($since === null ? null : "No SSH login in the server's log, which starts on {$since}."),
        ]);
        $facts === [] || $lines[] = implode(' ', $facts);
        if (! $disable) {
            return $lines;
        }
        $runs = trim($account['runs'] ?? '');
        $cron = (int) ($account['cron'] ?? 0);
        $lines[] = $runs === '' ? 'It runs no programs now.' : '<fg=yellow>!</> It runs now: '.str_replace(' ', ', ', $runs).'. They keep running; check that nothing needs this login.';
        $cron === 0 || $lines[] = "<fg=yellow>!</> It has {$cron} cron job".($cron === 1 ? '' : 's').', which will stop. See: composer server run --server='.$server->name." -- sudo crontab -l -u {$name}";

        return $lines;
    }
}
