<?php

namespace PaulBonnette\ServerKit\Tests\Unit;

use PaulBonnette\ServerKit\Console\InfoCommand;
use PaulBonnette\ServerKit\Health\Checks\Python;
use PaulBonnette\ServerKit\Health\Checks\RaspberryPi;
use PaulBonnette\ServerKit\Health\Output;
use PaulBonnette\ServerKit\Health\Result;
use PaulBonnette\ServerKit\Health\Status;
use PaulBonnette\ServerKit\Tests\TestCase;
use Symfony\Component\Process\Process;

class RaspberryPiTest extends TestCase
{
    private function run_(string $output, array $config = []): Result
    {
        return (new RaspberryPi)->evaluate($this->server(['type' => 'pi-python'], $config), new Output($output));
    }

    public function test_the_check_is_in_the_python_list_only(): void
    {
        $config = require __DIR__.'/../../config/server-kit.php';
        $this->assertContains(RaspberryPi::class, $config['check_lists']['python']);
        $this->assertNotContains(RaspberryPi::class, $config['check_lists']['laravel']);
    }

    public function test_command_is_valid_bash_and_stops_on_anything_but_a_pi(): void
    {
        $command = (new RaspberryPi)->command($this->server(['type' => 'pi-python']));
        $file = tempnam(sys_get_temp_dir(), 'sk');
        file_put_contents($file, $command);
        exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
        unlink($file);
        $this->assertSame(0, $code, implode("\n", $out));

        // on this machine (not a Pi) it prints only the empty model
        $out = [];
        exec('asroot() { "$@"; }; '.$command, $out);
        $this->assertSame(['model='], $out);
    }

    public function test_not_a_pi_is_fine(): void
    {
        $this->assertSame(Status::Ok, $this->run_('model=')->status);
        $this->assertSame('not a Raspberry Pi', $this->run_('model=DigitalOcean')->message);
    }

    public function test_a_cool_pi_with_good_power_is_ok_on_32_or_64_bit(): void
    {
        $r = $this->run_("model=Raspberry Pi 3 Model B Rev 1.2\narch=arm64\ntemp=48312\nthrottled=0x0\nsderrors=0");
        $this->assertSame(Status::Ok, $r->status);
        $this->assertSame('Pi 3 Model B Rev 1.2 arm64, 48.3°C, power ok', $r->message);

        $this->assertStringContainsString('arm64', $this->run_("model=Raspberry Pi 5 Model B\narch=arm64\ntemp=40000\nthrottled=0x0\nsderrors=0")->message);
    }

    public function test_temperature(): void
    {
        $base = "model=Raspberry Pi 4 Model B\narch=arm64\nthrottled=0x0\nsderrors=0\n";
        $this->assertSame(Status::Warn, $this->run_($base.'temp=72000')->status);
        $this->assertSame(Status::Fail, $this->run_($base.'temp=81000')->status);
        $this->assertSame(Status::Ok, $this->run_($base.'temp=72000', ['pi.max_temp' => 75])->status, 'pi.max_temp moves the warning');
    }

    public function test_under_voltage_now_fails_and_since_boot_warns(): void
    {
        $base = "model=Raspberry Pi 3 Model B\narch=arm64\ntemp=50000\nsderrors=0\n";

        $now = $this->run_($base.'throttled=0x50005');
        $this->assertSame(Status::Fail, $now->status);
        $this->assertStringContainsString('under-voltage', $now->message);
        $this->assertStringContainsString('power supply', $now->message);

        $before = $this->run_($base.'throttled=0x50000');
        $this->assertSame(Status::Warn, $before->status);
        $this->assertStringContainsString('since boot: under-voltage, throttled', $before->message);
    }

    public function test_sd_card_errors_warn(): void
    {
        $r = $this->run_("model=Raspberry Pi 3 Model B\narch=arm64\ntemp=50000\nthrottled=0x0\nsderrors=3");
        $this->assertSame(Status::Warn, $r->status);
        $this->assertStringContainsString('3 SD card errors', $r->message);
    }

    public function test_an_unreadable_throttle_flag_is_not_an_error(): void
    {
        $r = $this->run_("model=Raspberry Pi 3 Model B\narch=arm64\ntemp=50000\nthrottled=\nsderrors=0");
        $this->assertSame(Status::Ok, $r->status);
        $this->assertStringNotContainsString('power', $r->message);
    }

    public function test_info_shows_the_model_and_architecture(): void
    {
        $script = InfoCommand::script($this->server(['type' => 'pi-python']));
        $this->assertStringContainsString('/proc/device-tree/model', $script);
        $this->assertStringContainsString('dpkg --print-architecture', $script);
    }

    public function test_pip_check_of_a_venv_that_sees_system_packages_reports_only_its_own(): void
    {
        // pip lists the system's packages too (apt-listchanges...) and can't see their requirements:
        // those aren't the project's to fix. Fake pip's answers and run the real filter.
        $harness = <<<'PY'
        import subprocess, sys
        class R:
            def __init__(self, out): self.stdout, self.stderr = out, ""
        def fake(cmd, **kw):
            if "list" in cmd:
                return R("flask==3.0.0\ntypes-seaborn==0.13.2\nTypes_Flask_Migrate==4.0\n")
            return R("apt-listchanges 4.8 requires debconf, which is not installed.\n"
                     "types-seaborn 0.13.2 requires matplotlib, which is not installed.\n"
                     "types-flask-migrate 4.0 requires flask-sqlalchemy, which is not installed.\n")
        subprocess.run = fake
        exec(sys.stdin.read())
        PY;
        $file = tempnam(sys_get_temp_dir(), 'sk');
        file_put_contents($file, $harness);
        $process = new Process(['python3', '-I', $file], null, null, Python::OWN_PACKAGES);
        $process->run();
        unlink($file);

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('types-seaborn 0.13.2 requires matplotlib', $process->getOutput());
        $this->assertStringContainsString('types-flask-migrate 4.0 requires flask-sqlalchemy', $process->getOutput(), 'names compare the way pip does: - and _ are the same');
        $this->assertStringNotContainsString('apt-listchanges', $process->getOutput());

        $command = (new Python)->command($this->server(['type' => 'pi-python', 'path' => '/srv/apps/sensors']));
        $this->assertStringContainsString('include-system-site-packages', $command);
        $file = tempnam(sys_get_temp_dir(), 'sk');
        file_put_contents($file, $command);
        exec('bash -n '.escapeshellarg($file).' 2>&1', $out, $code);
        unlink($file);
        $this->assertSame(0, $code, implode("\n", $out));
    }
}
