<?php

namespace PaulBonnette\ServerKit\Console;

use Composer\InstalledVersions;
use Illuminate\Console\Command;
use PaulBonnette\ServerKit\LocalTime;

/**
 * Which server-kit is installed here. A command, since Composer answers composer server --version itself: with its own
 * version, before any plugin is loaded.
 */
class VersionCommand extends Command
{
    private const PACKAGE = 'paulbonnette/server-kit';

    protected $signature = 'server:version
        {--commands : And the list of every command}';

    protected $description = 'Which version of server-kit is installed here';

    public function handle(): int
    {
        $version = self::installed();
        $app = $this->getApplication();
        if (! $this->option('commands') || $app === null) {
            $this->line("server-kit <info>{$version}</info>");

            return self::SUCCESS;
        }
        // The list starts with the name and version of the application, which is Laravel's.
        [$name, $was] = [$app->getName(), $app->getVersion()];
        $app->setName('server-kit');
        $app->setVersion($version);
        try {
            return $this->call('list', ['namespace' => 'server']);
        } finally {
            $app->setName($name);
            $app->setVersion($was);
        }
    }

    /** From what Composer wrote down when it installed it: no internet needed. */
    public static function installed(): string
    {
        $version = InstalledVersions::isInstalled(self::PACKAGE) ? (string) InstalledVersions::getPrettyVersion(self::PACKAGE) : 'unknown';
        $file = dirname((string) (new \ReflectionClass(InstalledVersions::class))->getFileName()).'/installed.json';
        $packages = json_decode((string) @file_get_contents($file), true)['packages'] ?? [];

        return self::text($version, (string) (InstalledVersions::isInstalled(self::PACKAGE) ? InstalledVersions::getReference(self::PACKAGE) : ''),
            (string) (array_column($packages, 'time', 'name')[self::PACKAGE] ?? ''));
    }

    /** "0.1.1 (2026-12-26)"; a branch also has its commit: "dev-main a24f0e3 (2026-12-26)". */
    public static function text(string $version, string $commit, string $time): string
    {
        $released = preg_match('/^v?\d+(\.\d+)*$/D', $version) === 1;
        $date = strtotime($time);

        return ($released ? ltrim($version, 'v') : $version)
            .($released || $commit === '' ? '' : ' '.substr($commit, 0, 7))
            .($date === false ? '' : ' ('.LocalTime::date('Y-m-d', $date).')');
    }
}
