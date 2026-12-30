<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Firewall\FirewallPolicy;
use PaulBonnette\ServerKit\Health\Checks\Firewall;
use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Ssh\Ssh;
use Symfony\Component\Process\Process;

class ListCommand extends Command
{
    use ByStatus;
    use FirstServer;

    protected $signature = 'server:list
        {--ping : Also check that each server answers over SSH}
        {--status=* : (for health --list: this command runs no checks)}
        {--not-status=* : (for health --list, too)}';

    protected $description = 'List the servers this project knows about';

    public function handle(ServerRepository $servers, Ssh $ssh): int
    {
        Warning::show($this);

        if ((array) $this->option('status') !== [] || (array) $this->option('not-status') !== []) {
            $this->components->error($this->wrongStatus()
                ?? 'This list runs no checks, so it has no results to choose from. Run: composer server health --list '.$this->statusOption());

            return self::FAILURE;
        }

        $all = $servers->withoutUserCheck()->all();
        if ($all === []) {
            $this->components->warn('No servers configured. Add SERVER_KIT_1_ALIAS, SERVER_KIT_1_HOST and SERVER_KIT_1_USER to .env.');

            return self::FAILURE;
        }

        $reachable = [];
        $refusedNames = [];
        if ($this->option('ping')) {
            $processes = [];
            foreach ($all as $name => $server) {
                if ($server->user === null) {
                    $reachable[$name] = '<fg=red>✗ no user</>';

                    continue;
                }
                $processes[$name] = new Process($ssh->command($server, ['true']));
                $processes[$name]->setTimeout(20);
                $processes[$name]->start();
            }
            foreach ($processes as $name => $process) {
                $process->wait();
                $refused = $process->getExitCode() !== 0 && str_contains($process->getErrorOutput(), 'Permission denied');
                $refused && $refusedNames[] = $name;
                $reachable[$name] = $process->getExitCode() === 0 ? '<fg=green>✓ yes</>' : ($refused ? '<fg=red>✗ key refused</>' : '<fg=red>✗ no</>');
            }
        }

        // The same plain columns as `health --list`. Ports come from the config, so nothing has to connect.
        $columns = [
            // Server to Ports: the same columns, in the same order, as `health --list`.
            'Server' => fn (Server $s) => $s->name,
            'Domain' => fn (Server $s) => $s->url === null ? 'no domain' : (string) parse_url($s->url, PHP_URL_HOST),
            'Address' => fn (Server $s) => $s->address(),
            'Tags' => fn (Server $s) => implode(', ', $s->tags),
            'Ports' => fn (Server $s) => Firewall::openPorts(FirewallPolicy::fromConfig((array) $s->setting('firewall', []))->rules),
            'Type' => fn (Server $s) => $s->type,
            'Path' => fn (Server $s) => $s->path ?? '',
        ];
        if ($reachable !== []) {
            $columns['SSH'] = fn (Server $s) => $reachable[$s->name];
        }

        // Colour tags don't count towards a column's width. A column empty for every server is left out.
        $width = fn (string $text) => mb_strlen(strip_tags($text));
        $heading = '';
        $lines = array_fill_keys(array_keys($all), '');
        foreach ($columns as $title => $value) {
            $values = array_map($value, $all);
            if (implode('', $values) === '') {
                continue;
            }
            $size = max(mb_strlen($title), ...array_values(array_map($width, $values))) + 2;
            $heading .= mb_str_pad($title, $size);
            foreach ($values as $name => $text) {
                $cell = $text.str_repeat(' ', $size - $width($text));
                $lines[$name] .= $title === 'Server' ? "<options=bold>{$cell}</>" : $cell;
            }
        }

        $this->newLine();
        $this->line('<fg=gray>'.rtrim($heading).'</>');
        foreach ($lines as $line) {
            $this->line(rtrim($line));
        }
        $this->newLine();

        foreach ($servers->withoutUser() as $name) {
            $this->components->warn("{$name} has no user to log in as (its SERVER_KIT_n_USER line is missing or empty in .env), so no command can connect to it. Run: composer server edit {$name} --user=root (root for a new cloud server, or the user you log in as).");
        }
        foreach ($refusedNames as $name) {
            $this->components->warn("{$name} refuses your SSH key: this computer's key is not on the server. To install it: composer server setup --server={$name}");
        }

        return self::SUCCESS;
    }
}
