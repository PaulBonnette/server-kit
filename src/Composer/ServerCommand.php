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
            ->setDescription('server-kit: list, add, edit, config, ssh, env, cache, run, health, links, info, stats, user, setup, deploy, branch, path, key, access, alerts, selftest (forwards to php artisan server:*)')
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

        $rest = self::arguments($_SERVER['argv'] ?? []);
        try {
            $plan = $command[2] === 'list' ? ['.' => $rest] : Projects::plan((string) getcwd(), $rest);
        } catch (\RuntimeException $e) {
            $output->writeln("<error>{$e->getMessage()}</error>");

            return 1;
        }

        // Here, with every project's servers merged in, or in the project (SERVER_KIT_PROJECTS) that has the server named.
        $status = 0;
        foreach ($plan as $folder => $args) {
            $cwd = $env = null;
            if ($folder === Projects::MERGED) {
                $env = ['SERVER_KIT_MERGE' => '1'] + getenv();
            } elseif ($folder !== '.') {
                $output->writeln("\n<options=bold>── {$folder} ──</>");
                $path = Projects::listed((string) getcwd())[$folder];
                if (Projects::runsItself($path)) {
                    $cwd = $path;
                } else {
                    $env = ['SERVER_KIT_HOME' => $path] + getenv();
                }
            }
            $run = self::artisanCommand(['composer', 'server', ...$args]);
            $process = proc_open($run, [STDIN, STDOUT, STDERR], $pipes, $cwd, $env);
            $status = max($status, is_resource($process) ? proc_close($process) : 1);
        }

        return $status;
    }

    /**
     * What follows `server` in composer's argv, without composer's own flags.
     *
     * @param  list<string>  $argv
     * @return list<string>
     */
    public static function arguments(array $argv): array
    {
        $index = array_search('server', $argv, true);
        $rest = $index === false ? [] : array_slice($argv, $index + 1);

        return array_values(array_filter($rest, fn ($a) => ! in_array($a, ['--no-plugins', '--no-scripts', '-n', '--no-interaction'], true)));
    }

    /**
     * Turn composer's argv into the artisan command line.
     *
     * @param  list<string>  $argv
     * @return list<string>
     */
    public static function artisanCommand(array $argv, string $php = PHP_BINARY): array
    {
        $rest = self::arguments($argv);

        $sub = $rest[0] ?? null;
        if ($sub === null || str_starts_with($sub, '-') || in_array($sub, ['help', 'commands'], true)) {
            return [$php, 'artisan', 'list', 'server'];
        }

        return [$php, 'artisan', "server:{$sub}", ...array_slice($rest, 1)];
    }
}
