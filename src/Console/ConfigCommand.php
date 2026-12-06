<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\ConfigFile;

/**
 * Write config/server-kit.php: every setting with its standard value, stamped
 * with when it was written. --compare shows how its types, services and checks
 * differ from today's standard ones; --update-written stamps it as looked at.
 */
class ConfigCommand extends Command
{
    protected $signature = 'server:config
        {--compare : Show how your types, services and checks differ from the standard ones now}
        {--update-written : Mark your file as the current config version, dated today (after --compare), changing nothing else}
        {--force : Replace your file with the standard one (yours is kept as server-kit.old.php)}';

    protected $description = 'Write config/server-kit.php with every setting, or compare yours with the standard one';

    public function handle(): int
    {
        Warning::show($this);
        $path = $this->laravel->configPath('server-kit.php');
        $exists = is_file($path);

        if ($this->option('compare')) {
            if (! $exists) {
                $this->line('No config/server-kit.php yet: composer server config writes it.');

                return self::FAILURE;
            }

            return $this->compare($path);
        }

        if ($this->option('update-written')) {
            if (! $exists) {
                $this->line('No config/server-kit.php yet: composer server config writes it.');

                return self::FAILURE;
            }
            if (($leftovers = ConfigFile::leftovers((array) require $path)) !== []) {
                $this->components->error('config/server-kit.php still has settings server-kit removed. Delete them first, then run this again:');
                foreach ($leftovers as $line) {
                    $this->line("  - {$line}");
                }
                $this->line('  Or take the current file: composer server config --force (yours is kept as config/server-kit.old.php)');

                return self::FAILURE;
            }
            if (@file_put_contents($path, ConfigFile::stamp((string) file_get_contents($path))) === false) {
                $this->components->error("Couldn't write {$path}.");

                return self::FAILURE;
            }
            $this->components->task('config/server-kit.php: now config version '.ConfigFile::VERSION.' (written stamp set to today)', fn () => true);

            return self::SUCCESS;
        }

        if ($exists && ! $this->option('force')) {
            $written = ConfigFile::written((array) require $path);
            $this->line('config/server-kit.php is already there'.($written !== null ? ' (config version '.ConfigFile::versionOf($written).', written '.($written['on'] ?? '?').'; the current version is '.ConfigFile::VERSION.')' : '').'.');
            $this->line('  See what the standard types, services and checks look like now: composer server config --compare');
            $this->line('  Replace it with the standard one: composer server config --force (yours is kept as server-kit.old.php)');

            return self::SUCCESS;
        }

        if ($exists && ! @copy($path, dirname($path).'/server-kit.old.php')) {
            $this->components->error("Couldn't keep a copy of {$path}: nothing changed.");

            return self::FAILURE;
        }
        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0755, true);
        }
        if (@file_put_contents($path, ConfigFile::text()) === false) {
            $this->components->error("Couldn't write {$path}.");

            return self::FAILURE;
        }
        $this->components->task('config/server-kit.php written: every setting, with its standard value', fn () => true);
        if ($exists) {
            $this->line('  Yours is in config/server-kit.old.php: copy back what you had changed (types, services, ...).');
        }
        $this->line('  Servers pick a type in .env: SERVER_KIT_n_TYPE='.implode(' or ', array_keys((array) (ConfigFile::standard()['types'] ?? []))));

        return self::SUCCESS;
    }

    private function compare(string $path): int
    {
        $project = (array) require $path;
        $written = ConfigFile::written($project);
        $mine = ConfigFile::versionOf($written ?? []);
        $lines = ConfigFile::compare($project);
        $leftovers = ConfigFile::leftovers($project);
        $differs = array_filter($lines, fn ($l) => $l[0] === '+' || $l[0] === '~');
        $yours = array_map(fn ($l) => trim(preg_replace('/: yours only$/', '', $l)), array_filter($lines, fn ($l) => $l[0] === ' ' && str_ends_with($l, ': yours only')));

        if ($mine >= ConfigFile::VERSION && $differs === [] && $leftovers === []) {
            $this->components->info('config/server-kit.php is up to date (config version '.ConfigFile::VERSION.').');
            if ($yours !== []) {
                $this->line('  Your own additions, kept: '.implode(', ', $yours));
            }

            return self::SUCCESS;
        }

        $this->line('config/server-kit.php'.($written !== null ? " (config version {$mine}, written ".($written['on'] ?? '?').')' : '')
            .' against config version '.ConfigFile::VERSION.':');
        foreach ($leftovers as $line) {
            $this->line("  <fg=red>- {$line}: delete it from yours</>");
        }
        foreach ($lines as $line) {
            $color = match ($line[0]) { '+' => 'green', '~' => 'yellow', default => 'gray' };
            $this->line("  <fg={$color}>{$line}</>");
        }
        $this->newLine();
        $this->line('  Take version '.ConfigFile::VERSION.':   composer server config --force           (yours is kept as config/server-kit.old.php)');
        $this->line('  Keep yours:       copy what you want from '.ConfigFile::packagePath().', then composer server config --update-written');

        return self::SUCCESS;
    }
}
