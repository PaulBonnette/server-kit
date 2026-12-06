<?php

namespace PaulBonnette\ServerKit\Console;

use PaulBonnette\ServerKit\Servers\Server;
use PaulBonnette\ServerKit\Setup\LoginAlerts;

/** The ntfy topic for login alerts: SERVER_KIT_NTFY_TOPIC, or a new one saved in .env. */
trait NtfyTopic
{
    public static string $topicComment = '# Login alerts (server-kit): subscribe to this ntfy topic in the ntfy app. Keep it secret: anyone who knows it can read the messages.';

    /** Null = there is none, and why was said. With $yes, a new topic is made without asking. */
    protected function ntfyTopic(Server $server, bool $yes): ?string
    {
        $topic = LoginAlerts::topic($server);
        if ($topic !== null) {
            return $topic;
        }

        $this->line('No ntfy topic yet (SERVER_KIT_NTFY_TOPIC in .env). ntfy sends the messages to your phone: install its free app (ntfy.sh).');
        if (! $yes && ! $this->confirm('Make a new private topic and save it in .env?', true)) {
            $this->line('Set SERVER_KIT_NTFY_TOPIC in .env yourself (letters, digits, - and _), then run composer server alerts.');

            return null;
        }

        $topic = LoginAlerts::newTopic();
        $env = $this->laravel->basePath('.env');
        $content = is_readable($env) ? (string) file_get_contents($env) : '';
        if (@file_put_contents($env, EnvFile::setGlobal($content, 'NTFY_TOPIC', $topic, self::$topicComment)) === false) {
            $this->components->error("Couldn't write .env: add SERVER_KIT_NTFY_TOPIC={$topic} to it yourself, then run composer server alerts.");

            return null;
        }
        $this->components->task('.env: SERVER_KIT_NTFY_TOPIC saved', fn () => true);
        $this->subscribeTo($server, $topic);
        if (! $yes) {
            $this->ask('Press Enter once you have subscribed', '');
        }

        return $topic;
    }

    protected function subscribeTo(Server $server, string $topic): void
    {
        $url = LoginAlerts::url($server);
        $this->newLine();
        $this->line('  In the ntfy app, tap <options=bold>+</> and subscribe to the topic:');
        $this->line("      <fg=cyan;options=bold>{$topic}</>");
        if ($url !== 'https://ntfy.sh') {
            $this->line("  on the server <options=bold>{$url}</> (Use another server).");
        }
        $this->line('  Keep it secret: anyone who knows it can read the messages.');
        $this->newLine();
    }
}
