<?php

namespace PaulBonnette\ServerKit\Composer;

use Composer\Command\BaseCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * composer server health --tag=web  →  php artisan server:health --tag=web
 */
class ServerCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('server')
            ->setDescription('server-kit: list, add, edit, rename, config, ssh, env, cache, run, health, excuse, backups, vault, links, sitemap, probes, info, stats, user, setup, deploy, check, hooks, branch, path, key, access, alerts, selftest, version (forwards to php artisan server:*)')
            ->addArgument('args', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Sub-command and its arguments')
            ->ignoreValidationErrors();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $command = self::artisanCommand($_SERVER['argv'] ?? []);

        if (! file_exists('artisan')) {
            $output->writeln('<error>No artisan file here. Run composer server from the Laravel project folder.</error>');

            return 1;
        }

        if (in_array('server:fix', $command, true)) {
            $output->writeln("<error>The fix command is gone.</error>\nHealth shows the exact command for each problem: composer server health --warn");

            return 1;
        }

        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);

        return is_resource($process) ? proc_close($process) : 1;
    }

    /**
     * Turn composer's argv into the artisan command line.
     *
     * @param  list<string>  $argv
     * @return list<string>
     */
    public static function artisanCommand(array $argv, string $php = PHP_BINARY): array
    {
        $index = array_search('server', $argv, true);
        $rest = $index === false ? [] : array_slice($argv, $index + 1);

        // Drop composer's own flags that may follow the command name. After -- it is a command for the server: journalctl -n 30.
        $own = array_search('--', $rest, true);
        $own = $own === false ? count($rest) : $own;
        // -n, before or after "server": the command must not ask either.
        $quiet = array_intersect(['-n', '--no-interaction'], [...array_slice($argv, 0, (int) $index), ...array_slice($rest, 0, $own)]) !== [];
        $rest = array_values(array_filter($rest, fn ($a, $i) => $i > $own || ! in_array($a, ['--no-plugins', '--no-scripts', '-n', '--no-interaction'], true), ARRAY_FILTER_USE_BOTH));

        $sub = $rest[0] ?? null;
        if ($sub === null || str_starts_with($sub, '-') || in_array($sub, ['help', 'commands'], true)) {
            return [$php, 'artisan', 'server:version', '--commands'];
        }

        return [$php, 'artisan', "server:{$sub}", ...($quiet ? ['--no-interaction'] : []), ...array_slice($rest, 1)];
    }
}
