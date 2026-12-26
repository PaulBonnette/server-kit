<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use InvalidArgumentException;
use PaulBonnette\ServerKit\Deploy\PythonDeploy;
use PaulBonnette\ServerKit\Health\Checks\EnvValues;
use PaulBonnette\ServerKit\Health\Checks\PythonUnits;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Servers\ServerList;
use PaulBonnette\ServerKit\Servers\ServerRepository;
use PaulBonnette\ServerKit\Setup\Provision;
use PaulBonnette\ServerKit\Tests\TestCase;

class PythonDeployTest extends TestCase
{
    private function project(array $entry = [], array $config = [])
    {
        return $this->server(['type' => 'pi-python', 'path' => '/srv/apps/sensors'] + $entry, $config);
    }

    private function bashOk(string $script): void
    {
        $file = tempnam(sys_get_temp_dir(), 'sk');
        file_put_contents($file, $script);
        exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
        unlink($file);
        $this->assertSame(0, $code, implode("\n", $out)."\n".$script);
    }

    public function test_every_script_is_valid_bash(): void
    {
        foreach ([$this->project(), $this->project([], ['python.run_every' => 5, 'python.memory_max' => '200M', 'python.system_site_packages' => true])] as $server) {
            $this->bashOk(PythonDeploy::prepare($server));
            $this->bashOk(PythonDeploy::install($server));
            $this->bashOk(PythonDeploy::units($server));
            $this->bashOk((new PythonUnits)->command($server));
        }
    }

    private const COMMENTED = "# a whole-line comment\n"
        ."PORT=80   # web page\n"
        ."NAME=\"Lab # 2\"   # quoted\n"
        ."PASS=ab#cd\n"
        ."TEXT=two words   # note\n"
        ."EMPTY=   # nothing yet\n"
        ."ONE='x'\t# tab\n";

    private function cleaned(string $env): string
    {
        $from = tempnam(sys_get_temp_dir(), 'sk');
        $to = tempnam(sys_get_temp_dir(), 'sk');
        file_put_contents($from, $env);
        exec('sh '.escapeshellarg(dirname(__DIR__, 2).'/resources/clean-env.sh').' '.escapeshellarg($from).' '.escapeshellarg($to).' 2>&1', $out, $code);
        $result = (string) file_get_contents($to);
        unlink($from);
        unlink($to);
        $this->assertSame(0, $code, implode("\n", $out));

        return $result;
    }

    public function test_comments_after_values_are_removed_for_the_services(): void
    {
        $this->assertSame(
            "# a whole-line comment\nPORT=80\nNAME=\"Lab # 2\"\nPASS=ab#cd\nTEXT=two words\nEMPTY=\nONE='x'\n",
            $this->cleaned(self::COMMENTED),
        );
    }

    public function test_every_service_reads_the_cleaned_env_and_the_port_still_wins(): void
    {
        $server = $this->server(['type' => 'pi-python-http', 'url' => 'pi.local:80', 'source' => 'git@github.com:you/pi-sensor.git']);
        $units = PythonDeploy::units($server);

        $this->assertStringContainsString('tee '.PythonDeploy::CLEAN_ENV.' >/dev/null', $units);
        $this->assertStringContainsString('ExecStartPre=-/bin/sh '.PythonDeploy::CLEAN_ENV.' %s/.env /run/%s/env', $units);
        $this->assertLessThan(strpos($units, 'EnvironmentFile=/etc/server-kit/ports/'), strpos($units, 'EnvironmentFile=-/run/%s/env'), 'the port file is read last');
        $this->bashOk($units);
    }

    /** The real thing, where this computer can run a user service: systemd's own reading of the file. */
    public function test_systemd_reads_commented_values_right(): void
    {
        exec('systemd-run --user --wait -q true 2>/dev/null', $ignored, $code);
        if ($code !== 0) {
            $this->markTestSkipped('no systemd user manager here');
        }
        $env = tempnam(sys_get_temp_dir(), 'sk');
        $clean = $env.'.clean';
        file_put_contents($env, self::COMMENTED);

        $run = 'systemd-run --user --wait --pipe -q'
            .' -p '.escapeshellarg("EnvironmentFile={$env}")
            .' -p '.escapeshellarg('ExecStartPre=/bin/sh '.dirname(__DIR__, 2)."/resources/clean-env.sh {$env} {$clean}")
            .' -p '.escapeshellarg("EnvironmentFile=-{$clean}")
            ." /bin/sh -c 'printf \"%s|\" \"\$PORT\" \"\$NAME\" \"\$PASS\" \"\$TEXT\" \"\$EMPTY\" \"\$ONE\"'";
        exec($run.' 2>&1', $out, $code);
        unlink($env);
        @unlink($clean);

        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame('80|Lab # 2|ab#cd|two words||x|', implode("\n", $out));
    }

    public function test_setup_makes_the_project_folder(): void
    {
        $server = $this->server(['type' => 'pi-python', 'repo' => 'git@github.com:you/pi-sensor.git']);
        $setup = Provision::python($server);

        $this->assertStringContainsString("d='/srv/apps/pi-sensor'", $setup);
        $this->assertStringContainsString('mkdir -p "$d"', $setup);
        $this->assertStringContainsString('app folder /srv/apps/pi-sensor', implode("\n", Provision::summary($server)));
        $this->bashOk($setup);
    }

    public function test_each_project_has_its_own_user_named_after_its_alias(): void
    {
        $this->assertSame('web', PythonDeploy::user($this->project()));
        $this->assertSame('sensor1', PythonDeploy::user($this->project([], ['python.user' => 'sensor1'])));
        $this->assertSame('/srv/apps/web', PythonDeploy::path($this->server(['type' => 'pi-python'])));
        $this->assertSame('/srv/apps/pi-sensor', PythonDeploy::path($this->server(['type' => 'pi-python', 'repo' => 'git@github.com:you/pi-sensor.git'])));
        $this->assertSame('/srv/apps/mine', PythonDeploy::path($this->server(['type' => 'pi-python', 'repo' => 'git@github.com:you/pi-sensor.git', 'path' => '/srv/apps/mine'])));

        $prepare = PythonDeploy::prepare($this->project());
        $this->assertStringContainsString("u='web'", $prepare);
        $this->assertStringContainsString('--system', $prepare);
        $this->assertStringNotContainsString('NOPASSWD', $prepare, 'the project user never gets sudo');
        $this->assertStringNotContainsString('-aG sudo', $prepare);
        foreach (['gpio', 'i2c', 'spi'] as $group) {
            $this->assertStringContainsString($group, $prepare);
        }

        // it must never be the admin user
        $this->expectException(InvalidArgumentException::class);
        PythonDeploy::user($this->project([], ['python.user' => 'admin']));
    }

    public function test_install_makes_a_venv_and_keeps_an_existing_env(): void
    {
        $install = PythonDeploy::install($this->project());
        $this->assertStringContainsString('python3 -m venv', $install);
        $this->assertStringContainsString('requirements.txt', $install);
        $this->assertStringContainsString('install -m 600 .env.example .env', $install);
        $this->assertStringContainsString('if [ -f .env ]', $install, 'an existing .env is never overwritten');
        $this->assertStringNotContainsString('--system-site-packages', $install);
        $this->assertStringContainsString('switched false', $install, 'plain venv by default');

        $site = PythonDeploy::install($this->project([], ['python.system_site_packages' => true]));
        $this->assertStringContainsString('python3 -m venv --system-site-packages', $site);
        $this->assertStringContainsString('rm -rf', $site, 'a venv made the other way is made again');
    }

    public function test_units_made_when_the_project_ships_none(): void
    {
        $every = PythonDeploy::generatedUnits($this->project([], ['python.run_every' => 5, 'python.command' => 'poster.py --fast']));
        $this->assertSame(['web.service', 'web.timer'], array_keys($every));
        $this->assertStringContainsString('Type=oneshot', $every['web.service']);
        $this->assertStringContainsString('ExecStart=/srv/apps/sensors/.venv/bin/python poster.py --fast', $every['web.service']);
        $this->assertStringContainsString('User=web', $every['web.service']);
        $this->assertStringContainsString('OnUnitInactiveSec=5min', $every['web.timer']);
        $this->assertStringNotContainsString('Restart=', $every['web.service']);

        $always = PythonDeploy::generatedUnits($this->project([], ['python.run_every' => 0]));
        $this->assertSame(['web.service'], array_keys($always), '0 minutes: one program that keeps running, no timer');
        $this->assertStringContainsString('Type=simple', $always['web.service']);
        $this->assertStringContainsString('Restart=always', $always['web.service']);
        $this->assertStringContainsString('ExecStart=/srv/apps/sensors/.venv/bin/python main.py', $always['web.service']);
    }

    public function test_the_projects_own_units_get_this_servers_user_and_folder(): void
    {
        $units = PythonDeploy::units($this->project());
        $this->assertStringContainsString('"$d"/systemd/*.service', $units);
        $this->assertStringContainsString('s|^User=.*|User=$u|', $units);
        $this->assertStringContainsString('s|$w|$d|g', $units);
        $this->assertStringContainsString('/etc/server-kit/units/web', $units);
        $this->assertStringContainsString('systemctl daemon-reload', $units);
        $this->assertStringContainsString('enable --now', $units, 'timers are switched on');
        $this->assertStringContainsString('restart', $units, 'programs that keep running pick up the new code');
        $this->assertStringNotContainsString('MemoryMax', $units, 'no memory limit unless asked for');

        $limited = PythonDeploy::units($this->project([], ['python.memory_max' => '200M']));
        $this->assertStringContainsString('MemoryMax=200M', $limited);

        $this->expectException(InvalidArgumentException::class);
        PythonDeploy::units($this->project([], ['python.memory_max' => 'lots']));
    }

    public function test_only_a_type_with_port_80_lets_its_programs_listen_on_it(): void
    {
        $this->assertStringNotContainsString('CAP_NET_BIND_SERVICE', PythonDeploy::units($this->project()));

        $http = PythonDeploy::units($this->project([], ['standards.services' => ['ssh', 'http', 'cron']]));
        $this->assertStringContainsString('AmbientCapabilities=CAP_NET_BIND_SERVICE', $http);
        $this->assertStringContainsString('CapabilityBoundingSet=CAP_NET_BIND_SERVICE', $http);
        $this->assertStringNotContainsString('MemoryMax', $http);

        $both = PythonDeploy::units($this->project([], ['standards.services' => ['http'], 'python.memory_max' => '200M']));
        $this->assertStringContainsString('MemoryMax=200M', $both);
        $this->assertStringContainsString('CAP_NET_BIND_SERVICE', $both);
        $this->assertSame(0, $this->bashSyntax($http), 'the script is valid bash');
    }

    private function bashSyntax(string $script): int
    {
        $f = tempnam(sys_get_temp_dir(), 'sk');
        file_put_contents($f, $script);
        exec('bash -n '.escapeshellarg($f).' 2>&1', $o, $code);
        unlink($f);

        return $code;
    }

    public function test_the_units_script_installs_the_real_units_of_a_project(): void
    {
        // Run it for real in a temporary root: the sensors project's own layout.
        $root = sys_get_temp_dir().'/sk-units-'.getmypid();
        $project = "{$root}/proj";
        mkdir("{$project}/systemd", 0777, true);
        mkdir("{$root}/etc/systemd/system", 0777, true);
        file_put_contents("{$project}/systemd/app-logger.service", "[Service]\nType=simple\nUser=pi\nGroup=pi\nWorkingDirectory=/home/pi/app\nEnvironmentFile=-/home/pi/app/.env\nExecStart=/home/pi/app/.venv/bin/python logger.py\n[Install]\nWantedBy=multi-user.target\n");
        file_put_contents("{$project}/systemd/app-push.service", "[Service]\nType=oneshot\nUser=pi\nWorkingDirectory=/home/pi/app\nExecStart=/home/pi/app/.venv/bin/python push.py\n");
        file_put_contents("{$project}/systemd/app-push.timer", "[Timer]\nOnCalendar=*:0/5\n[Install]\nWantedBy=timers.target\n");

        $server = $this->server(['type' => 'pi-python', 'path' => $project], ['python.memory_max' => '150M']);
        mkdir("{$root}/usr/local", 0777, true);
        $script = str_replace(['/etc/', '/usr/local/'], ["{$root}/etc/", "{$root}/usr/local/"], PythonDeploy::units($server));
        $script = preg_replace('/^asroot\(\) \{ if.*$/m', '', $script);
        $stubs = 'asroot() { case "$1" in systemctl|journalctl) echo "[systemctl ${*:2}]";; *) "$@";; esac; }; systemctl() { return 0; }; sleep() { :; }'."\n";
        file_put_contents("{$root}/run.sh", $stubs.$script);
        exec('bash '.escapeshellarg("{$root}/run.sh").' 2>&1', $out, $code);
        $out = implode("\n", $out);

        $this->assertSame(0, $code, $out);
        $logger = (string) file_get_contents("{$root}/etc/systemd/system/app-logger.service");
        $this->assertStringContainsString('User=web', $logger);
        $this->assertStringContainsString('Group=web', $logger);
        $this->assertStringContainsString("WorkingDirectory={$project}", $logger);
        $this->assertStringContainsString("ExecStart={$project}/.venv/bin/python logger.py", $logger);
        $this->assertStringNotContainsString('/home/pi', $logger);
        $cleaner = $root.PythonDeploy::CLEAN_ENV;
        $this->assertSame(
            "[Service]\nRuntimeDirectory=server-kit-app-logger\nExecStartPre=-/bin/sh {$cleaner} {$project}/.env /run/server-kit-app-logger/env\n"
            ."EnvironmentFile=-/run/server-kit-app-logger/env\nMemoryMax=150M\n",
            (string) file_get_contents("{$root}/etc/systemd/system/app-logger.service.d/server-kit.conf"),
        );
        $this->assertSame((string) file_get_contents(dirname(__DIR__, 2).'/resources/clean-env.sh'), (string) file_get_contents($cleaner), 'installed as written');
        $this->assertSame(
            "service app-logger.service\noneshot app-push.service\ntimer app-push.timer\n",
            (string) file_get_contents("{$root}/etc/server-kit/units/web"),
        );
        $this->assertStringContainsString('app-logger.service restarted', $out);
        $this->assertStringContainsString('app-push.timer on', $out);
        $this->assertStringNotContainsString('app-push.service restarted', $out, 'a oneshot runs when its timer says');

        exec('rm -rf '.escapeshellarg($root));
    }

    public function test_settings_from_env(): void
    {
        $config = require __DIR__.'/../../config/server-kit.php';
        $config['servers'] = ServerList::fromEnv([
            'SERVER_KIT_1_ALIAS' => 'sensors', 'SERVER_KIT_1_HOST' => 'pi.local', 'SERVER_KIT_1_USER' => 'deploy', 'SERVER_KIT_1_TYPE' => 'pi-python',
            'SERVER_KIT_1_REPO' => 'git@github.com:owner/pi-sensors.git', 'SERVER_KIT_1_RUN_EVERY' => '5',
            'SERVER_KIT_1_COMMAND' => 'poster.py', 'SERVER_KIT_1_SITE_PACKAGES' => 'yes',
        ]);
        $server = (new ServerRepository($config))->find('sensors');
        $this->assertSame('git@github.com:owner/pi-sensors.git', $server->setting('source'));
        $this->assertSame(5, $server->setting('python.run_every'));
        $this->assertSame(5, PythonDeploy::runEvery($server));
        $this->assertSame('poster.py', $server->setting('python.command'));
        $this->assertTrue($server->setting('python.system_site_packages'));
        $this->assertNull(PythonDeploy::runEvery($this->project()), 'unset: the project says');

        foreach ([['RUN_EVERY' => 'soon'], ['COMMAND' => 'x; reboot'], ['COMMAND' => '../x.py'], ['REPO' => 'nope'], ['SITE_PACKAGES' => 'maybe']] as $bad) {
            $config['servers'] = ServerList::fromEnv(['SERVER_KIT_1_ALIAS' => 'sensors', 'SERVER_KIT_1_HOST' => 'pi.local', 'SERVER_KIT_1_USER' => 'deploy', 'SERVER_KIT_1_TYPE' => 'pi-python'] + array_combine(array_map(fn ($k) => "SERVER_KIT_1_{$k}", array_keys($bad)), $bad));
            try {
                (new ServerRepository($config))->find('sensors');
                $this->fail(json_encode($bad).' should be refused');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function units(string $output, array $config = []): Result
    {
        return (new PythonUnits)->evaluate($this->project([], $config), new Output($output));
    }

    public function test_health_of_the_units(): void
    {
        $now = 1_800_000_000;
        $running = "ActiveState=active\nLoadState=loaded\nResult=success\nNRestarts=0\n";
        $logger = "@unit=service app-logger.service\n{$running}";
        $timer = "@unit=timer app-push.timer\nLoadState=loaded\nActiveState=active\n";
        $push = fn (int $ago, string $result = 'success') => "@unit=oneshot app-push.service\nLoadState=loaded\nActiveState=inactive\nResult={$result}\nExecMainStatus=".($result === 'success' ? 0 : 1)."\nExecMainExitTimestamp=@".($now - $ago)."\n";

        $this->assertSame(Status::Skip, $this->units("now={$now}\nmanifest=none")->status);
        $this->assertSame(Status::Ok, $this->units("now={$now}\n{$logger}{$timer}".$push(120))->status);

        $down = $this->units("now={$now}\n@unit=service app-logger.service\nLoadState=loaded\nActiveState=failed\nResult=exit-code\nNRestarts=0\n");
        $this->assertSame(Status::Fail, $down->status);
        $this->assertStringContainsString('app-logger.service is failed (exit-code)', $down->message);

        $flapping = $this->units("now={$now}\n@unit=service app-logger.service\nLoadState=loaded\nActiveState=active\nResult=success\nNRestarts=4\n");
        $this->assertSame(Status::Warn, $flapping->status);

        $this->assertSame(Status::Fail, $this->units("now={$now}\n{$timer}".$push(60, 'exit-code'))->status, 'the last run failed');
        $this->assertSame(Status::Fail, $this->units("now={$now}\n@unit=timer app-push.timer\nLoadState=loaded\nActiveState=inactive\n")->status, 'a timer that is off never runs');
        $this->assertSame(Status::Fail, $this->units("now={$now}\n@unit=service gone.service\nLoadState=not-found\n")->status);

        // a stale run: with RUN_EVERY=5 the limit is twice that, 10 minutes
        $this->assertSame(Status::Ok, $this->units("now={$now}\n".$push(500), ['python.run_every' => 5])->status);
        $stale = $this->units("now={$now}\n".$push(900), ['python.run_every' => 5]);
        $this->assertSame(Status::Fail, $stale->status);
        $this->assertStringContainsString('should run more often', $stale->message);
        $this->assertSame(Status::Ok, $this->units("now={$now}\n".$push(900), ['python.max_age' => '30 minutes'])->status);
    }

    public function test_values_blank_on_the_server_but_set_here(): void
    {
        $check = new EnvValues;
        $dir = sys_get_temp_dir().'/sk-envvalues-'.getmypid();
        @mkdir($dir);
        file_put_contents("{$dir}/.env", "SITE_URL=https://example.com\nTOKEN=secret123\nWEBHOOK=\nSERVER_KIT_1_PATH=/x\n");
        $server = $this->project([], ['home' => $dir]);

        // On the server: what the script prints for each way of being blank, and nothing for a value.
        $remote = sys_get_temp_dir().'/sk-envremote-'.getmypid();
        @mkdir($remote);
        file_put_contents("{$remote}/.env", "SITE_URL=\nTOKEN=\"\"   # fill in\nWEBHOOK=\nSERVER_KIT_1_PATH=\nPORT=8080\nexport X=''\n");
        exec('bash -c '.escapeshellarg('asroot() { "$@"; }'."\n".$check->command($this->server(['type' => 'pi-python', 'path' => $remote]))), $out);
        $this->assertSame(['env=read', 'blank=SITE_URL', 'blank=TOKEN', 'blank=WEBHOOK', 'blank=SERVER_KIT_1_PATH', 'blank=X'], $out);

        $result = $check->evaluate($server, new Output(implode("\n", $out)));
        $this->assertSame(Status::Warn, $result->status);
        $this->assertStringContainsString('SITE_URL, TOKEN blank', $result->message, 'only what this computer fills');
        $this->assertStringNotContainsString('secret123', $result->message.$result->hint);
        $this->assertStringContainsString('composer server env', (string) $result->hint);

        $this->assertSame(Status::Ok, $check->evaluate($server, new Output("env=read\nblank=WEBHOOK"))->status);
        $this->assertSame(Status::Skip, $check->evaluate($server, new Output('env=none'))->status);
        $this->assertTrue($check->applies($server));
        $this->assertFalse($check->applies($this->server()));
        exec('rm -rf '.escapeshellarg($dir).' '.escapeshellarg($remote));
    }

    public function test_the_units_check_is_in_the_python_list_only(): void
    {
        $config = require __DIR__.'/../../config/server-kit.php';
        $this->assertContains(PythonUnits::class, $config['check_lists']['python']);
        $this->assertNotContains(PythonUnits::class, $config['check_lists']['laravel']);
        $this->assertTrue((new PythonUnits)->applies($this->project()));
        $this->assertFalse((new PythonUnits)->applies($this->server()));
    }
}
