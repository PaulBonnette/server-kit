<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Health\Checks\Access as AccessCheck;
use PaulBonnette\ServerKit\Health\HintLine;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Setup\Account;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Setup\SupportedOs;
use PaulBonnette\ServerKit\Setup\UserSetup;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Process\Process;

/**
 * Give a server a non-root user with passwordless sudo and your SSH key,
 * then make SSH key-only with no root login.
 *
 * Safety: one SSH connection is opened first and kept open (ControlMaster).
 * Every change runs through it, so even after root login is turned off it
 * can still undo the change. SSH is only locked down after a brand-new login
 * as the new user, including sudo, has worked. Then you are asked to log in
 * yourself from another terminal; if you say no, or don't answer within five
 * minutes, the SSH change is undone.
 */
class UserCommand extends Command
{
    use FirstServer;
    use Remembers;
    use RemoteSteps;
    use SwitchesAccount;
    use Targets;

    protected $signature = 'server:user
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--name= : User to create or fix (default: security.user, normally "admin")}
        {--key= : Also install this public key file for the user}
        {--disable= : Turn off another login, such as ubuntu: nobody can log in as it, nothing is deleted}
        {--enable= : Turn a login on again}
        {--no-lockdown : Only set up the user; leave SSH settings alone}
        {--wait=300 : Seconds to wait for you to confirm your own login before undoing the SSH change}
        {--yes : Don\'t ask before each step}
        {--agreed : (used by setup) The plan was shown and agreed to: start}';

    protected $description = 'Set up a non-root user with sudo and your SSH key, then turn off password and root login; or turn another login off';

    private Ssh $master;

    /** A kept-open connection as the admin user, opened before the old login is locked out: it keeps working after the SSH change. */
    private Ssh $adminMaster;

    private string $controlPath;

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        if (! $this->option('agreed')) {
            Warning::show($this);   // setup showed it
        }

        if (($problem = $this->wrongSwitch()) !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }
        $switch = (string) ($this->option('disable') ?: $this->option('enable'));
        $switch === '' || Account::validateName($switch);

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null) {
            return self::FAILURE;
        }
        $this->controlPath = sys_get_temp_dir().'/server-kit-'.substr(sha1($server->destination().getmypid()), 0, 12);
        $this->master = $ssh->withOptions([
            'ControlMaster' => 'auto',
            'ControlPath' => $this->controlPath,
            'ControlPersist' => '900',
        ]);
        if ($switch !== '') {
            try {
                return $this->switchAccount($server, $switch, $this->option('disable') !== null);
            } finally {
                self::close($this->master, $server);
            }
        }
        $name = UserSetup::validateName((string) ($this->option('name') ?: $server->setting('security.user', 'admin')));
        if ($server->app === 'laravel' && $name === Provision::appUser($server)) {
            $this->components->error("{$name} is the app user (app.user): it runs the app and must not have sudo. Pick another name for the admin user (security.user).");

            return self::FAILURE;
        }
        $key = $this->readKey();

        $this->adminMaster = $ssh->withOptions([
            'ControlMaster' => 'auto',
            'ControlPath' => sys_get_temp_dir().'/server-kit-admin-'.substr(sha1($server->destination().getmypid()), 0, 12),
            'ControlPersist' => '900',
        ]);
        $fresh = $ssh->withOptions(['ControlMaster' => 'no', 'ControlPath' => 'none']);

        if (! $this->input->isInteractive() && ! $this->option('yes')) {
            $this->components->error('This changes the server: run it in a terminal, or pass --yes to skip the questions.');

            return self::FAILURE;
        }

        try {
            return $this->setUp($server, $name, $key, $fresh);
        } finally {
            self::close($this->master, $server);
            self::close($this->adminMaster, $server->withUser($name));
        }
    }

    /** Close a kept-open connection. */
    private static function close(Ssh $master, Server $server): void
    {
        $close = $master->command($server);
        array_splice($close, -1, 0, ['-O', 'exit']);
        (new Process($close))->run();
    }

    private function plan(string $user, string $name, ?string $key, bool $retire = false): void
    {
        $this->newLine();
        $this->line("Logged in as <options=bold>{$user}</>. This will:");
        $this->line("  1. create user <options=bold>{$name}</> (no password, key login only), or fix it if it exists");
        $this->line("  2. give {$name} passwordless sudo (/etc/sudoers.d/90-server-kit-{$name}, checked with visudo)");
        $this->line('  3. install the SSH key(s) you log in with now'.($key ? ' plus '.$this->option('key') : '')." for {$name}");
        $this->line("  4. test a brand-new login as {$name}, including sudo");
        if (! $this->option('no-lockdown')) {
            $this->line('  5. only if that works: SSH becomes key-only and root can no longer log in');
            $this->line('     ('.UserSetup::SSHD_FILE.', checked with sshd -t; undone automatically if the next login fails)');
            if ($retire) {
                $this->line("  6. {$user} is the Raspberry Pi's first login: its password is locked, its sudo is taken away and SSH refuses it");
                $this->line("     (the account stays, so a program can still run as {$user})");
            }
        }
        $this->newLine();
    }

    private function setUp(Server $server, string $name, ?string $key, Ssh $fresh): int
    {
        // 1. Connect (this connection stays open for the whole run).
        if (! $this->option('agreed')) {
            $this->components->task("Connecting to {$server->name} as {$server->destination()}", fn () => true);
        }
        $who = $this->remote($this->master, $server, UserSetup::inspect());
        if ($who === null) {
            return self::FAILURE;
        }
        $pairs = self::pairs($who);

        if (($problem = SupportedOs::problem($pairs['os'] ?? '', $pairs['version'] ?? '', $pairs['pretty'] ?? '', $server->app === 'python' || UserSetup::isPi((string) ($pairs['model'] ?? '')), $pairs['arch'] ?? '')) !== null) {
            $this->components->error($problem.' Nothing was changed.');

            return self::FAILURE;
        }

        if (($pairs['sudo'] ?? '') === 'none') {
            $asked = $this->offerPasswordlessSudo($this->master, $server, (string) $pairs['user']);
            if ($asked === false) {
                return self::FAILURE;
            }
            $asked && $pairs['sudo'] = 'nopasswd';
        }
        if (($pairs['sudo'] ?? '') === 'none') {
            $this->components->error("{$pairs['user']} is not root and can't use sudo without a password, so it can't set anything up.");
            $this->line('  Connect as a user that can (e.g. set SERVER_KIT_n_USER=root for this run), or add a sudoers rule by hand.');

            return self::FAILURE;
        }

        // A Raspberry Pi's first login (made in Raspberry Pi Imager) is retired the way root is: it
        // must not keep a way in once the admin user works.
        $old = UserSetup::isPi((string) ($pairs['model'] ?? '')) && ! in_array($pairs['user'] ?? '', ['root', $name], true)
            ? (string) $pairs['user'] : null;

        if (! $this->option('agreed')) {
            $this->plan($pairs['user'], $name, $key, $old !== null);
            if (! $this->option('yes') && ! $this->confirm('Go ahead?', false)) {
                return self::FAILURE;
            }
        }

        // 2. Create or fix the user.
        if ($this->remote($this->master, $server, UserSetup::create($name, $key)) === null) {

            return self::FAILURE;
        }

        // 3. A brand-new login as the user, not through the open connection.
        $asUser = $server->withUser($name);
        $check = $this->remote($fresh, $asUser, UserSetup::verify(), quiet: true);
        $verified = self::pairs((string) $check);
        if ($check === null || ($verified['sudo'] ?? '') !== 'ok') {
            $this->components->error("A new login as {$name} didn't work (or sudo didn't). SSH settings were not changed.");

            return self::FAILURE;
        }
        $this->components->task("New login as {$name} works, with sudo", fn () => true);
        // The SSH changes below are made as the admin user: the old login may not have sudo (a new Pi), and this connection stays open.
        $this->remote($this->adminMaster, $asUser, UserSetup::verify(), quiet: true);

        // 4. Lock SSH down, then prove a new login still works; undo if it doesn't.
        if (! $this->option('no-lockdown')) {
            if (! $this->option('yes') && ! $this->confirm("Turn off password login (ssh_keys only) and disable '".($old ?? 'root')."' login now?", true)) {
                $this->line('SSH settings left as they were. Run again later to finish.');
                $this->offerEnvUpdate($server, $name);

                return self::SUCCESS;
            }

            if ($this->remote($this->adminMaster, $asUser, UserSetup::lockdown($old === null ? [] : [$old])) === null) {
                return self::FAILURE;
            }

            $again = self::pairs((string) $this->remote($fresh, $asUser, UserSetup::verify(), quiet: true));
            if (($again['sudo'] ?? '') !== 'ok') {
                $this->components->error("After the change a new login as {$name} failed. Putting the old SSH settings back.");
                $this->remote($this->adminMaster, $asUser, UserSetup::revert());

                return self::FAILURE;
            }
            $this->components->task("New login as {$name} still works after the change", fn () => true);

            foreach (preg_split('/\R/', trim((string) $this->remote($fresh, $asUser, UserSetup::effective(), quiet: true))) as $line) {
                $this->line("    <fg=gray>{$line}</>");
            }

            if (! $this->option('yes') && ! $this->youLoggedIn($asUser)) {
                $this->components->error('Putting the old SSH settings back, so you keep your way in.');
                $this->remote($this->adminMaster, $asUser, UserSetup::revert());
                $this->line("  Find out why your login didn't work, then run this again.");

                return self::FAILURE;
            }

            if ($old !== null && $this->remote($this->adminMaster, $asUser, UserSetup::retire($old)) === null) {
                $this->components->warn("{$old} couldn't be retired. The admin user works, so nothing is lost: run this again to finish.");
            }
        }

        $this->offerEnvUpdate($server, $name);
        $keys = new AccessCheck;
        $read = $this->remote($fresh, $asUser, (string) $keys->command($asUser), quiet: true);
        $this->newLine();
        $this->line('<fg=green>✓</> Done. Check it: '.HintLine::show("composer server health --server={$server->name}", ''));
        $this->remember($asUser, oneKey: $read !== null && $keys->evaluate($asUser, new Output($read))->status === Status::Warn);

        return self::SUCCESS;
    }

    private function readKey(): ?string
    {
        $file = $this->option('key');

        return $file ? Access::readPublicKey((string) $file) : null;
    }

    /**
     * The automatic test logged in with server-kit's own settings. Ask the
     * person to log in the way they normally do, from another terminal,
     * while this connection stays open to undo the change.
     */
    private function youLoggedIn(Server $asUser): bool
    {
        $wait = max(30, (int) $this->option('wait'));
        $this->newLine();
        $this->line('<options=bold>Now check it yourself.</> Leave this window open, open a NEW terminal and run:');
        $this->newLine();
        $this->line('    <fg=cyan>'.Access::manualLogin($asUser).'</>');
        $this->line('    <fg=cyan>sudo -n true && echo "sudo works"</>');
        $this->newLine();
        $this->line('This window still has its own connection, so it can undo the change if that fails.');
        $this->getOutput()->write("Did you get in, and does sudo work? [y/N] (undone in {$wait} s without an answer) ");

        $answer = TimedAnswer::read(STDIN, $wait);
        if ($answer === null) {
            $this->newLine();
            $this->components->warn("No answer in {$wait} seconds.");
        }

        return TimedAnswer::isYes($answer);
    }

    /** Point SERVER_KIT_n_USER in .env at the new user. */
    private function offerEnvUpdate(Server $server, string $name): void
    {
        if ($server->user === $name) {
            return;
        }

        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        $updated = EnvFile::setServerUser($content, $server->name, $name);

        if ($updated === null) {
            $this->components->warn("Set the user for {$server->name} to {$name} in your .env (SERVER_KIT_n_USER={$name}).");

            return;
        }

        if ($this->option('yes') || $this->confirm("Update .env so {$server->name} connects as {$name} from now on?", true)) {
            // Every entry for this machine, so they keep agreeing (setup refuses entries that disagree about who logs in).
            $names = [$server->name];
            foreach (app(ServerRepository::class)->all() as $other) {
                if ($other->name !== $server->name && $other->host === $server->host && $other->port === $server->port && $other->user === $server->user) {
                    $names[] = $other->name;
                }
            }
            // Each entry is in its own folder's .env (SERVER_KIT_PROJECTS), or here.
            $files = [$env => $updated];
            foreach (app(ServerRepository::class)->all() as $other) {
                if (in_array($other->name, $names, true)) {
                    $file = EnvFile::pathFor($this->laravel, $other);
                    $text = $files[$file] ?? (is_readable($file) ? (string) file_get_contents($file) : '');
                    $files[$file] = EnvFile::setServerUser($text, $other->name, $name) ?? $text;
                }
            }
            foreach ($files as $file => $text) {
                file_put_contents($file, $text);
            }
            foreach ($names as $each) {
                $this->components->task(".env: {$each} now connects as {$name}", fn () => true);
            }
        }
    }
}
