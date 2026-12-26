<?php

namespace PaulBonnette\ServerKit\Console;

use Illuminate\Console\Command;
use PaulBonnette\ServerKit\ConfigFile;

/**
 * Write the project's short config/server-kit.php (only what it changes; the
 * standard stays in the package), print the standard with --all, or show
 * what the project's file changes with --compare.
 */
class ConfigCommand extends Command
{
    protected $signature = 'server:config
        {--all : Print every setting with its standard value and what it does}
        {--compare : Show what your config/server-kit.php changes from the standard}
        {--force : Write the short file again (yours is kept as server-kit.old.php)}';

    protected $description = 'Write config/server-kit.php (only what this project changes), or show the standard';

    public function handle(): int
    {
        if ($this->option('all')) {
            $this->line((string) file_get_contents(ConfigFile::packagePath()));

            return self::SUCCESS;
        }

        Warning::show($this);
        $path = $this->laravel->configPath('server-kit.php');
        $exists = is_file($path);

        if ($this->option('compare')) {
            if (! $exists) {
                $this->line('No config/server-kit.php: every setting has its standard value. To write the file: composer server config');

                return self::SUCCESS;
            }

            return $this->compare($path);
        }

        if ($exists && ! $this->option('force')) {
            $this->line('config/server-kit.php is already there.');
            $this->line('  What it changes: composer server config --compare');
            $this->line('  Every setting:   composer server config --all');
            $this->line('  Start it again:  composer server config --force (yours is kept as server-kit.old.php)');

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
        $this->components->task('config/server-kit.php written: only what this project changes (nothing yet)', fn () => true);
        if ($exists) {
            $this->line('  Yours is in config/server-kit.old.php: copy back what you had changed.');
        }
        $this->line('  Servers pick a type in .env: SERVER_KIT_n_TYPE='.implode(' or ', array_keys((array) (ConfigFile::standard()['types'] ?? []))));

        return self::SUCCESS;
    }

    private function compare(string $path): int
    {
        $project = (array) require $path;
        $leftovers = ConfigFile::leftovers($project);
        $lines = ConfigFile::compare($project);

        foreach ($leftovers as $line) {
            $this->line("  <fg=red>! {$line}</>");
        }
        if ($lines === []) {
            $this->components->info('config/server-kit.php changes nothing: every setting has its standard value.');

            return $leftovers === [] ? self::SUCCESS : self::FAILURE;
        }
        $this->line('config/server-kit.php changes:');
        foreach ($lines as $line) {
            $color = match ($line[0]) {
                '+' => 'green', '~' => 'yellow', default => 'gray'
            };
            $this->line("  <fg={$color}>{$line}</>");
        }

        return $leftovers === [] ? self::SUCCESS : self::FAILURE;
    }
}
