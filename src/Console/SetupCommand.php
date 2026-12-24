<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Firewall\FirewallPlan;
use PaulBonnette\ServerKit\Firewall\FirewallPolicy;
use PaulBonnette\ServerKit\Firewall\UfwStatus;
use PaulBonnette\ServerKit\Health\HealthRunner;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\Dns;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Access;
use PaulBonnette\ServerKit\Setup\LoginAlerts;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Setup\Reach;
use PaulBonnette\ServerKit\Setup\Software;
use PaulBonnette\ServerKit\Setup\SupportedOs;
use PaulBonnette\ServerKit\Setup\UserSetup;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Process\Process;

/**
 * Take a server to the standard for its type, from a fresh install.
 *
 *   1. logged in as root? first run server:user (non-root sudo user, key-only SSH)
 *   2. base: updates, automatic security updates, fail2ban, time sync, cron, ufw
 *   3. its type's app: laravel (Caddy or nginx, PHP-FPM, Composer, app folder, scheduler) or python
 *   4. firewall: exactly the configured rules; never switched on unless this
 *      connection's address is allowed SSH, and switched off again if a new
 *      login fails afterwards
 *   5. health check
 *
 * Base, app and firewall are each asked on their own, so the firewall can be
 * updated without the rest. Safe to run again: only what is missing or different changes.
 */
class SetupCommand extends Command
{
    use PicksFromLists;

    use InItsProject;
    use AsksSource;
    use FirstServer;
    use NtfyTopic;
    use InstallsKey;
    use RemoteSteps;
    use Targets;

    protected $signature = 'server:setup
        {server-name? : Shortcut for --server}
        {--server= : Server name}
        {--name= : If logged in as root: the user to create first (default: security.user)}
        {--only= : Only this part: base, app or firewall (not asked about again)}
        {--no-upgrade : Don\'t install pending updates}
        {--no-firewall : Leave the firewall alone}
        {--no-alerts : Don\'t install login alerts}
        {--no-reboot : Don\'t reboot at the end, even when updates need it}
        {--yes : Don\'t ask before each step}';

    protected $description = 'Set up a server for its type (Laravel or Python): packages, security, firewall';

    public function handle(ServerRepository $servers, Ssh $ssh, HealthRunner $runner): int
    {
        Warning::show($this);

        if (! $this->input->isInteractive() && ! $this->option('yes')) {
            $this->components->error('This changes the server: run it in a terminal, or pass --yes to skip the questions.');

            return self::FAILURE;
        }

        $only = $this->option('only');
        if ($only !== null && ! in_array($only, ['base', 'app', 'firewall'], true)) {
            $this->components->error("--only={$only} isn't a part of setup. Use --only=base, --only=app or --only=firewall.");

            return self::FAILURE;
        }

        $server = $this->oneServer($servers, 'server-name');
        if ($server === null) {
            return self::FAILURE;
        }

        if ($this->unsupported($server, 'setup')) {
            return self::FAILURE;
        }
        if (($code = $this->inItsProject($server)) !== null) {
            return $code;
        }
        if (! in_array($server->app, ['laravel', 'python', 'vault'], true)) {
            $this->components->error("Type {$server->type} has 'app' => '{$server->app}': setup knows laravel, python and vault.");

            return self::FAILURE;
        }

        // Where its code comes from is written down first: the app's folder on the server follows it.
        if ($server->app !== 'vault' && ($server = $this->ensureSource($server)) === null) {
            return self::FAILURE;
        }

        // Only root gets in: a new or rebuilt cloud server, where the admin user isn't there (yet).
        if (($server = $this->rootWhenOnlyRootGetsIn($ssh, $server)) === null) {
            return self::FAILURE;
        }

        // A server that doesn't have this computer's key yet (a Pi set up on Windows): add it first.
        if ($this->installKeyIfRefused($ssh, $server) === false) {
            return self::FAILURE;
        }

        // Who are we on the server?
        $info = $this->remote($ssh, $server, Provision::inspect());
        if ($info === null) {
            return self::FAILURE;
        }
        $info = self::pairs($info);
        $this->newLine();
        $this->line('<fg=yellow;options=bold>SERVER '.strtoupper($server->name).'</>  <fg=gray>'.$info['pretty'].', '.$server->type.', logged in as '.$info['user'].'</>');

        if (($problem = SupportedOs::problem($info['os'] ?? '', $info['version'] ?? '', $info['pretty'] ?? '', $server->app === 'python' || UserSetup::isPi((string) ($info['model'] ?? '')), $info['arch'] ?? '')) !== null) {
            $this->components->error($problem.' Nothing was changed.');

            return self::FAILURE;
        }

        // The app user runs the app and must not keep sudo: stop before changing anything.
        if ($server->app === 'laravel' && ($info['user'] ?? '') === Provision::appUser($server)) {
            $this->components->error("Logged in as {$info['user']}, the app user (app.user). It runs the app, so it must not have sudo, and setup takes that away.");
            $this->line("  First make the admin user server-kit logs in as: composer server user --server={$server->name}");
            $this->line('  Then run setup again.');

            return self::FAILURE;
        }

        $name = (string) ($this->option('name') ?: $server->setting('security.user', 'admin'));
        $piLogin = UserSetup::isPi((string) ($info['model'] ?? '')) && ! in_array($info['user'] ?? '', ['root', $name], true);

        // A new Pi finishes its first-boot setup on its first login: ask before anything depends on it.
        if ($piLogin && ! $this->ask_("Raspberry Pi: have you logged in on the Pi itself once, via keyboard and screen (to ensure installation is complete)?", true)) {
            $this->line("Do that, then run: composer server setup --server={$server->name}");

            return self::FAILURE;
        }

        if (($info['sudo'] ?? '') === 'none') {
            $asked = $this->offerPasswordlessSudo($ssh, $server, (string) $info['user']);
            if ($asked === false) {
                return self::FAILURE;
            }
            $asked && $info['sudo'] = 'nopasswd';
        }
        if (($info['sudo'] ?? '') === 'none') {
            $this->components->error("{$info['user']} can't use sudo without a password. Run: composer server user --server={$server->name} (as a user that can).");

            return self::FAILURE;
        }

        // Never set up as root, or as a Raspberry Pi's first login: an admin user is made first (after the questions) and setup continues as it.
        $makeAdmin = ($info['sudo'] ?? '') === 'root' || $piLogin;
        if ($makeAdmin) {
            $this->newLine();
            $this->line("Server-kit will create an '{$name}' login, verify it works, then lock out unnecessary '{$info['user']}' account.");
            if (! $this->ask_('Continue?', true)) {
                return self::FAILURE;
            }
        }

        // What is on the server now (read only): each question offers "leave as is" only for what is already there.
        $state = self::pairs((string) $this->remote($ssh, $server, Provision::state($server)."\n".LoginAlerts::status(), quiet: true));
        $present = fn (string $part) => ($state[$part] ?? 'no') === 'yes';

        // The first question, whatever sections are chosen below: the answer is kept in .env and deploy uses it.
        if (($only === null || $only === 'app') && ($server = $this->askReach($server)) === null) {
            return self::FAILURE;
        }

        // Each section is asked on its own: leave one as it is and still change another.
        $topic = null;
        $alertsOff = false;
        if (! $this->option('no-alerts') && $only === null) {
            $current = ($state['pam'] ?? 'no') === 'yes' ? 'anytime' : (($state['failed'] ?? 'no') === 'yes' ? 'failed' : 'off');
            $wanted = LoginAlerts::users($server) !== [] ? 'anytime' : (LoginAlerts::failedLogins($server) ? 'failed' : 'off');
            $mode = $this->pick('Authorization Notifications:', [
                'leave' => $present('base') ? 'Leave as is' : null,
                'off' => 'Disabled',
                'failed' => 'On failed root or admin log in only',
                'anytime' => 'Anytime root or admin log in (health checks will trigger)',
            ], $present('base') ? 'leave' : $wanted, $current);
            if ($mode === 'off') {
                $alertsOff = $current !== 'off';
            } elseif ($mode !== 'leave') {
                $server = $this->withAlerts($server, $mode, $name);
                if (($topic = $this->ntfyTopic($server, (bool) $this->option('yes'))) === null) {
                    $this->line('  Notifications left as they are.');
                }
            }
        }

        $base = $only === null || $only === 'base';
        if ($only === null) {
            $upgrade = $this->option('no-upgrade') ? 'no updates' : 'updates';
            $base = $this->pick('Set up the base:', [
                'leave' => $present('base') ? 'Leave as is' : null,
                'run' => ($present('base') ? 'Refresh' : 'Install').' '.$upgrade.', automatic security updates, fail2ban, time sync, cron, ufw',
            ], 'run') === 'run';
        }

        // Right after the base (its updates are what may need a reboot): 0 is no, so 0 does no harm.
        $reboot = null;
        if ($only === null && $base && ! $this->option('no-reboot') && ! $this->option('no-upgrade')) {
            $reboot = $this->pick('Can we reboot the server to apply updates?', ['no' => 'No', 'yes' => 'Yes'], 'yes') === 'yes';
        }

        $app = $only === null || $only === 'app';
        if ($only === null) {
            $app = $this->pick('Set up the application requirements:', [
                'leave' => $present('app') ? 'Leave as is' : null,
                'run' => ($present('app') ? 'Refresh ' : '').$this->appPieces($server),
            ], 'run') === 'run';
        }

        // The other web server is on this server (the type was changed, or it was the wrong one): say what happens, and ask.
        $switch = false;
        if ($app && $server->app === 'laravel' && ($web = Provision::webServer($server)) !== null) {
            $other = $web === 'caddy' ? 'nginx' : 'caddy';
            $have = self::pairs((string) $this->remote($ssh, $server, Provision::webServers(), quiet: true));
            if (($have[$other] ?? 'no') !== 'no') {
                $label = ['caddy' => 'Caddy', 'nginx' => 'nginx'];
                $this->newLine();
                $this->line("<options=bold>Web server</>: this server runs {$label[$other]} ({$have[$other]}), but its type ({$server->type}) uses {$label[$web]}.");
                $this->line("  The new config for {$label[$web]} is made and tested first, while {$label[$other]} keeps serving. Then {$label[$other]} is stopped and removed and {$label[$web]} starts: a few seconds.");
                $this->line("  {$label[$other]}'s settings (and certificates) stay on the server, so a mistake can be undone: set the type back and run setup again.");
                if (! $this->go("Replace {$label[$other]} with {$label[$web]}?")) {
                    $this->components->warn("Left as it is. To keep {$label[$other]}, run: composer server edit {$server->name} --type=".($other === 'caddy' ? 'laravel-caddy' : 'laravel-nginx'));

                    return self::FAILURE;
                }
                $switch = true;
            }
        }

        // Checked here, said at the very end: setup goes on, the certificate can be fixed later.
        $reachWarning = ($only === null || $only === 'app') ? Provision::reachProblem($server) : null;

        $firewall = ! $this->option('no-firewall') && in_array($only, [null, 'firewall'], true);
        $fwAnswers = null;
        if ($firewall && $only === null) {
            if (($unchanged = $this->firewallInSync($server, $ssh, $present('firewall'))) !== null) {
                $this->newLine();
                $this->line("<fg=green>✓</> Firewall unchanged: {$unchanged}");
                $firewall = false;
            } else {
                $firewall = $this->pick('Set up the firewall:', [
                    'leave' => $present('firewall') ? 'Leave as is' : null,
                    'run' => ($present('firewall') ? 'Update' : 'Switch on').' the rules in config',
                ], 'run') === 'run';
            }
        }
        if ($firewall && ($fwAnswers = $this->askFirewall($server, $ssh)) === null) {
            return self::FAILURE;
        }

        if (! $base && ! $app && ! $firewall && $topic === null && ! $alertsOff) {
            $this->components->warn('Nothing to do: every section was skipped.');

            return self::FAILURE;
        }

        // Everything is asked: from here it runs on its own.
        $parts = array_keys(array_filter(['base' => $base, 'app' => $app, 'firewall' => $firewall, 'notifications' => $topic !== null || $alertsOff]));
        $this->newLine();
        if (! $this->ask_('Ready to start installing?', true)) {
            $this->line('  Nothing was changed on the server. Run setup again when you are ready.');

            return self::FAILURE;
        }
        $this->newLine(2);
        $this->line('Starting now on <options=bold>'.$server->name.'</>: '.implode(', ', $parts).'.');
        $this->newLine();

        if ($makeAdmin) {
            $code = $this->call('server:user', array_filter([
                '--server' => $server->name,
                '--name' => $name,
                '--yes' => (bool) $this->option('yes'),
                '--agreed' => true,
            ]));
            if ($code !== self::SUCCESS) {
                return self::FAILURE;
            }
            $server = $server->withUser($name);
        }

        $control = sys_get_temp_dir().'/server-kit-'.substr(sha1($server->destination().getmypid()), 0, 12);
        $master = $ssh->withOptions(['ControlMaster' => 'auto', 'ControlPath' => $control, 'ControlPersist' => '3600']);
        $fresh = $ssh->withOptions(['ControlMaster' => 'no', 'ControlPath' => 'none']);

        try {
            if ($base && $this->remote($master, $server, Provision::base(! $this->option('no-upgrade'), ServerList::addresses($server->setting('firewall.sources.admin', [])))."\n".Provision::hostname($server), timeout: 3600) === null) {
                return self::FAILURE;
            }

            if ($app && ($problem = Provision::hostProblem($server, $servers->all())) !== null) {
                $this->components->error($problem);

                return self::FAILURE;
            }

            if ($app) {
                $role = match ($server->app) {
                    'laravel' => Provision::laravel($server, $switch),
                    'vault' => \PaulBonnette\ServerKit\Setup\Vault::install($server),
                    default => Provision::python($server),
                };
                if ($this->remote($master, $server, $role, timeout: 1800) === null) {
                    return self::FAILURE;
                }

                if ($server->app === 'laravel' && Provision::hasStats($server) && $this->remote($master, $server, Provision::stats(), timeout: 600) === null) {
                    return self::FAILURE;
                }
            }

            // Software recipes (SERVER_KIT_n_SOFTWARE): after PHP and the app, so their extensions are there.
            if (($recipes = Software::install($server)) !== '') {
                if (($problem = Software::problem($server)) !== null) {
                    $this->components->error($problem);

                    return self::FAILURE;
                }
                if ($this->remote($master, $server, $recipes, timeout: 3600) === null) {
                    return self::FAILURE;
                }
            }

            // Login alerts: a failed test message is said, but doesn't stop setup.
            if ($alertsOff) {
                $this->remote($master, $server, LoginAlerts::remove(), timeout: 300);
            }
            if ($topic !== null) {
                $this->remote($master, $server, LoginAlerts::install($server, $topic, alwaysTest: false), timeout: 300);
            }

            // Without the base, ufw may not be installed yet.
            if ($firewall && ! $base && $this->remote($master, $server, Provision::ufw(), timeout: 600) === null) {
                return self::FAILURE;
            }
            if ($firewall && ! $this->firewall($server, $master, $fresh, (array) $fwAnswers)) {
                return self::FAILURE;
            }
        } finally {
            $close = $master->command($server);
            array_splice($close, -1, 0, ['-O', 'exit']);
            (new Process($close))->run();
        }

        if (! $this->rebootIfNeeded($server, $fresh, $reboot)) {
            return self::FAILURE;
        }

        $code = $this->report($server, $runner);
        if ($reachWarning !== null) {
            $this->newLine();
            [$what, $fix] = array_pad(preg_split('/ (?=Run: )/', $reachWarning, 2) ?: [], 2, '');
            $this->line('  <fg=yellow>!</> '.$what);
            $fix !== '' && $this->line('    '.$fix);
        }

        return $code;
    }

    /**
     * The firewall questions, asked before anything runs: add this connection's address if the rules would lock it out,
     * show what changes, then one question each for switching it on and for removing rules that aren't in the config.
     * $server is updated when this connection's address is added to the SSH sources.
     *
     * @return array{switch: bool, remove: bool}|null null: the rules would lock this connection out (said)
     */
    private function askFirewall(Server &$server, Ssh $ssh): ?array
    {
        $policy = FirewallPolicy::fromConfig((array) $server->setting('firewall', []));
        $info = self::pairs((string) $this->remote($ssh, $server, Provision::inspect(), quiet: true));
        $client = $info['client'] ?? '';
        $port = (int) ($info['sshport'] ?? 22);

        if ($client !== '' && ! $policy->allows($client, $port) && FirewallPolicy::validAddress($client)) {
            $now = UfwStatus::reachableFrom((string) $this->remote($ssh, $server, Provision::firewallStatus(), quiet: true), $port);
            $allowed = $this->allowSshFrom($server, $client, $now);
            if ($allowed === false) {
                $this->line('  Firewall left as it is.');

                return ['switch' => false, 'remove' => false];
            }
            $server = $allowed ?? $server;
            $policy = FirewallPolicy::fromConfig((array) $server->setting('firewall', []));
        }

        if ($client === '' || ! $policy->allows($client, $port)) {
            $this->components->error(
                "This connection comes from {$client}, and the firewall rules don't let it reach SSH (port {$port}). "
                .'Switching them on would lock you out, so the firewall was left alone. '
                ."Add {$client} (or its network) to SERVER_KIT_SSH_FROM in .env, then run setup again."
            );

            return null;
        }

        $status = (string) $this->remote($ssh, $server, Provision::firewallStatus(), quiet: true);
        $add = FirewallPlan::additions($policy, $status);

        $this->line('Firewall (default incoming: '.$policy->defaultIncoming.'):'.($add->summary === [] ? ' no change' : ''));
        foreach (FirewallPlan::overview($policy, $status, $client, $port) as $line) {
            $this->line('  '.(str_starts_with($line, '✓') ? '<fg=green>✓</>'.substr($line, strlen('✓')) : $line));
        }
        $switch = true;

        $remove = false;
        $removals = FirewallPlan::removals($policy, $status);
        if ($removals->commands !== []) {
            foreach ($removals->summary as $line) {
                $this->line("  - {$line}");
            }
            $remove = $this->ask_('Remove these rules, which are not in the config?', true);
        }

        return ['switch' => $switch, 'remove' => $remove];
    }

    /**
     * Switch the firewall to the configured rules without cutting off this connection (already asked: askFirewall).
     *
     * @param  array{switch?: bool, remove?: bool}  $answers
     */
    private function firewall(Server &$server, Ssh $master, Ssh $fresh, array $answers): bool
    {
        $policy = FirewallPolicy::fromConfig((array) $server->setting('firewall', []));
        $status = (string) $this->remote($master, $server, Provision::firewallStatus(), quiet: true);
        $add = FirewallPlan::additions($policy, $status);

        if ($this->remote($master, $server, Provision::commands($add->commands, 'firewall on')) === null) {
            return false;
        }
        if (! $this->stillReachable($server, $master, $fresh)) {
            return false;
        }

        $removals = FirewallPlan::removals($policy, (string) $this->remote($master, $server, Provision::firewallStatus(), quiet: true));
        if ($removals->commands !== [] && ($answers['remove'] ?? false)) {
            foreach ($removals->summary as $line) {
                $this->line("  - {$line}");
            }
            if ($this->remote($master, $server, Provision::commands($removals->commands, 'rules not in the config removed')) === null) {
                return false;
            }
            if (! $this->stillReachable($server, $master, $fresh)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The firewall will allow SSH only from SERVER_KIT_SSH_FROM, and that list doesn't let this computer in:
     * say so, and offer what to put there (what the server allows now, if that covers this computer, or only this
     * computer). The choice is written to .env and used for this run.
     *
     * @param  list<string>  $now  who can reach SSH on the server now (UfwStatus::reachableFrom)
     * @return Server|false|null the server with the new list; false: leave the firewall alone
     */
    private function allowSshFrom(Server $server, string $client, array $now): Server|false|null
    {
        $admin = ServerList::addresses($server->setting('firewall.sources.admin', []));
        $existing = array_values(array_filter($now, fn ($range) => $range !== 'any' && FirewallPolicy::validAddress($range)));
        $covers = array_filter($existing, fn ($range) => FirewallPolicy::inRange($client, $range)) !== [];

        $this->newLine();
        $this->line('<options=bold>Who may SSH in?</> SERVER_KIT_SSH_FROM in .env '.($admin === [] ? 'is empty' : 'lists only '.implode(', ', $admin)).", and the firewall allows only what that lists. This computer is <options=bold>{$client}</>.");
        $options = ['leave' => 'Leave as is: the firewall is not changed'];
        if ($existing !== []) {
            $options['keep'] = 'Existing networks: '.implode(', ', $existing).($covers ? '' : "  <fg=yellow>! does not include this computer ({$client})</>");
        }
        if ($existing === [] || ! $covers) {
            $options['add'] = "Add {$client}".($existing !== [] ? ' to them' : ' (this computer)');
        }
        // Existing networks that leave this computer out would lock it out: adding it is the default then.
        $choice = $this->pick('Allow SSH from:', $options, $existing !== [] && $covers ? 'keep' : (isset($options['add']) ? 'add' : 'keep'));
        if ($choice === 'leave') {
            return false;
        }
        $add = $choice === 'keep' ? $existing : [...$existing, $client];
        $add = array_values(array_unique($add));

        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        // The whole list in force, then the new ones: a .env with no list of its own must not end up with only the new ones.
        $updated = $content;
        foreach ([...$admin, ...$add] as $address) {
            [$updated, $key] = EnvFile::addSshFrom($updated, $server->name, $address);
        }
        $list = implode(', ', $add);
        if ($updated === $content) {
            // nothing to write: .env already has them, so there is nothing to say either
        } elseif (@file_put_contents($env, $updated) === false) {
            $this->components->warn("Couldn't write .env: add {$key}={$list} to it yourself, or the next health check fails.");
        } else {
            $this->line($choice === 'keep'
                ? "  <fg=green>✓</> .env remembers {$list} (the server already allows it)"
                : "  <fg=green>✓</> .env: added {$list}");
        }

        $config = $server->config;
        $config['firewall']['sources']['admin'] = array_values(array_unique([...$admin, ...$add]));

        return $server->withConfig($config);
    }

    private function stillReachable(Server $server, Ssh $master, Ssh $fresh): bool
    {
        if ($this->remote($fresh, $server, 'echo step=ok', quiet: true) !== null) {
            $this->line('  <fg=green>✓</> a new SSH login still works');

            return true;
        }

        $this->components->error('A new SSH login failed after the firewall change. Switching the firewall off again.');
        $this->remote($master, $server, Provision::firewallOff());

        return false;
    }

    /** The project's alert settings for the chosen mode: failed logins always, root and the admin user on every login for "anytime". */
    private function withAlerts(Server $server, string $mode, string $admin): Server
    {
        $users = array_fill_keys(array_keys(LoginAlerts::users($server)), false);   // false turns off one the project's config has
        if ($mode === 'anytime') {
            $users['root'] = 'always';
            $users[$admin] = 'always';
        }
        $config = $server->config;
        $config['security']['login_alerts'] = $users;
        $config['security']['failed_login_alerts'] = true;

        return $server->withConfig($config);
    }

    /** What the application step installs, in a few words. */
    private function appPieces(Server $server): string
    {
        if ($server->app !== 'laravel') {
            return implode(', ', array_slice(array_map(fn ($item) => preg_replace('/ \(.*$|: .*$/', '', $item), Provision::summary($server)), 0, 4));
        }
        $web = Provision::webServer($server);

        return implode(', ', array_filter([
            $web !== null ? ucfirst($web) : null, 'PHP-FPM', 'Composer', 'app folder',
            Provision::hasStats($server) ? 'access log' : null,
        ]));
    }

    /**
     * Is the firewall on and already doing what the config says (nothing to add or remove, this computer allowed)?
     * Then what to tell the user ("SSH from 192.0.2.0/24 (includes this computer, 192.0.2.7)"), else null.
     */
    private function firewallInSync(Server $server, Ssh $ssh, bool $on): ?string
    {
        if (! $on) {
            return null;
        }
        $policy = FirewallPolicy::fromConfig((array) $server->setting('firewall', []));
        $info = self::pairs((string) $this->remote($ssh, $server, Provision::inspect(), quiet: true));
        $status = (string) $this->remote($ssh, $server, Provision::firewallStatus(), quiet: true);
        $client = $info['client'] ?? '';
        $port = (int) ($info['sshport'] ?? 22);

        if ($client === '' || ! $policy->allows($client, $port)
            || FirewallPlan::additions($policy, $status)->summary !== []
            || FirewallPlan::removals($policy, $status)->commands !== []) {
            return null;
        }
        $from = UfwStatus::reachableFrom($status, $port);

        return 'SSH from '.implode(', ', $from)." (includes this computer, {$client})";
    }

    /**
     * Updates that need a reboot (a new kernel, mostly) take effect only after one:
     * reboot now, wait for SSH to come back, and let the health check see the result.
     * Asked (Enter = yes); --yes reboots, --no-reboot leaves it to you.
     */
    private function rebootIfNeeded(Server $server, Ssh $ssh, ?bool $decided = null): bool
    {
        $check = $ssh->script($server, '[ -f /var/run/reboot-required ] && echo reboot=yes || echo reboot=no', 30);
        $check->run();
        if (! str_contains($check->getOutput(), 'reboot=yes')) {
            return true;
        }
        $this->newLine();
        if ($this->option('no-reboot') || ! ($decided ?? $this->ask_('The updates need a reboot to take effect (a new kernel). Reboot now?', true))) {
            $this->line("  <fg=yellow>!</> Reboot later: composer server run {$server->name} -- sudo reboot");

            return true;
        }

        return $this->rebootAndWait($server, $ssh);
    }

    /** A change to the server: --yes says yes; asked, Enter says no and nothing happens. */
    private function go(string $question, bool $default = false): bool
    {
        return $this->option('yes') || $this->confirm($question, $default);
    }

    /**
     * Behind a firewall Let's Encrypt can't reach the server, so its certificate has to come through the DNS provider.
     * Asked once, for a Caddy site with a domain and no DNS provider yet. Null: stop (the .env couldn't be written).
     */
    protected function askReach(Server $server): ?Server
    {
        if ($server->app !== 'laravel' || $server->url === null || Provision::isPlain($server) || Provision::dnsChallenge($server) !== null
            || Provision::webServer($server) !== 'caddy' || $this->option('yes') || ! $this->input->isInteractive()) {
            return $server;
        }
        $host = Provision::siteHost($server);
        $answer = $this->pick("How is {$host} reached?", [
            'leave' => null,
            'internet' => 'From the internet',
            'private' => "Only inside a private network (its certificate comes through Cloudflare DNS)",
        ], Reach::defaultFor(Dns::resolve($host)));
        if ($answer !== 'private') {
            return $server;
        }

        foreach (Reach::cloudflareSteps($host, $server->host) as $line) {
            $this->line($line);
        }
        $token = '';
        for ($try = 0; $try < 3; $try++) {
            $token = trim((string) $this->secret('Cloudflare API token (hidden)'));
            if ($token === '' || Reach::tokenLooksRight($token)) {
                break;
            }
            $this->line("  <fg=red>✗</> That doesn't look like an API token (letters, digits, - and _ only, no spaces or quotes). Copy it again from Cloudflare.");
            $token = '';
        }
        if ($token === '') {
            $this->line('  Left as it is: the certificate comes over port 443. To set it later: composer server edit '.$server->name.' --dns=cloudflare --dns-token=…');

            return $server;
        }

        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        $content = EnvFile::setServerValue($content, $server->name, 'DNS', 'cloudflare');
        $content = $content === null ? null : EnvFile::setServerValue($content, $server->name, 'DNS_TOKEN', $token);
        if ($content === null || @file_put_contents($env, $content) === false) {
            $this->components->error("Couldn't write .env. Run: composer server edit {$server->name} --dns=cloudflare --dns-token=…");

            return null;
        }
        $n = EnvFile::serverIndex($content, $server->name);
        $this->line("  <fg=green>✓</> .env: added SERVER_KIT_{$n}_DNS=cloudflare");
        $this->line("  <fg=green>✓</> .env: added SERVER_KIT_{$n}_DNS_TOKEN (the value is not shown)");
        self::loadServersFrom($content, (string) $server->setting('home', ''));

        return (new \PaulBonnette\ServerKit\Servers\ServerRepository((array) config('server-kit')))->find($server->name);
    }

    private function ask_(string $question, bool $default): bool
    {
        return $this->option('yes') ? $default : $this->confirm($question, $default);
    }

    private function report(Server $server, HealthRunner $runner): int
    {
        $this->newLine();
        $this->line('<options=bold>Health check</>');
        $report = $runner->run([$server->name => $server])[$server->name];

        if (! $report->reachable) {
            $this->components->error("Can't reach {$server->destination()}: {$report->error}");

            return self::FAILURE;
        }

        foreach ($report->results as $check => $result) {
            $this->line(sprintf('  <fg=%s>%s</> %-13s %s', $result->status->color(), $result->status->symbol(), $check, $result->message));
        }

        $this->newLine();
        foreach (Access::recoveryShort($server) as $line) {
            $this->line($line);
        }

        $this->newLine();
        if ($report->worst() === Status::Fail) {
            $this->components->warn('Set up, but some checks fail (see above). Some only pass after the app is deployed (app-env, http).');
        } else {
            $this->components->info("{$server->name} is set up.");
        }

        return self::SUCCESS;
    }

    /** The server to carry on with: as it was, or as root when only root gets in. Null to stop (explained). */
    private function rootWhenOnlyRootGetsIn(Ssh $ssh, Server $server): ?Server
    {
        if ($server->app !== 'laravel' || in_array($server->user, ['root', null], true)) {
            return $server;
        }
        $fresh = $ssh->withOptions(['ControlMaster' => 'no', 'ControlPath' => 'none']);
        $login = $fresh->script($server, Access::whoami(), 30);
        $login->run();
        if ($login->isSuccessful() || ! str_contains($login->getErrorOutput(), 'Permission denied')) {
            return $server;
        }
        $root = $fresh->script($server->withUser('root'), Access::whoami(), 30);
        $root->run();
        if (! $root->isSuccessful()) {
            return $server;
        }

        $command = "composer server edit {$server->name} --user=root";
        $this->line("{$server->user} can't log in to {$server->name}, but root can: a new or rebuilt server.");
        $env = EnvFile::pathFor($this->laravel, $server);
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        $content = EnvFile::setServerValue($content, $server->name, 'USER', 'root');
        if ($content === null || (! $this->option('yes') && ! ($this->input->isInteractive()
            && $this->confirm("Log in as root? setup makes {$server->user} again", true)))) {
            $this->components->error("Nothing was changed. To set it up, log in as root: {$command}");

            return null;
        }
        if (@file_put_contents($env, $content) === false) {
            $this->components->error("Couldn't write .env. Run: {$command}");

            return null;
        }
        $this->components->task(".env: {$server->name} logs in as root", fn () => true);
        self::loadServersFrom($content, (string) $server->setting('home', ''));

        return (new \PaulBonnette\ServerKit\Servers\ServerRepository((array) config('server-kit')))->find($server->name);
    }
}
