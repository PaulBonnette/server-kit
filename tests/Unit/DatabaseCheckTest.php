<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Deploy\DeployScripts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** The deploy's database step, run in bash with stand-ins for psql, pg_isready, sudo and runuser. */
class DatabaseCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/sk-db-'.bin2hex(random_bytes(4));
        mkdir("{$this->dir}/app/public/storage", 0777, true);
        mkdir("{$this->dir}/bin");
        $bin = "{$this->dir}/bin";
        // sudo -n CMD: run CMD. runuser -u USER -- CMD: record what it was told (the SQL) and mark the user as set up.
        file_put_contents("$bin/sudo", "#!/bin/sh\nshift\nexec \"\$@\"\n");
        file_put_contents("$bin/runuser", "#!/bin/sh\nshift 3\ncat >> '{$this->dir}/sql'\n: > '{$this->dir}/fixed'\n");
        // psql as the app: logs in only once the user was set up
        file_put_contents("$bin/psql", "#!/bin/sh\n[ -e '{$this->dir}/fixed' ] || [ -e '{$this->dir}/works' ]\n");
        file_put_contents("$bin/pg_isready", "#!/bin/sh\n[ ! -e '{$this->dir}/down' ] || [ -e '{$this->dir}/started' ]\n");
        file_put_contents("$bin/systemctl", "#!/bin/sh\ncase \"\$1\" in cat) exit 0 ;; restart) : > '{$this->dir}/started' ;; esac\n");
        array_map(fn ($f) => chmod($f, 0755), glob("$bin/*"));
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
    }

    private function run_(string $env): Process
    {
        file_put_contents("{$this->dir}/app/.env", $env);
        $p = new Process(['bash', '-c', DeployScripts::install("{$this->dir}/app", 'deploy', 'shop')], null, ['PATH' => "{$this->dir}/bin:/usr/bin:/bin"]);
        $p->run();

        return $p;
    }

    private const PG = "DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=shop\nDB_USERNAME=shop_user\nDB_PASSWORD=it's-a-pass\n";

    public function test_a_login_that_works_is_left_alone(): void
    {
        touch("{$this->dir}/works");
        $out = $this->run_(self::PG)->getOutput();

        $this->assertStringContainsString('step=database login works (shop as shop_user)', $out);
        $this->assertFileDoesNotExist("{$this->dir}/sql");
    }

    public function test_a_login_that_fails_sets_the_user_up_from_the_env_and_says_so(): void
    {
        $out = $this->run_(self::PG)->getOutput();
        $sql = (string) file_get_contents("{$this->dir}/sql");

        $this->assertStringContainsString('step=database user shop_user reset to the password in .env, with access to shop', $out);
        $this->assertStringContainsString('CREATE ROLE "shop_user" LOGIN', $sql);
        $this->assertStringContainsString("ALTER ROLE \"shop_user\" LOGIN PASSWORD 'it''s-a-pass'", $sql, 'a quote in the password is doubled');
        $this->assertStringContainsString('CREATE DATABASE "shop" OWNER "shop_user"', $sql);
        $this->assertStringContainsString('GRANT ALL ON SCHEMA public TO "shop_user"', $sql);
        $this->assertStringNotContainsString('it\'s-a-pass', $out, 'the password is never printed');
    }

    public function test_a_stopped_server_is_started_first(): void
    {
        touch("{$this->dir}/down");
        $out = $this->run_(self::PG)->getOutput();

        $this->assertStringContainsString('step=postgresql was not running: started it', $out);
        $this->assertStringContainsString('database user shop_user reset', $out);
    }

    public function test_a_server_that_cannot_be_started_stops_with_what_to_do(): void
    {
        touch("{$this->dir}/down");
        file_put_contents("{$this->dir}/bin/systemctl", "#!/bin/sh\ncase \"\$1\" in cat) exit 0 ;; *) exit 1 ;; esac\n");
        $out = $this->run_(self::PG)->getOutput();

        $this->assertStringContainsString("error=the database isn't running here. Start it with: sudo systemctl start postgresql", $out);
        $this->assertStringContainsString('composer server setup shop', $out);
    }

    public function test_a_database_on_another_machine_or_with_odd_names_is_not_touched(): void
    {
        foreach (["DB_HOST=db.example.com\n", "DB_USERNAME=bad;name\n"] as $change) {
            $out = $this->run_(self::PG.$change)->getOutput();
            $this->assertStringNotContainsString('database', str_replace('database/', '', $out), $change);
            $this->assertFileDoesNotExist("{$this->dir}/sql");
        }
    }

    public function test_sqlite_and_no_env_are_skipped(): void
    {
        $this->assertStringNotContainsString('database login', $this->run_("DB_CONNECTION=sqlite\n")->getOutput());
        $this->assertFileDoesNotExist("{$this->dir}/sql");
    }
}
