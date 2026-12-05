<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\Servers\Server;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Add a server to .env: the same questions as the first one, for the next.
 */
class AddCommand extends Command
{
    use FirstServer;

    protected $signature = 'server:add
        {name? : Alias for it: lowercase letters and digits, starting with a letter (also its database name)}
        {--host= : IP address or domain}
        {--user= : Log in as (a new cloud server: root)}
        {--type= : Its type from config/server-kit.php (asked when there are several; without a terminal: the first)}';

    protected $description = 'Add a server to .env';

    /** No first-server questions before this one: it asks them itself. */
    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);
    }

    public function handle(): int
    {
        $given = ['name' => $this->argument('name'), 'host' => $this->option('host'), 'user' => $this->option('user')];
        if ($this->option('type') !== null && ($problem = EditCommand::typeProblem(strtolower((string) $this->option('type')))) !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }

        if (! $this->input->isInteractive() && in_array(null, $given, true)) {
            $this->components->error('Without a terminal, give all three: composer server add NAME --host=ADDRESS --user=USER');

            return self::FAILURE;
        }
        if (! $this->input->isInteractive()) {
            $problem = match (true) {
                ! self::validHost(trim((string) $given['host'])) => "{$given['host']} isn't an IP address or domain.",
                Server::aliasProblem(strtolower((string) $given['name'])) !== null => Server::aliasProblem(strtolower((string) $given['name'])),
                isset(config('server-kit.servers', [])[strtolower((string) $given['name'])]) => "{$given['name']} is taken.",
                in_array(trim((string) $given['host']), array_column((array) config('server-kit.servers', []), 'host'), true) => "{$given['host']} is already in .env.",
                default => null,
            };
            if ($problem !== null) {
                $this->components->error($problem);

                return self::FAILURE;
            }
        }

        $name = $this->addServer($given + ['type' => $this->option('type')]);
        if ($name === null) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->line("Next: <options=bold>composer server setup --server={$name}</> (or <options=bold>deploy</>, which offers setup).");

        return self::SUCCESS;
    }
}
