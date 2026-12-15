<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Health\Checks\Missing;
use PaulBonnette\ServerKit\Health\Fixes;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\ServerReport;
use PaulBonnette\ServerKit\Tests\TestCase;

class FixesTest extends TestCase
{
    private static function warn(?string $hint): Result
    {
        return Result::warn('x')->withHint($hint);
    }

    public function test_the_fix_is_the_command_the_advice_names(): void
    {
        $this->assertSame(['setup:firewall'], Fixes::of('firewall', self::warn('Open it: composer server setup --server=web --no-upgrade')));
        $this->assertSame(['setup:app'], Fixes::of('caddy', self::warn('Run: composer server setup --server=web')));
        $this->assertSame(['setup'], Fixes::of('something-new', self::warn('Run: composer server setup --server=web')));
        $this->assertSame(['deploy'], Fixes::of('deployed', self::warn('Deploy it: composer server deploy web')));
        $this->assertSame(['user', 'setup:app'], Fixes::of('admin', self::warn("Run: composer server user --server=web  (x), then: composer server setup --server=web")));
        $this->assertSame(['hooks'], Fixes::of('push-hook', self::warn('Run: cd /x && composer server hooks install')));
    }

    public function test_advice_that_needs_a_person_is_not_run(): void
    {
        foreach ([
            null,
            'Then: composer server deploy --server=web  (puts example.com back in Caddy)',
            'Add a second address to SERVER_KIT_SSH_FROM in .env, then: composer server setup --server=web',
            'Add a backup key: composer server key --server=web --add=~/.ssh/backup_ed25519.pub',
            "Install them now: composer server run web -- 'sudo apt-get update'",
        ] as $hint) {
            $this->assertSame([], Fixes::of('x', self::warn($hint)), (string) $hint);
        }
    }

    public function test_the_plan_groups_orders_and_leaves_the_rest_to_you(): void
    {
        $report = new ServerReport($this->server(), true, null, [
            'deployed' => self::warn('Deploy it: composer server deploy web'),
            'firewall' => self::warn('composer server setup --server=web'),
            'php' => self::warn('Run: composer server setup --server=web'),
            'composer' => self::warn('Run: composer server setup --server=web'),
            'load' => self::warn(null),
            'time' => Result::ok(),
        ]);
        $plan = Fixes::plan($report);

        $this->assertSame(['setup:app' => ['php', 'composer'], 'setup:firewall' => ['firewall'], 'deploy' => ['deployed']], $plan['run']);
        $this->assertSame(['load'], array_keys($plan['byHand']));
    }

    public function test_every_check_says_what_to_do_about_a_problem(): void
    {
        $server = $this->server();
        $files = glob(dirname(__DIR__, 2).'/src/Health/Checks/*.php');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $class = 'PaulBonnette\\ServerKit\\Health\\Checks\\'.basename($file, '.php');
            $check = $class === Missing::class ? new Missing('App\\Gone') : $this->app->make($class);
            $this->assertNotSame('', trim((string) $check->advice($server)), "{$class}: add advice(), so no warning is left without a way out");
        }
    }
}
